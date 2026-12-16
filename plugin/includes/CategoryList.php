<?php
/**
 * CategoryList — the categories of one product, shaped so Launch Hub never refuses them (specs/07 §3.3, §3.5).
 *
 * Pure (no WordPress imports); proven by CategoryListTest without WordPress.
 *
 * @package LaunchUp\SalesConnector
 */

declare( strict_types=1 );

namespace LaunchUp\SalesConnector;

/**
 * Turns the product categories a product is in into contract-1.3 `categories` entries.
 *
 * Every rule that keeps a push from being refused (`LU-SAL-004`) or a category from being skipped
 * with a Hub warning lives here and nowhere else: the name rule, the 50 per product cap and the
 * 500 distinct per push cap. CatalogueSource only reads WooCommerce and calls this class.
 */
final class CategoryList {

	/**
	 * Most categories one product carries. The Hub refuses the whole push above this.
	 */
	public const MAX_PER_PRODUCT = 50;

	/**
	 * Longest category name, in code points after trim. The Hub skips a category above this.
	 */
	public const MAX_NAME_LENGTH = 200;

	/**
	 * Most distinct categories one push carries. The Hub skips the rest with a warning.
	 */
	public const MAX_DISTINCT = 500;

	/**
	 * The categories one product carries, in the shape the payload wants.
	 *
	 * @param int                                      $productId     The product (kept in the signature of specs/07 §3.3 for callers and notes; no rule depends on it).
	 * @param array<int, array{id: int, name: string}> $terms         Terms as [ 'id' => int, 'name' => raw name as WordPress stores it ].
	 * @param int                                      $defaultTermId The shop's default product category, 0 when there is none.
	 * @return array{categories: array<int, array{external_ref: string, name: string, is_default: bool}>, skipped: array<int, int>, capped: int}
	 *         `skipped` holds the term ids dropped for their name; `capped` is the number of valid
	 *         categories before the 50 cap, or 0 when the cap did not apply.
	 */
	public static function forProduct( int $productId, array $terms, int $defaultTermId ): array {
		unset( $productId );

		// 1 · Ids: positive integers only, no duplicates (the first name wins), ascending.
		$byId = array();
		foreach ( $terms as $term ) {
			$id = (int) ( $term['id'] ?? 0 );
			if ( $id <= 0 || isset( $byId[ $id ] ) ) {
				continue;
			}
			$byId[ $id ] = (string) ( $term['name'] ?? '' );
		}
		ksort( $byId, SORT_NUMERIC );

		// 2 + 3 · Decode and trim the name, then check it. A bad name skips the category only.
		$valid   = array();
		$skipped = array();
		foreach ( $byId as $id => $raw ) {
			$name = self::sendableName( $raw );
			if ( null === $name ) {
				$skipped[] = $id;
				continue;
			}
			$valid[] = array(
				'external_ref' => 'wc_cat:' . $id,
				'name'         => $name,
				'is_default'   => $id === $defaultTermId,
			);
		}

		// 4 · The cap comes after skipping: the 50 lowest ids of what is valid are kept.
		$capped = 0;
		if ( count( $valid ) > self::MAX_PER_PRODUCT ) {
			$capped = count( $valid );
			$valid  = array_slice( $valid, 0, self::MAX_PER_PRODUCT );
		}

		return array(
			'categories' => $valid,
			'skipped'    => $skipped,
			'capped'     => $capped,
		);
	}

	/**
	 * Apply the Hub's own limit of distinct categories per push, first (so the push log never shows
	 * a Hub warning the plugin could have prevented).
	 *
	 * Walks the entries in the given order (the catalogue's, newest first) and keeps the first $max
	 * distinct `external_ref`s. A category that is not among them is removed from that entry, which
	 * may end with an empty list. The rest of the entry, and every `categories` list, is untouched.
	 *
	 * @param array<int, array<string, mixed>> $entries Catalogue entries, each with `categories`.
	 * @param int                              $max     Most distinct categories to keep.
	 * @return array{entries: array<int, array<string, mixed>>, removed: int}
	 */
	public static function capDistinct( array $entries, int $max = self::MAX_DISTINCT ): array {
		$kept     = array();
		$distinct = 0;
		$removed  = 0;
		$out      = array();

		foreach ( $entries as $entry ) {
			if ( ! isset( $entry['categories'] ) || ! is_array( $entry['categories'] ) ) {
				$out[] = $entry;
				continue;
			}

			$list = array();
			foreach ( $entry['categories'] as $category ) {
				$ref = (string) $category['external_ref'];
				if ( ! isset( $kept[ $ref ] ) ) {
					if ( $distinct >= $max ) {
						++$removed;
						continue;
					}
					$kept[ $ref ] = true;
					++$distinct;
				}
				$list[] = $category;
			}

			$entry['categories'] = $list;
			$out[]               = $entry;
		}

		return array(
			'entries' => $out,
			'removed' => $removed,
		);
	}

	/**
	 * The name as the shop shows it, or null when the Hub would not take it.
	 *
	 * WordPress writes `&`, `<` and `>` into a term name as entities, so the stored text is decoded
	 * once, with plain PHP so this class stays pure. The trim is PHP's default set (space, tab,
	 * newline, carriage return, NUL, vertical tab); a name of only no-break spaces is therefore
	 * kept, and the Hub's own `btrim` (spaces only) agrees.
	 *
	 * @param string $raw The name as WordPress stores it.
	 * @return string|null
	 */
	private static function sendableName( string $raw ): ?string {
		// Invalid UTF-8 cannot be decoded or counted, and Postgres would refuse it.
		if ( 1 !== preg_match( '//u', $raw ) ) {
			return null;
		}

		$name = trim( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		// Postgres `jsonb` refuses a NUL byte: one would cost the Hub's update on every push.
		if ( false !== strpos( $name, "\0" ) ) {
			return null;
		}

		// Code points, not bytes and not mbstring (the pure tests run without the extension).
		$length = preg_match_all( '/./us', $name );
		if ( false === $length || $length < 1 || $length > self::MAX_NAME_LENGTH ) {
			return null;
		}

		return $name;
	}
}
