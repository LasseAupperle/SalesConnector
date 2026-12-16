<?php
/**
 * Phase-11 gate (wp eval-file): the catalogue carries the product categories (specs/07 §6, rows
 * E8a-E8j, E10 and E13).
 *
 * Runs inside wp-env with WooCommerce active. Exits non-zero on any failure and prints one line per
 * row ("E8a ok") before the final "PHASE11 OK".
 * NOTE: eval-file scripts must not declare strict_types or a namespace.
 *
 * Creates its own terms and products, as phase 9 does, and removes them again at the end.
 *
 * @package LaunchUp\SalesConnector
 */

use LaunchUp\SalesConnector\CatalogueSource;
use LaunchUp\SalesConnector\Scheduler;
use LaunchUp\SalesConnector\StatusStore;

$lusc_fail = static function ( string $msg ): void {
	fwrite( STDERR, "PHASE11 FAIL: {$msg}\n" );
	exit( 1 );
};

$lusc_assert = static function ( bool $ok, string $msg ) use ( $lusc_fail ): void {
	if ( ! $ok ) {
		$lusc_fail( $msg );
	}
};

if ( ! class_exists( 'WooCommerce' ) ) {
	$lusc_fail( 'WooCommerce is not active — this check needs it.' );
}

// What this check created, removed at the end so the shop is left as it was found.
$lusc_made_products = array();
$lusc_made_terms    = array();

/**
 * Make one product category.
 */
$lusc_term = static function ( string $name ) use ( &$lusc_made_terms, $lusc_fail ): int {
	$made = wp_insert_term( $name, 'product_cat' );
	if ( is_wp_error( $made ) ) {
		$lusc_fail( "could not create the category {$name}: " . $made->get_error_message() );
	}
	$lusc_made_terms[] = (int) $made['term_id'];
	return (int) $made['term_id'];
};

/**
 * Make one simple product in the given categories (null = do not touch the categories).
 *
 * @param string          $name   Product name.
 * @param array<int>|null $cats   Category ids.
 * @param string          $status publish|draft|private.
 */
$lusc_product = static function ( string $name, ?array $cats, string $status = 'publish' ) use ( &$lusc_made_products ): int {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_status( $status );
	$product->set_regular_price( '19.95' );
	if ( null !== $cats ) {
		$product->set_category_ids( $cats );
	}
	$id                   = (int) $product->save();
	$lusc_made_products[] = $id;
	return $id;
};

/**
 * The catalogue entry of one product id, or null.
 *
 * @param array<int, array<string, mixed>> $entries Catalogue entries.
 * @param int                              $id      Product id.
 * @return array<string, mixed>|null
 */
$lusc_entry = static function ( array $entries, int $id ): ?array {
	foreach ( $entries as $entry ) {
		if ( 'wc:' . $id === $entry['external_ref'] ) {
			return $entry;
		}
	}
	return null;
};

/**
 * The category refs of one entry, in the order sent.
 *
 * @param array<string, mixed> $entry Catalogue entry.
 * @return array<int, string>
 */
$lusc_refs = static function ( array $entry ): array {
	return array_column( $entry['categories'], 'external_ref' );
};

/**
 * Join the notes of a source into one searchable string.
 */
$lusc_notes_text = static function ( CatalogueSource $source ): string {
	return implode( ' | ', $source->notes() );
};

$lusc_default = (int) get_option( 'default_product_cat', 0 );
$lusc_assert( $lusc_default > 0, 'the shop has no default product category — WooCommerce should have made one' );

// ── E8a: two categories, sorted by term id (not by name) ─────────────────────
//
// Zulu is created FIRST and Alpha second: the name order is the reverse of the id order, and
// WooCommerce returns a product's terms by name, so a missing sort cannot pass.
$lusc_zulu  = $lusc_term( 'P11 Zulu' );
$lusc_alpha = $lusc_term( 'P11 Alpha' );
$lusc_assert( $lusc_zulu < $lusc_alpha, 'fixture: Zulu must have the lower term id' );
$lusc_p_a = $lusc_product( 'P11 Two categories', array( $lusc_alpha, $lusc_zulu ) );

$lusc_entries = ( new CatalogueSource() )->products();
$lusc_e       = $lusc_entry( $lusc_entries, $lusc_p_a );
$lusc_assert( null !== $lusc_e, 'E8a: the product is not in the catalogue' );
$lusc_assert(
	array( 'wc_cat:' . $lusc_zulu, 'wc_cat:' . $lusc_alpha ) === $lusc_refs( $lusc_e ),
	'E8a: categories must come sorted by term id: ' . wp_json_encode( $lusc_refs( $lusc_e ) )
);
$lusc_assert( array( 'P11 Zulu', 'P11 Alpha' ) === array_column( $lusc_e['categories'], 'name' ), 'E8a: names wrong' );
$lusc_assert( array( false, false ) === array_column( $lusc_e['categories'], 'is_default' ), 'E8a: is_default must be false, as a boolean' );
echo "E8a ok\n";

