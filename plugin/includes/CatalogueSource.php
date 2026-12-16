<?php
/**
 * CatalogueSource — what the shop SELLS, as opposed to what it sold (specs/06 §2).
 *
 * @package LaunchUp\SalesConnector
 */

declare( strict_types=1 );

namespace LaunchUp\SalesConnector;

/**
 * Reads the shop's published products so Launch Hub can price them before their first sale.
 *
 * This exists because of the order Launch Up actually works in: contracts signed, shop built,
 * THEN somebody fills in the royalties. Without a catalogue a product only reaches Launch Hub
 * after an order arrives, so month one is always unpriced and the figures are chased backwards.
 *
 * Each entry also carries the product categories the product is in (specs/07, contract 1.3), so
 * Launch Hub can sort products into product groups. The rules for those live in CategoryList.
 *
 * Like OrderSource, this touches WooCommerce and therefore has no PHPUnit coverage — the pure
 * classes stay WordPress-free so the unit suite runs without WP. It is proven by the wp-env
 * gates in tests/cli/phase9-check.php and tests/cli/phase11-check.php instead.
 */
final class CatalogueSource {

	/**
	 * Most products one push will carry.
	 *
	 * A shop with more than this is a conversation, not something to truncate quietly — hitting
	 * the cap adds a note, and Launch Hub shows notes prominently.
	 */
	private const MAX_PRODUCTS = 500;

	/**
	 * How many products to pull per query.
	 *
	 * Read in pages rather than `limit => -1`: a shop with thousands of products would otherwise
	 * hydrate every WC_Product object at once, and this runs on shared hosting inside the same
	 * request as the push.
	 */
	private const PAGE_SIZE = 100;

	/**
	 * Notes raised during the last read (the product cap and the category rules).
	 *
	 * @var array<int, string>
	 */
	private array $notes = array();

	/**
	 * Raw category names by term id, filled while reading one catalogue (null = the term no longer
	 * resolves). An instance property, never static, and emptied at the start of every read, so a
	 * category renamed in the shop is never sent under its old name.
	 *
	 * @var array<int, string|null>
	 */
	private array $termNames = array();

	/**
	 * Every published parent product, newest first, each with its categories.
	 *
	 * @return array<int, array<string, mixed>> Catalogue entries for the payload.
	 */
	public function products(): array {
		$this->notes     = array();
		$this->termNames = array();

		// Read once per read: 0 when the shop has no default category.
		$defaultTermId = (int) get_option( 'default_product_cat', 0 );

		$entries = array();
		$page    = 1;
		// Tracked rather than recounted: count() in the loop condition walks the array on every
		// iteration, and WordPress Coding Standards refuses it outright.
		$taken = 0;

		// What the category rules did, summed over the whole read so a shop-wide problem is one note.
		$skippedOn      = array();
		$cappedProducts = 0;

		while ( $taken < self::MAX_PRODUCTS ) {
			$batch = wc_get_products(
				array(
					// Published only. Drafts, pending and private products are unannounced
					// designs: sending them would leak a creator's plans into a system other
					// staff read, and fill the pricing table with products that may never exist.
					'status'   => 'publish',
					// Parent-level types only, matching how orders are aggregated (specs/00 §4).
					// A variation is not a product anybody prices separately.
					'type'     => array( 'simple', 'variable' ),
					'limit'    => self::PAGE_SIZE,
					'page'     => $page,
					'orderby'  => 'date',
					'order'    => 'DESC',
					'paginate' => false,
				)
			);

			if ( empty( $batch ) ) {
				break;
			}

			foreach ( $batch as $product ) {
				if ( $taken >= self::MAX_PRODUCTS ) {
					break;
				}

				$categories = CategoryList::forProduct(
					(int) $product->get_id(),
					$this->termsOf( $product ),
					$defaultTermId
				);

				foreach ( $categories['skipped'] as $termId ) {
					$skippedOn[ $termId ] = ( $skippedOn[ $termId ] ?? 0 ) + 1;
				}
				if ( $categories['capped'] > 0 ) {
					++$cappedProducts;
				}

				$entries[] = array(
					'external_ref' => 'wc:' . $product->get_id(),
					'name'         => $product->get_name(),
					'status'       => 'publish',
					// Context only — Launch Hub never uses this in a money calculation, because
					// what a thing is LISTED at is not what it sold for. Null rather than 0 when
					// the shop has no price set: zero is a number somebody believes.
					'price'        => $this->priceOf( $product ),
					// Always a list, `[]` when there is none, never null: Launch Hub replaces a
					// product's links with exactly what it receives, so an absent key would keep
					// stale links and `[]` clears them (specs/07 §3.2).
					'categories'   => $categories['categories'],
				);
				++$taken;
			}

			if ( count( $batch ) < self::PAGE_SIZE ) {
				break;
			}

			++$page;
		}

		if ( $taken >= self::MAX_PRODUCTS ) {
			$this->notes[] = sprintf(
				'catalogue truncated at %d products; the rest were not sent',
				self::MAX_PRODUCTS
			);
		}

		// One note per category, not per product (specs/07 §3.3).
		ksort( $skippedOn, SORT_NUMERIC );
		foreach ( $skippedOn as $termId => $products ) {
			$this->notes[] = sprintf(
				'category wc_cat:%d skipped on %d products: name not sendable',
				$termId,
				$products
			);
		}

		if ( $cappedProducts > 0 ) {
			$this->notes[] = sprintf(
				'%d products are in more than %d categories; the %d with the lowest ids were sent',
				$cappedProducts,
				CategoryList::MAX_PER_PRODUCT,
				CategoryList::MAX_PER_PRODUCT
			);
		}

		// The Hub's own limit of distinct categories per push, applied first (specs/07 §3.5).
		$distinct = CategoryList::capDistinct( $entries );
		if ( $distinct['removed'] > 0 ) {
			$this->notes[] = sprintf(
				'%d category links over the %d categories per push were not sent',
				$distinct['removed'],
				CategoryList::MAX_DISTINCT
			);
		}

		return $distinct['entries'];
	}

