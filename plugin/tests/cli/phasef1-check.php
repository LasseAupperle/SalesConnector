<?php
/**
 * Phase-F1 gate (wp eval-file): a refund is never read as an order (specs/08, rows R2-R6).
 *
 * WooCommerce returns refunds from wc_get_orders() unless a type is given, and a refund has its own
 * creation date. Every earlier gate looked at a window in the past, where no refund is ever created,
 * so this one creates refunds NOW and pushes on the real clock.
 *
 * Runs inside wp-env after phase 4 (needs the phase-2 seeds). Prints one line per row, then
 * "PHASEF1 OK"; exits non-zero on any failure. Removes everything it makes.
 * NOTE: eval-file scripts must not declare strict_types or a namespace.
 *
 * @package LaunchUp\SalesConnector
 */

use LaunchUp\SalesConnector\OrderSource;
use LaunchUp\SalesConnector\Scheduler;
use LaunchUp\SalesConnector\StatusStore;

$lusc_fail = static function ( string $msg ): void {
	fwrite( STDERR, "PHASEF1 FAIL: {$msg}\n" );
	exit( 1 );
};
$lusc_assert = static function ( bool $ok, string $msg ) use ( $lusc_fail ): void {
	if ( ! $ok ) {
		$lusc_fail( $msg );
	}
};

if ( ! get_option( 'lusc_fixture_seeded' ) || (int) get_option( 'lusc_synthetic_seeded', 0 ) < 1000 ) {
	$lusc_fail( 'fixture/synthetic seeds missing — phase-2 steps must run first.' );
}

add_filter( 'pre_wp_mail', '__return_false' );

// Put back at the end, so the next gate sees the shop as phase 4 left it.
$lusc_old_settings = get_option( 'lusc_settings' );
$lusc_old_status   = get_option( 'lusc_status' );

$lusc_tz       = wp_timezone();
$lusc_now      = ( new DateTimeImmutable( 'now' ) )->setTimezone( $lusc_tz );
$lusc_start    = Scheduler::rollingWindowStart( $lusc_now );
$lusc_statuses = array( 'completed', 'processing' );

$lusc_made_products = array();
$lusc_made_orders   = array();

$lusc_product = static function ( string $name ) use ( &$lusc_made_products ): WC_Product {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( '20.00' );
	$product->save();
	$lusc_made_products[] = $product->get_id();
	return $product;
};

$lusc_order = static function ( int $when, WC_Product $product, int $qty ) use ( &$lusc_made_orders ): WC_Order {
	$order = wc_create_order();
	$order->add_product( $product, $qty );
	$order->calculate_totals( false );
	$order->set_date_created( $when );
	$order->set_status( 'completed' );
	$order->save();
	$lusc_made_orders[] = $order->get_id();
	return $order;
};

/**
 * Refund an order at a fixed time. $qty 0 = amount only, without a line item.
 */
$lusc_refund = static function ( WC_Order $order, int $when, float $amount, int $qty ) use ( $lusc_fail ): void {
	$args = array(
		'order_id'     => $order->get_id(),
		'amount'       => $amount,
		'date_created' => $when,
	);
	if ( $qty > 0 ) {
		$args['line_items'] = array(
			array_key_first( $order->get_items() ) => array(
				'qty'          => $qty,
				'refund_total' => $amount,
			),
		);
	}
	$made = wc_create_refund( $args );
	if ( is_wp_error( $made ) ) {
		$lusc_fail( 'could not create a refund: ' . $made->get_error_message() );
	}
};

// Counted orders already in a range, measured with the type, before this check adds its own.
$lusc_count = static function ( int $from, int $to ) use ( $lusc_statuses ): int {
	return count(
		wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => $lusc_statuses,
				'date_created' => $from . '...' . $to,
				'limit'        => -1,
				'return'       => 'ids',
			)
		)
	);
};

$lusc_at_order  = $lusc_now->getTimestamp() - 600;
$lusc_at_refund = $lusc_now->getTimestamp() - 300;
$lusc_a_month   = ( new DateTimeImmutable( '@' . $lusc_at_order ) )->setTimezone( $lusc_tz )->modify( 'first day of this month' )->setTime( 0, 0 );
$lusc_b_created = $lusc_start->modify( '-3 months' )->setTime( 12, 0 );

$lusc_window_before = $lusc_count( $lusc_start->getTimestamp(), $lusc_now->getTimestamp() );
$lusc_month_before  = $lusc_count( $lusc_a_month->getTimestamp(), $lusc_now->getTimestamp() );