// ── E8b: quotes and an ampersand arrive as the shop shows them ───────────────
$lusc_odd_name = 'Kids\' "Shirts" & Caps';
$lusc_odd      = $lusc_term( $lusc_odd_name );
$lusc_stored   = get_term( $lusc_odd, 'product_cat' )->name;
// The decode and the raw read are only really exercised if WordPress stored the entity.
$lusc_assert( false !== strpos( $lusc_stored, '&amp;' ), 'E8b fixture: the stored name must contain &amp; — got ' . $lusc_stored );
$lusc_assert( false !== strpos( $lusc_stored, "'" ) && false !== strpos( $lusc_stored, '"' ), 'E8b fixture: both straight quote marks must be stored as typed — got ' . $lusc_stored );
$lusc_p_b = $lusc_product( 'P11 Odd name', array( $lusc_odd ) );
$lusc_e   = $lusc_entry( ( new CatalogueSource() )->products(), $lusc_p_b );
$lusc_assert( null !== $lusc_e && 1 === count( $lusc_e['categories'] ), 'E8b: expected one category' );
$lusc_assert( $lusc_odd_name === $lusc_e['categories'][0]['name'], 'E8b: the name must arrive exactly as typed, got ' . $lusc_e['categories'][0]['name'] );
echo "E8b ok\n";

// ── E8c: a variable product carries its parent's categories once ─────────────
$lusc_variable = new WC_Product_Variable();
$lusc_variable->set_name( 'P11 Variable' );
$lusc_variable->set_status( 'publish' );
$lusc_variable->set_category_ids( array( $lusc_zulu ) );
$lusc_p_c             = (int) $lusc_variable->save();
$lusc_made_products[] = $lusc_p_c;

$lusc_variation = new WC_Product_Variation();
$lusc_variation->set_parent_id( $lusc_p_c );
$lusc_variation->set_regular_price( '12.50' );
$lusc_variation->save();

$lusc_entries = ( new CatalogueSource() )->products();
$lusc_e       = $lusc_entry( $lusc_entries, $lusc_p_c );
$lusc_assert( null !== $lusc_e, 'E8c: the variable product is not in the catalogue' );
$lusc_assert( array( 'wc_cat:' . $lusc_zulu ) === $lusc_refs( $lusc_e ), 'E8c: the parent category must be carried exactly once: ' . wp_json_encode( $lusc_refs( $lusc_e ) ) );
echo "E8c ok\n";

// ── E8d: only the default category → carried, with is_default true ───────────
$lusc_p_d = $lusc_product( 'P11 Default only', null );
$lusc_e   = $lusc_entry( ( new CatalogueSource() )->products(), $lusc_p_d );
$lusc_assert( null !== $lusc_e, 'E8d: the product is not in the catalogue' );
$lusc_assert( 1 === count( $lusc_e['categories'] ), 'E8d: expected exactly the default category: ' . wp_json_encode( $lusc_e['categories'] ) );
$lusc_assert( 'wc_cat:' . $lusc_default === $lusc_e['categories'][0]['external_ref'], 'E8d: the category must be the default one' );
$lusc_assert( true === $lusc_e['categories'][0]['is_default'], 'E8d: is_default must be true, as a boolean' );
echo "E8d ok\n";

// ── E8e: no category at all → [] ─────────────────────────────────────────────
//
// WooCommerce puts a product in the default category on save and re-adds it when
// wp_set_object_terms() empties the list (WC_Post_Data::force_default_term), so the categories are
// removed AFTER the save, and the precondition is asserted before the catalogue is read. If it
// fails, this check is at fault: never change CatalogueSource to read terms another way.
$lusc_p_e = $lusc_product( 'P11 No category', null );
wp_delete_object_term_relationships( $lusc_p_e, 'product_cat' );
clean_post_cache( $lusc_p_e );
$lusc_assert( array() === wc_get_product( $lusc_p_e )->get_category_ids(), 'E8e fixture: the product must be in no category (precondition) — a DECISIONS gap entry, not a plugin change' );
$lusc_e = $lusc_entry( ( new CatalogueSource() )->products(), $lusc_p_e );
$lusc_assert( null !== $lusc_e, 'E8e: the product is not in the catalogue' );
$lusc_assert( array_key_exists( 'categories', $lusc_e ) && array() === $lusc_e['categories'], 'E8e: categories must be an empty array, never missing or null' );
$lusc_assert( '[]' === wp_json_encode( $lusc_e['categories'] ), 'E8e: must encode as []' );
echo "E8e ok\n";