	/**
	 * Notes raised during the last read.
	 *
	 * @return array<int, string>
	 */
	public function notes(): array {
		return $this->notes;
	}

	/**
	 * The product categories the product itself is assigned to, with their raw names.
	 *
	 * Exactly the ticked categories, each under its own name, nothing inherited from a parent
	 * category (specs/07 §2). A term that no longer resolves has no name to send and is dropped.
	 *
	 * @param \WC_Product $product Product to read.
	 * @return array<int, array{id: int, name: string}>
	 */
	private function termsOf( $product ): array {
		$terms = array();

		foreach ( (array) $product->get_category_ids() as $termId ) {
			$termId = (int) $termId;
			if ( $termId <= 0 ) {
				continue;
			}

			if ( ! array_key_exists( $termId, $this->termNames ) ) {
				$this->termNames[ $termId ] = $this->rawNameOf( $termId );
			}

			if ( null !== $this->termNames[ $termId ] ) {
				$terms[] = array(
					'id'   => $termId,
					'name' => $this->termNames[ $termId ],
				);
			}
		}

		return $terms;
	}

	/**
	 * One category's name exactly as WordPress stores it, or null when the term is gone.
	 *
	 * `get_term()->name` is the raw value. `get_term_field()` would answer in the `display`
	 * context and add curly quotes and escaping, and nothing here wants a display filter.
	 *
	 * @param int $termId Term id in `product_cat`.
	 * @return string|null
	 */
	private function rawNameOf( int $termId ): ?string {
		$term = get_term( $termId, 'product_cat' );

		if ( ! is_object( $term ) || ! isset( $term->name ) || is_wp_error( $term ) ) {
			return null;
		}

		return (string) $term->name;
	}

	/**
	 * The product's list price, or null when it has none.
	 *
	 * A variable product's own price is empty — its variations carry them — so the lowest
	 * variation price is used, which is what a shopper sees as "from €X".
	 *
	 * A variable product with no visible variation answers `false` there, and `(float) false` is a
	 * 0.0 that Launch Hub would store over the product's list price (specs/07 §3.4). Anything that
	 * is not numeric is therefore "no price".
	 *
	 * @param \WC_Product $product Product to read.
	 * @return float|null
	 */
	private function priceOf( $product ): ?float {
		$raw = $product->get_regular_price();

		if ( '' === $raw || null === $raw ) {
			$raw = method_exists( $product, 'get_variation_regular_price' )
				? $product->get_variation_regular_price( 'min' )
				: '';
		}

		return is_numeric( $raw ) ? (float) $raw : null;
	}
}