// A: in the window, 1 of 3 pieces refunded in the window.
$lusc_shirt = $lusc_product( 'F1 Shirt' );
$lusc_a     = $lusc_order( $lusc_at_order, $lusc_shirt, 3 );
$lusc_refund( $lusc_a, $lusc_at_refund, 20.00, 1 );

// B: older than the window, an amount-only refund in the window.
$lusc_mug = $lusc_product( 'F1 Mug' );
$lusc_b   = $lusc_order( $lusc_b_created->getTimestamp(), $lusc_mug, 1 );
$lusc_refund( $lusc_b, $lusc_at_refund, 5.00, 0 );

// C: in the window, fully refunded: WooCommerce moves the order to "refunded", which does not count.
$lusc_c = $lusc_order( $lusc_at_order, $lusc_mug, 1 );
$lusc_refund( $lusc_c, $lusc_at_refund, 20.00, 1 );
$lusc_assert( 'refunded' === wc_get_order( $lusc_c->get_id() )->get_status(), 'fixture C: a fully refunded order must have the status refunded' );
$lusc_assert( 'completed' === wc_get_order( $lusc_a->get_id() )->get_status(), 'fixture A: a partly refunded order must stay completed' );

// ── R2: without a type WooCommerce hands back refunds, so R3-R5 test something ──
$lusc_types = array();
foreach (
	wc_get_orders(
		array(
			'status'       => $lusc_statuses,
			'date_created' => $lusc_start->getTimestamp() . '...' . $lusc_now->getTimestamp(),
			'limit'        => -1,
		)
	) as $lusc_each
) {
	$lusc_types[ $lusc_each->get_parent_id() ] = $lusc_each->get_type();
}
foreach ( array( $lusc_a, $lusc_b, $lusc_c ) as $lusc_each ) {
	$lusc_assert( 'shop_order_refund' === ( $lusc_types[ $lusc_each->get_id() ] ?? null ), 'R2: the query without a type must return the refund of order ' . $lusc_each->get_id() );
}
echo "R2 ok\n";

// ── R3 + R4: what OrderSource returns for the same window ────────────────────
$lusc_seen   = 0;
$lusc_shirts = array();
$lusc_mugs   = 0;
foreach ( ( new OrderSource() )->ordersForWindow( $lusc_start, $lusc_now ) as $lusc_data ) {
	++$lusc_seen;
	foreach ( $lusc_data->items as $lusc_item ) {
		if ( $lusc_item->parentProductId === $lusc_shirt->get_id() ) {
			$lusc_shirts[] = $lusc_data;
		}
		if ( $lusc_item->parentProductId === $lusc_mug->get_id() ) {
			++$lusc_mugs;
		}
	}
}
$lusc_assert( 1 === count( $lusc_shirts ), 'R3: order A must be returned exactly once, got ' . count( $lusc_shirts ) );
$lusc_assert( 1 === count( $lusc_shirts[0]->refundLines ), 'R3: order A must carry its one refund line' );
$lusc_assert( 1 === $lusc_shirts[0]->refundLines[0]->quantity && abs( $lusc_shirts[0]->refundLines[0]->amountExTax - 20.0 ) < 0.001, 'R3: the refund line must be 1 piece, 20.00' );
$lusc_assert( $lusc_window_before + 1 === $lusc_seen, "R3: only order A may be added to the window: {$lusc_window_before} before, {$lusc_seen} now" );
echo "R3 ok\n";
$lusc_assert( 0 === $lusc_mugs, 'R4: an order outside the window, or a refunded one, must not be returned' );
echo "R4 ok\n";

// ── R5: the real push-now handler on the REAL clock ──────────────────────────
update_option(
	'lusc_settings',
	array(
		'ingest_url' => 'https://hub.mock.test/functions/v1/sales-ingest',
		'api_key'    => 'lu_sk_PHASEF1TESTKEY000042',
	)
);
delete_option( 'lusc_status' );
$GLOBALS['lusc_f1_bodies'] = array();
add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		$GLOBALS['lusc_f1_bodies'][] = json_decode( (string) $args['body'], true );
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

( new Scheduler() )->handlePushNow();