// ── E8f: 51 categories → 50 and a cap note ───────────────────────────────────
$lusc_many = array();
for ( $lusc_i = 1; $lusc_i <= 51; $lusc_i++ ) {
	$lusc_many[] = $lusc_term( sprintf( 'P11 Many %02d', $lusc_i ) );
}
$lusc_p_f   = $lusc_product( 'P11 Fifty-one categories', $lusc_many );
$lusc_src_f = new CatalogueSource();
$lusc_e     = $lusc_entry( $lusc_src_f->products(), $lusc_p_f );
$lusc_assert( null !== $lusc_e && 50 === count( $lusc_e['categories'] ), 'E8f: expected 50 categories' );
$lusc_assert( 'wc_cat:' . $lusc_many[0] === $lusc_e['categories'][0]['external_ref'], 'E8f: the lowest id must be kept' );
$lusc_assert( 'wc_cat:' . $lusc_many[49] === $lusc_e['categories'][49]['external_ref'], 'E8f: the 50th lowest id must be the last' );
$lusc_assert( false !== strpos( $lusc_notes_text( $lusc_src_f ), 'more than 50 categories' ), 'E8f: the cap note is missing: ' . $lusc_notes_text( $lusc_src_f ) );
echo "E8f ok\n";

// ── E8g: a renamed category is sent under its new name (no cache outlives the push) ──
$lusc_rename = $lusc_term( 'P11 Rename Me' );
$lusc_p_g    = $lusc_product( 'P11 Renamed category', array( $lusc_rename ) );
$lusc_e      = $lusc_entry( ( new CatalogueSource() )->products(), $lusc_p_g );
$lusc_assert( 'P11 Rename Me' === $lusc_e['categories'][0]['name'], 'E8g fixture: the old name must be read first' );
$lusc_updated = wp_update_term( $lusc_rename, 'product_cat', array( 'name' => 'P11 Renamed' ) );
$lusc_assert( ! is_wp_error( $lusc_updated ), 'E8g fixture: wp_update_term failed' );
$lusc_e = $lusc_entry( ( new CatalogueSource() )->products(), $lusc_p_g );
$lusc_assert( 'P11 Renamed' === $lusc_e['categories'][0]['name'], 'E8g: a NEW instance must read the new name, got ' . $lusc_e['categories'][0]['name'] );
echo "E8g ok\n";

// ── E8h: nothing unpublished leaves the shop, categories included ────────────
$lusc_t_draft   = $lusc_term( 'P11 Only draft' );
$lusc_t_private = $lusc_term( 'P11 Only private' );
$lusc_t_trash   = $lusc_term( 'P11 Only trash' );
$lusc_p_draft   = $lusc_product( 'P11 Draft', array( $lusc_t_draft ), 'draft' );
$lusc_p_private = $lusc_product( 'P11 Private', array( $lusc_t_private ), 'private' );
$lusc_p_trash   = $lusc_product( 'P11 Trashed', array( $lusc_t_trash ) );
$lusc_trashed   = wc_get_product( $lusc_p_trash );
$lusc_trashed->delete( false ); // false = move to the trash, not delete for good.
$lusc_assert( 'trash' === get_post_status( $lusc_p_trash ), 'E8h fixture: the product must be in the trash' );

$lusc_entries  = ( new CatalogueSource() )->products();
$lusc_all_refs = array();
foreach ( $lusc_entries as $lusc_each ) {
	$lusc_assert( array_key_exists( 'categories', $lusc_each ), 'E8h: every entry must have a categories key' );
	$lusc_assert( is_array( $lusc_each['categories'] ) && array_is_list( $lusc_each['categories'] ), 'E8h: categories must be a list on ' . $lusc_each['external_ref'] );
	foreach ( $lusc_refs( $lusc_each ) as $lusc_ref ) {
		$lusc_all_refs[] = $lusc_ref;
	}
}
foreach ( array(
	'draft'   => array( $lusc_p_draft, $lusc_t_draft ),
	'private' => array( $lusc_p_private, $lusc_t_private ),
	'trashed' => array( $lusc_p_trash, $lusc_t_trash ),
) as $lusc_kind => $lusc_pair ) {
	$lusc_assert( null === $lusc_entry( $lusc_entries, $lusc_pair[0] ), "E8h: a {$lusc_kind} product must NOT be in the catalogue" );
	$lusc_assert( ! in_array( 'wc_cat:' . $lusc_pair[1], $lusc_all_refs, true ), "E8h: a category only a {$lusc_kind} product uses must NOT be sent" );
}
echo "E8h ok\n";

