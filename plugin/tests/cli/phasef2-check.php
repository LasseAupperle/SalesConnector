<?php
/**
 * Phase-F2 gate (wp eval-file): the daily push stays at 04:00 shop time, and a crashed push is logged
 * and retried (specs/09, rows S6, S8 and S9).
 *
 * The unit suite proves our own decisions against stubs. This proves what only the REAL Action
 * Scheduler can: when it plans the next run after running one, and what it makes of a crash.
 *
 * Runs on the real clock, after phase F1. Prints one line per row, then "PHASEF2 OK"; exits non-zero on
 * any failure and puts the options and the schedule back.
 * NOTE: eval-file scripts must not declare strict_types or a namespace.
 *
 * @package LaunchUp\SalesConnector
 */

use LaunchUp\SalesConnector\Scheduler;
use LaunchUp\SalesConnector\StatusStore;

$lusc_fail = static function ( string $msg ): void {
	fwrite( STDERR, "PHASEF2 FAIL: {$msg}\n" );
	exit( 1 );
};
$lusc_assert = static function ( bool $ok, string $msg ) use ( $lusc_fail ): void {
	if ( ! $ok ) {
		$lusc_fail( $msg );
	}
};

$lusc_old_settings = get_option( 'lusc_settings' );
$lusc_old_status   = get_option( 'lusc_status' );

update_option(
	'lusc_settings',
	array(
		'ingest_url' => 'https://hub.mock.test/functions/v1/sales-ingest',
		'api_key'    => 'lu_sk_PHASEF2TESTKEY000042',
	)
);
delete_option( 'lusc_status' );
add_filter(
	'pre_http_request',
	static function () {
		return array(
			'headers'  => array(),
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'body'     => '{"imported":1}',
			'cookies'  => array(),
		);
	}
);

/**
 * Ids of the pending actions of one hook.
 */
$lusc_pending = static function ( string $hook ): array {
	return array_values(
		as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'group'    => Scheduler::GROUP,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 10,
			),
			'ids'
		)
	);
};

/**
 * The single planned daily push: asserts there is exactly one, in the future, at 04:00 shop time.
 */
$lusc_daily_at_four = static function ( string $when ) use ( $lusc_pending, $lusc_assert ): int {
	$ids = $lusc_pending( Scheduler::HOOK_DAILY );
	$lusc_assert( 1 === count( $ids ), "{$when}: expected exactly one planned daily push, got " . count( $ids ) );
	$next = as_next_scheduled_action( Scheduler::HOOK_DAILY, null, Scheduler::GROUP );
	$lusc_assert( is_int( $next ) && $next > time(), "{$when}: the daily push must be planned in the future" );
	$lusc_assert( $next <= time() + DAY_IN_SECONDS + HOUR_IN_SECONDS, "{$when}: the daily push must be the NEXT 04:00" );
	$lusc_assert( '04:00' === wp_date( 'H:i', $next ), "{$when}: planned at " . wp_date( 'Y-m-d H:i', $next ) . ', not at 04:00' );
	return (int) $ids[0];
};

// ── S6: the next run after a LATE one. The action must be overdue: Action Scheduler keeps the planned
// date of an action that runs early, so an early run would pass with the old interval as well. ──

// First the old way, as the fixture: an interval that runs two hours late plans the next one from now.
Scheduler::unscheduleAll();
as_schedule_recurring_action( time() - 2 * HOUR_IN_SECONDS, DAY_IN_SECONDS, Scheduler::HOOK_DAILY, array(), Scheduler::GROUP );
$lusc_ids    = $lusc_pending( Scheduler::HOOK_DAILY );
$lusc_before = time();
ActionScheduler::runner()->process_action( $lusc_ids[0], 'phasef2' );
$lusc_drifted = as_next_scheduled_action( Scheduler::HOOK_DAILY, null, Scheduler::GROUP );
$lusc_assert( is_int( $lusc_drifted ) && $lusc_drifted >= $lusc_before + DAY_IN_SECONDS, 'S6 fixture: a late interval must plan the next run 24 hours from now' );

// Repaired through the hook, not the method: this is the path of a shop nobody logs in to.
do_action( 'action_scheduler_ensure_recurring_actions' );
$lusc_daily_at_four( 'S6 after the repair' );