$lusc_assert( 1 === count( $GLOBALS['lusc_f1_bodies'] ), 'R5: expected exactly one request, got ' . count( $GLOBALS['lusc_f1_bodies'] ) );
$lusc_periods = array_column( $GLOBALS['lusc_f1_bodies'][0]['periods'], null, 'period_start' );
$lusc_month   = $lusc_periods[ $lusc_a_month->format( 'Y-m-d' ) ] ?? null;
$lusc_assert( null !== $lusc_month, 'R5: the month of order A is not in the push' );
$lusc_assert( $lusc_month_before + 1 === $lusc_month['orders'], "R5: orders must rise by exactly 1: {$lusc_month_before} before, {$lusc_month['orders']} pushed" );
$lusc_rows = array_column( $lusc_month['products'], null, 'external_ref' );
$lusc_row  = $lusc_rows[ 'wc:' . $lusc_shirt->get_id() ] ?? null;
$lusc_assert( null !== $lusc_row, 'R5: the product of order A is not in the push' );
$lusc_assert( 2 === $lusc_row['quantity'], "R5: quantity must be 2 (3 minus 1 refunded), got {$lusc_row['quantity']}" );
$lusc_assert( abs( $lusc_row['revenue'] - 40.0 ) < 0.001, "R5: revenue must be 40.00 (60.00 minus 20.00), got {$lusc_row['revenue']}" );
$lusc_assert( ! isset( $lusc_rows[ 'wc:' . $lusc_mug->get_id() ] ), 'R5: the fully refunded order must not be counted' );
$lusc_assert( ! isset( $lusc_periods[ $lusc_b_created->format( 'Y-m-01' ) ] ), 'R5: a refund must not bring a month outside the window into the push' );
$lusc_assert( 'ok' === ( new StatusStore() )->read()['last_result'], 'R5: the push must be recorded as ok' );
echo "R5 ok\n";

// ── R6: "Push history" starts at the oldest counted ORDER, not at a refund ───
$lusc_d = $lusc_order( ( new DateTimeImmutable( '2025-06-05 12:00:00', $lusc_tz ) )->getTimestamp(), $lusc_mug, 1 );
$lusc_refund( $lusc_d, ( new DateTimeImmutable( '2025-06-10 12:00:00', $lusc_tz ) )->getTimestamp(), 20.00, 1 );
$lusc_assert( 'refunded' === wc_get_order( $lusc_d->get_id() )->get_status(), 'R6 fixture: order D must have the status refunded' );
$lusc_oldest = wc_get_orders(
	array(
		'status'  => $lusc_statuses,
		'limit'   => 1,
		'orderby' => 'date',
		'order'   => 'ASC',
	)
);
$lusc_assert(
	1 === count( $lusc_oldest ) && 'shop_order_refund' === $lusc_oldest[0]->get_type() && $lusc_oldest[0]->get_parent_id() === $lusc_d->get_id(),
	'R6 fixture: without a type the oldest result must be the refund of order D'
);

// The clock of phase 4, so the expected chunk is the one phase 4 expects.
$lusc_pinned = ( new DateTimeImmutable( '2026-07-15 10:00:00', $lusc_tz ) )->getTimestamp();
( new Scheduler(
	static function () use ( $lusc_pinned ) {
		return $lusc_pinned;
	}
) )->handleBackfillChunk( 0, 6 );
$lusc_log = ( new StatusStore() )->read()['log'][0];
$lusc_assert( 'backfill' === $lusc_log['kind'], 'R6: the backfill chunk was not logged' );
$lusc_assert( '2026-01…2026-04' === $lusc_log['window'], "R6: the history must start at the oldest counted order, got {$lusc_log['window']}" );
echo "R6 ok\n";

// ── clean up ─────────────────────────────────────────────────────────────────
foreach ( $lusc_made_orders as $lusc_id ) {
	$lusc_gone = wc_get_order( $lusc_id );
	foreach ( $lusc_gone->get_refunds() as $lusc_each ) {
		$lusc_each->delete( true );
	}
	$lusc_gone->delete( true );
}
foreach ( $lusc_made_products as $lusc_id ) {
	wc_get_product( $lusc_id )->delete( true );
}
foreach ( array(
	'lusc_settings' => $lusc_old_settings,
	'lusc_status'   => $lusc_old_status,
) as $lusc_name => $lusc_value ) {
	if ( false === $lusc_value ) {
		delete_option( $lusc_name );
	} else {
		update_option( $lusc_name, $lusc_value );
	}
}
Scheduler::unscheduleAll();
( new Scheduler() )->ensureScheduled();

echo "PHASEF1 OK: refunds created inside the window are subtracted from their order, never read as orders\n";