// ── E8i: the real path — the scheduler's push-now handler sends contract 1.3 ──
update_option(
	'lusc_settings',
	array(
		'ingest_url' => 'https://hub.mock.test/functions/v1/sales-ingest',
		'api_key'    => 'lu_sk_PHASE11TESTKEY0000042',
	)
);
delete_option( 'lusc_status' );

$GLOBALS['lusc_p11_bodies'] = array();
add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		$GLOBALS['lusc_p11_bodies'][] = (string) $args['body'];
		return array(
			'headers'  => array(),
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'body'     => '{"imported":1}',
			'cookies'  => array(),
		);
	},
	10,
	3
);

// A pinned clock in the past, as phase4-check.php does (2026-07-15 10:00 shop time). The handler,
// OrderSource, PayloadBuilder and PushClient are all the real ones; only "now" is fixed. On the real
// clock this check would meet a different, older defect (OrderSource returns a refund created inside
// the window as if it were an order, DECISIONS 2026-12-16), which is not what this row proves.
$lusc_pinned = ( new DateTimeImmutable( '2026-07-15 10:00:00', wp_timezone() ) )->getTimestamp();
( new Scheduler(
	static function () use ( $lusc_pinned ) {
		return $lusc_pinned;
	}
) )->handlePushNow();

$lusc_assert( 1 === count( $GLOBALS['lusc_p11_bodies'] ), 'E8i: expected exactly one request, got ' . count( $GLOBALS['lusc_p11_bodies'] ) );
// Decoded WITHOUT the assoc flag: a JSON object becomes stdClass, a JSON array stays an array, so
// "categories is a JSON array" can be told apart from "categories is a JSON object".
$lusc_sent = json_decode( $GLOBALS['lusc_p11_bodies'][0] );
$lusc_assert( is_object( $lusc_sent ), 'E8i: the body is not JSON' );
$lusc_assert( '1.3' === $lusc_sent->contract, 'E8i: contract must be 1.3' );
$lusc_assert( isset( $lusc_sent->catalogue ) && is_array( $lusc_sent->catalogue ) && count( $lusc_sent->catalogue ) > 0, 'E8i: the push must carry the catalogue' );
$lusc_sent_a = null;
foreach ( $lusc_sent->catalogue as $lusc_each ) {
	$lusc_assert( property_exists( $lusc_each, 'categories' ) && is_array( $lusc_each->categories ), 'E8i: categories must be a JSON array on ' . $lusc_each->external_ref );
	if ( 'wc:' . $lusc_p_a === $lusc_each->external_ref ) {
		$lusc_sent_a = $lusc_each;
	}
}
$lusc_assert( null !== $lusc_sent_a, 'E8i: the E8a product is not in the pushed catalogue' );
$lusc_assert(
	array( 'wc_cat:' . $lusc_zulu, 'wc_cat:' . $lusc_alpha ) === array_map(
		static function ( $category ) {
			return $category->external_ref;
		},
		$lusc_sent_a->categories
	),
	'E8i: the E8a product\'s categories must be in id order in the real push'
);
$lusc_assert( 'ok' === ( new StatusStore() )->read()['last_result'], 'E8i: the push must have been recorded as ok' );
delete_option( 'lusc_status' );
delete_option( 'lusc_settings' );
echo "E8i ok\n";