// Now the new way, just as late: planned by us for the last 04:00 that has passed, run now.
Scheduler::unscheduleAll();
delete_option( 'lusc_status' );
( new Scheduler(
	static function () {
		return time() - DAY_IN_SECONDS;
	}
) )->ensureScheduled();
$lusc_overdue = as_next_scheduled_action( Scheduler::HOOK_DAILY, null, Scheduler::GROUP );
$lusc_assert( is_int( $lusc_overdue ) && $lusc_overdue <= time(), 'S6 fixture: the daily push must be overdue' );
$lusc_ids = $lusc_pending( Scheduler::HOOK_DAILY );
ActionScheduler::runner()->process_action( $lusc_ids[0], 'phasef2' );
$lusc_assert( ActionScheduler_Store::STATUS_COMPLETE === ActionScheduler::store()->get_status( $lusc_ids[0] ), 'S6: the daily push did not complete' );
$lusc_log = ( new StatusStore() )->read()['log'];
$lusc_assert( 1 === count( $lusc_log ) && 'daily' === $lusc_log[0]['kind'] && 200 === $lusc_log[0]['http'], 'S6: the daily push must have really pushed' );
$lusc_next = as_next_scheduled_action( Scheduler::HOOK_DAILY, null, Scheduler::GROUP );
if ( wp_date( 'Z', $lusc_overdue ) !== wp_date( 'Z', (int) $lusc_next ) ) {
	// The clock changed in between: the old UTC hour is used once more until the daily check (specs/09 §3.1).
	do_action( 'action_scheduler_ensure_recurring_actions' );
}
$lusc_id = $lusc_daily_at_four( 'S6 after a late run' );
echo "S6 ok\n";

// ── S8: a crash while the push is built ──────────────────────────────────────
delete_option( 'lusc_status' );
as_unschedule_all_actions( Scheduler::HOOK_RETRY );
$lusc_crash = static function () {
	throw new RuntimeException( 'customer jan@example.test' );
};
add_filter( 'woocommerce_order_query_args', $lusc_crash );
$lusc_before = time();
ActionScheduler::runner()->process_action( $lusc_id, 'phasef2' );
remove_filter( 'woocommerce_order_query_args', $lusc_crash );

$lusc_assert( ActionScheduler_Store::STATUS_COMPLETE === ActionScheduler::store()->get_status( $lusc_id ), 'S8: a crashed push must not fail the planned action itself' );
$lusc_daily_at_four( 'S8 after a crash' );
$lusc_status = ( new StatusStore() )->read();
$lusc_assert( 'failed' === $lusc_status['last_result'] && 1 === $lusc_status['consecutive_failures'], 'S8: the crash must count as one failed push' );
$lusc_assert( 1 === count( $lusc_status['log'] ) && 'daily' === $lusc_status['log'][0]['kind'], 'S8: the crash must have its own row' );
// Class only: wp eval-file runs this script through eval(), so its file name is not this file's.
$lusc_assert( false !== strpos( $lusc_status['log'][0]['message'], 'RuntimeException' ), 'S8: the row must name the error: ' . $lusc_status['log'][0]['message'] );
$lusc_assert( false === strpos( (string) wp_json_encode( $lusc_status ), 'jan@' ), 'S8: the error\'s own message must not be stored' );

$lusc_retry = $lusc_pending( Scheduler::HOOK_RETRY );
$lusc_assert( 1 === count( $lusc_retry ), 'S8: one retry must be planned, got ' . count( $lusc_retry ) );
$lusc_due = as_next_scheduled_action( Scheduler::HOOK_RETRY, null, Scheduler::GROUP );
$lusc_assert( is_int( $lusc_due ) && $lusc_due >= $lusc_before + 300 && $lusc_due <= time() + 300, 'S8: the retry must be planned at +5 min' );

// The cause is gone: the planned retry succeeds and clears the count.
ActionScheduler::runner()->process_action( $lusc_retry[0], 'phasef2' );
$lusc_status = ( new StatusStore() )->read();
$lusc_assert( 'ok' === $lusc_status['last_result'] && 0 === $lusc_status['consecutive_failures'], 'S8: the retry must succeed and reset the failures' );
echo "S8 ok\n";

// ── S9: the Dutch text is in the compiled .mo ────────────────────────────────
$lusc_mo = WP_PLUGIN_DIR . '/launchup-sales-connector/languages/launchup-sales-connector-nl_NL.mo';
unload_textdomain( 'launchup-sales-connector' );
$lusc_assert( load_textdomain( 'launchup-sales-connector', $lusc_mo ), 'S9: nl_NL .mo failed to load' );
$lusc_dutch = __( 'The push crashed (%s). Send this line to Launch Up.', 'launchup-sales-connector' ); // phpcs:ignore WordPress.WP.I18n -- read back, not shown.
$lusc_assert( 'De push is gecrasht (%s). Stuur deze regel naar Launch Up.' === $lusc_dutch, 'S9: the compiled .mo returns: ' . $lusc_dutch );
unload_textdomain( 'launchup-sales-connector' );
echo "S9 ok\n";

// ── clean up ─────────────────────────────────────────────────────────────────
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

echo "PHASEF2 OK: the daily push stays at 04:00 shop time, a crash is logged and retried\n";