// ── E8j: 550 distinct categories → exactly 500 are sent, with a note ─────────
$lusc_dist_products = array();
$lusc_dist_terms    = array();
for ( $lusc_p = 0; $lusc_p < 11; $lusc_p++ ) {
	$lusc_mine = array();
	for ( $lusc_c = 0; $lusc_c < 50; $lusc_c++ ) {
		$lusc_mine[] = $lusc_term( sprintf( 'P11 Dist %02d-%02d', $lusc_p, $lusc_c ) );
	}
	$lusc_dist_terms[]    = $lusc_mine;
	$lusc_dist_products[] = $lusc_product( 'P11 Distinct ' . $lusc_p, $lusc_mine );
}
$lusc_src_j     = new CatalogueSource();
$lusc_entries_j = $lusc_src_j->products();
$lusc_distinct  = array();
foreach ( $lusc_entries_j as $lusc_each ) {
	$lusc_assert( array_is_list( $lusc_each['categories'] ), 'E8j: categories must stay a list after the distinct cap' );
	foreach ( $lusc_refs( $lusc_each ) as $lusc_ref ) {
		$lusc_distinct[ $lusc_ref ] = true;
	}
}
$lusc_assert( 500 === count( $lusc_distinct ), 'E8j: expected exactly 500 distinct category refs, got ' . count( $lusc_distinct ) );
$lusc_assert( false !== strpos( $lusc_notes_text( $lusc_src_j ), 'per push were not sent' ), 'E8j: the distinct-cap note is missing: ' . $lusc_notes_text( $lusc_src_j ) );
// The 550 are removed again now, so later gates see the shop they expect.
foreach ( $lusc_dist_products as $lusc_id ) {
	$lusc_gone = wc_get_product( $lusc_id );
	if ( $lusc_gone ) {
		$lusc_gone->delete( true );
	}
}
foreach ( $lusc_dist_terms as $lusc_group ) {
	foreach ( $lusc_group as $lusc_id ) {
		wp_delete_term( $lusc_id, 'product_cat' );
	}
}
echo "E8j ok\n";

// ── E10: a published variable product with no visible variation → price null, not 0 ──
$lusc_bare = new WC_Product_Variable();
$lusc_bare->set_name( 'P11 Variable without a visible variation' );
$lusc_bare->set_status( 'publish' );
$lusc_p_10            = (int) $lusc_bare->save();
$lusc_made_products[] = $lusc_p_10;

$lusc_hidden = new WC_Product_Variation();
$lusc_hidden->set_parent_id( $lusc_p_10 );
$lusc_hidden->set_regular_price( '12.50' );
$lusc_hidden->set_status( 'private' );
$lusc_hidden->save();

$lusc_probe = wc_get_product( $lusc_p_10 );
// The fixture must reach the bug path, or a null price proves nothing.
$lusc_assert( '' === $lusc_probe->get_regular_price(), 'E10 fixture: get_regular_price() must be empty, got ' . var_export( $lusc_probe->get_regular_price(), true ) );
$lusc_assert( ! is_numeric( $lusc_probe->get_variation_regular_price( 'min' ) ), 'E10 fixture: get_variation_regular_price( min ) must not be numeric, got ' . var_export( $lusc_probe->get_variation_regular_price( 'min' ), true ) );
$lusc_e = $lusc_entry( ( new CatalogueSource() )->products(), $lusc_p_10 );
$lusc_assert( null !== $lusc_e, 'E10: the variable product is not in the catalogue' );
$lusc_assert( null === $lusc_e['price'], 'E10: price must be null, not 0 — got ' . var_export( $lusc_e['price'], true ) );
echo "E10 ok\n";

// ── E13: the Dutch line is in the compiled .mo ───────────────────────────────
$lusc_mo = WP_PLUGIN_DIR . '/launchup-sales-connector/languages/launchup-sales-connector-nl_NL.mo';
$lusc_assert( file_exists( $lusc_mo ), 'E13: nl_NL .mo file missing' );
unload_textdomain( 'launchup-sales-connector' );
$lusc_assert( load_textdomain( 'launchup-sales-connector', $lusc_mo ), 'E13: nl_NL .mo failed to load' );
$lusc_english = 'Either way the shop also sends its published products with their categories, so they can be given a royalty and a product group in Launch Hub before they have sold anything.';
$lusc_dutch   = 'In beide gevallen stuurt de shop ook zijn gepubliceerde producten met hun categorieën mee, zodat ze in Launch Hub een royalty en een productgroep kunnen krijgen voordat er iets van verkocht is.';
$lusc_assert( $lusc_dutch === __( $lusc_english, 'launchup-sales-connector' ), 'E13: the compiled .mo does not return the new Dutch line: ' . __( $lusc_english, 'launchup-sales-connector' ) ); // phpcs:ignore WordPress.WP.I18n -- a variable on purpose: the check asks for the exact msgid.
unload_textdomain( 'launchup-sales-connector' );
echo "E13 ok\n";

// ── clean up ─────────────────────────────────────────────────────────────────
foreach ( $lusc_made_products as $lusc_id ) {
	$lusc_gone = wc_get_product( $lusc_id );
	if ( $lusc_gone ) {
		$lusc_gone->delete( true );
	}
}
foreach ( $lusc_made_terms as $lusc_id ) {
	wp_delete_term( $lusc_id, 'product_cat' );
}

echo "PHASE11 OK: categories on published products, contract 1.3 on the real push path\n";
