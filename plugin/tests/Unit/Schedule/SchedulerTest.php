<?php
/**
 * Scheduler unit tests (specs/02 §2, phase-4 gate): pure window/chunk
 * math, daily scheduling, retry ladder, backfill chaining — against the
 * Action Scheduler stubs in the bootstrap.
 *
 * @package LaunchUp\SalesConnector\Tests
 */

declare( strict_types=1 );

namespace LaunchUp\SalesConnector\Tests\Unit\Schedule;

use LaunchUp\SalesConnector\Scheduler;
use LaunchUp\SalesConnector\StatusStore;
use PHPUnit\Framework\TestCase;

final class SchedulerTest extends TestCase {

	private const TZ = 'Europe/Amsterdam';

	private int $now;

	protected function setUp(): void {
		lusc_test_reset_options();
		lusc_test_reset_actions();
		unset( $GLOBALS['lusc_http_response'], $GLOBALS['lusc_http_request'] );
		// 2026-07-15 10:00 Europe/Amsterdam.
		$this->now = ( new \DateTimeImmutable( '2026-07-15 10:00:00', new \DateTimeZone( self::TZ ) ) )->getTimestamp();
		update_option(
			'lusc_settings',
			[
				'ingest_url' => 'https://hub.example.test/ingest',
				'api_key'    => 'lu_sk_SCHEDULERTEST000001',
			]
		);
	}

	private function scheduler(): Scheduler {
		return new Scheduler( fn (): int => $this->now );
	}

	private static function at( string $datetime ): \DateTimeImmutable {
		return new \DateTimeImmutable( $datetime, new \DateTimeZone( self::TZ ) );
	}

	// --- Pure time math ----------------------------------------------------

	public function test_rolling_window_start_is_first_of_current_month_minus_two(): void {
		$this->assertSame(
			'2026-05-01 00:00:00',
			Scheduler::rollingWindowStart( self::at( '2026-07-15 10:00:00' ) )->format( 'Y-m-d H:i:s' )
		);
		// Month-length edge: March 31 → January 1 window start (not a skipped month).
		$this->assertSame(
			'2026-01-01 00:00:00',
			Scheduler::rollingWindowStart( self::at( '2026-03-31 23:59:59' ) )->format( 'Y-m-d H:i:s' )
		);
	}

	public function test_next_four_am_is_strictly_in_the_future(): void {
		$this->assertSame(
			'2026-07-15 04:00:00',
			Scheduler::nextFourAm( self::at( '2026-07-15 03:59:00' ) )->format( 'Y-m-d H:i:s' )
		);
		$this->assertSame(
			'2026-07-16 04:00:00',
			Scheduler::nextFourAm( self::at( '2026-07-15 04:00:00' ) )->format( 'Y-m-d H:i:s' )
		);
		$this->assertSame(
			'2026-07-16 04:00:00',
			Scheduler::nextFourAm( self::at( '2026-07-15 10:00:00' ) )->format( 'Y-m-d H:i:s' )
		);
	}

	public function test_compute_chunk_walks_oldest_to_window_and_stops(): void {
		$oldest  = self::at( '2025-01-01 00:00:00' );
		$rolling = self::at( '2026-05-01 00:00:00' );

		$first = Scheduler::computeChunk( $oldest, $rolling, 0, 6 );
		$this->assertSame( [ '2025-01-01', '2025-07-01' ], [ $first[0]->format( 'Y-m-d' ), $first[1]->format( 'Y-m-d' ) ] );

		$second = Scheduler::computeChunk( $oldest, $rolling, 6, 6 );
		$this->assertSame( [ '2025-07-01', '2026-01-01' ], [ $second[0]->format( 'Y-m-d' ), $second[1]->format( 'Y-m-d' ) ] );

		// Last chunk clamps at the rolling window start.
		$third = Scheduler::computeChunk( $oldest, $rolling, 12, 6 );
		$this->assertSame( [ '2026-01-01', '2026-05-01' ], [ $third[0]->format( 'Y-m-d' ), $third[1]->format( 'Y-m-d' ) ] );

		$this->assertNull( Scheduler::computeChunk( $oldest, $rolling, 18, 6 ) );
		// A shop younger than the rolling window has nothing to backfill.
		$this->assertNull( Scheduler::computeChunk( $rolling, $rolling, 0, 6 ) );
	}

	// --- Daily scheduling ---------------------------------------------------

	public function test_ensure_scheduled_registers_daily_at_next_four_am_once(): void {
		$scheduler = $this->scheduler();
		$scheduler->ensureScheduled();
		$scheduler->ensureScheduled();

		$daily = array_values( array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_DAILY === $a['hook'] ) );
		$this->assertCount( 1, $daily, 'self-healing check must not double-schedule' );
		$this->assertSame( 'cron', $daily[0]['type'], 'an interval would drift with every late run (specs/09)' );
		$this->assertSame( '0 2 * * *', $daily[0]['pattern'], '04:00 in Amsterdam in summer, in UTC' );
		$this->assertTrue( $daily[0]['unique'], 'two requests at once must not plan it twice' );
		$this->assertSame( 'lusc', $daily[0]['group'] );
		$this->assertSame(
			self::at( '2026-07-16 04:00:00' )->getTimestamp(),
			$daily[0]['timestamp'],
			'first run must be the next 04:00 shop time'
		);
	}

	// --- The push stays at 04:00 (specs/09 §3.1) ------------------------------

	/**
	 * Plan a daily push the way v1.3.0 and older did: an interval that has drifted.
	 */
	private function planDrifted( string $datetime ): void {
		as_schedule_recurring_action( self::at( $datetime )->getTimestamp(), DAY_IN_SECONDS, Scheduler::HOOK_DAILY, [], Scheduler::GROUP );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function planned( string $hook ): array {
		return array_values( array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => $hook === $a['hook'] ) );
	}

	public function test_s1_daily_cron_is_0400_shop_time_in_utc_in_summer_and_winter(): void {
		$this->assertSame( '0 2 * * *', Scheduler::dailyCron( self::at( '2026-07-16 04:00:00' ) ) );
		$this->assertSame( '0 3 * * *', Scheduler::dailyCron( self::at( '2026-12-19 04:00:00' ) ) );
		$this->assertSame( '30 22 * * *', Scheduler::dailyCron( new \DateTimeImmutable( '2026-12-19 04:00:00', new \DateTimeZone( 'Asia/Kolkata' ) ) ) );
	}

	public function test_s2_a_drifted_push_later_today_moves_to_0400_and_is_made_up_for_now(): void {
		$this->planDrifted( '2026-07-15 20:20:00' ); // Now is 10:00.

		$this->scheduler()->ensureScheduled();

		$daily = self::planned( Scheduler::HOOK_DAILY );
		$this->assertCount( 1, $daily, 'the drifted push must be replaced, not joined' );
		$this->assertSame( self::at( '2026-07-16 04:00:00' )->getTimestamp(), $daily[0]['timestamp'] );
		$this->assertSame( 'cron', $daily[0]['type'] );
		$this->assertCount( 1, self::planned( Scheduler::HOOK_PUSH_NOW ), 'the cancelled run was earlier, so one push goes out now' );

		// A second check finds 04:00 and leaves everything alone.
		$this->scheduler()->ensureScheduled();
		$this->assertCount( 1, self::planned( Scheduler::HOOK_DAILY ) );
		$this->assertCount( 1, self::planned( Scheduler::HOOK_PUSH_NOW ) );
	}

	public function test_s3_a_drifted_push_after_the_next_0400_moves_without_an_extra_push(): void {
		$this->now = self::at( '2026-07-15 21:00:00' )->getTimestamp();
		$this->planDrifted( '2026-07-16 20:20:00' );

		$this->scheduler()->ensureScheduled();

		$daily = self::planned( Scheduler::HOOK_DAILY );
		$this->assertCount( 1, $daily );
		$this->assertSame( self::at( '2026-07-16 04:00:00' )->getTimestamp(), $daily[0]['timestamp'] );
		$this->assertSame( [], self::planned( Scheduler::HOOK_PUSH_NOW ) );
	}

	public function test_s4_a_push_that_is_due_or_already_at_0400_is_left_alone(): void {
		$this->now = self::at( '2026-07-15 20:25:00' )->getTimestamp();
		$this->planDrifted( '2026-07-15 20:20:00' );
		$before = $GLOBALS['lusc_test_actions'];
		$this->scheduler()->ensureScheduled();
		$this->assertSame( $before, $GLOBALS['lusc_test_actions'], 'a due push must run, not move' );

		lusc_test_reset_actions();
		$this->planDrifted( '2026-07-16 04:00:00' );
		$before = $GLOBALS['lusc_test_actions'];
		$this->scheduler()->ensureScheduled();
		$this->assertSame( $before, $GLOBALS['lusc_test_actions'], '04:00 is already right' );
	}

	public function test_s5_moving_the_push_keeps_a_planned_retry(): void {
		as_schedule_single_action( $this->now + 300, Scheduler::HOOK_RETRY, [ 'kind' => 'daily', 'attempt' => 2 ], Scheduler::GROUP );
		$this->planDrifted( '2026-07-15 20:20:00' );

		$this->scheduler()->ensureScheduled();

		$this->assertCount( 1, self::planned( Scheduler::HOOK_RETRY ) );
	}

	public function test_s10_the_push_follows_summer_and_winter_time(): void {
		// Spring: planned at the winter hour, 03:00 UTC, which is 05:00 from that night on.
		$this->now = self::at( '2027-03-27 10:00:00' )->getTimestamp();
		as_schedule_cron_action( ( new \DateTimeImmutable( '2027-03-28 03:00:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp(), '0 3 * * *', Scheduler::HOOK_DAILY, [], Scheduler::GROUP );
		$this->scheduler()->ensureScheduled();
		$daily = self::planned( Scheduler::HOOK_DAILY );
		$this->assertCount( 1, $daily );
		$this->assertSame( '0 2 * * *', $daily[0]['pattern'] );
		$this->assertSame( self::at( '2027-03-28 04:00:00' )->getTimestamp(), $daily[0]['timestamp'] );
		$this->assertSame( [], self::planned( Scheduler::HOOK_PUSH_NOW ) );

		// Autumn: planned at the summer hour, 02:00 UTC, which is 03:00 from that night on.
		lusc_test_reset_actions();
		$this->now = self::at( '2027-10-30 10:00:00' )->getTimestamp();
		as_schedule_cron_action( ( new \DateTimeImmutable( '2027-10-31 02:00:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp(), '0 2 * * *', Scheduler::HOOK_DAILY, [], Scheduler::GROUP );
		$this->scheduler()->ensureScheduled();
		$daily = self::planned( Scheduler::HOOK_DAILY );
		$this->assertCount( 1, $daily );
		$this->assertSame( '0 3 * * *', $daily[0]['pattern'] );
		$this->assertSame( self::at( '2027-10-31 04:00:00' )->getTimestamp(), $daily[0]['timestamp'] );
		$this->assertCount( 1, self::planned( Scheduler::HOOK_PUSH_NOW ), 'one extra push a year is accepted (specs/09 §3.1)' );
	}

	// --- A crash is a failed push (specs/09 §3.2) -----------------------------

	/**
	 * Make the next push crash: the catalogue read meets this product. Reset by lusc_test_reset_actions().
	 */
	private static function crashWith( \Throwable $error ): void {
		$GLOBALS['lusc_test_products'] = [
			new class( $error ) {
				public function __construct( private \Throwable $error ) {}

				public function get_id(): int {
					throw $this->error;
				}
			},
		];
	}

	public function test_s7_a_crash_is_logged_without_the_errors_own_message_and_retried(): void {
		self::crashWith( new \TypeError( 'customer jan@example.test in /var/www/secret/path' ) );

		$this->scheduler()->handleDaily();

		$status = ( new StatusStore() )->read();
		$this->assertSame( 'failed', $status['last_result'] );
		$this->assertSame( 1, $status['consecutive_failures'] );
		$this->assertCount( 1, $status['log'] );
		$row = $status['log'][0];
		$this->assertSame( 'daily', $row['kind'] );
		$this->assertSame( '2026-05…2026-07', $row['window'] );
		$this->assertSame( 0, $row['periods'] );
		$this->assertNull( $row['http'] );
		$this->assertMatchesRegularExpression( '/^The push crashed \\(TypeError in SchedulerTest\\.php:[0-9]+\\)\\. Send this line to Launch Up\\.$/', $row['message'] );

		$stored = (string) json_encode( $status, JSON_UNESCAPED_SLASHES );
		$this->assertStringNotContainsString( 'jan@example.test', $stored, 'an error message can hold customer data' );
		$this->assertStringNotContainsString( '/', $row['message'], 'a file name, never a path' );

		$retries = self::planned( Scheduler::HOOK_RETRY );
		$this->assertCount( 1, $retries );
		$this->assertSame( $this->now + 300, $retries[0]['timestamp'] );
	}

	public function test_s7_an_anonymous_error_class_does_not_put_its_path_in_the_log(): void {
		// PHP names it "RuntimeException@anonymous", a NUL byte, and then the full path of the file.
		self::crashWith( new class( 'secret' ) extends \RuntimeException {} );

		$this->scheduler()->handleDaily();

		$message = ( new StatusStore() )->read()['log'][0]['message'];
		$this->assertStringStartsWith( 'The push crashed (RuntimeException@anonymous in SchedulerTest.php:', $message );
		$this->assertStringNotContainsString( '/', $message );
		$this->assertStringNotContainsString( "\0", $message );
	}

	public function test_s7_a_crash_during_the_request_itself_is_logged_too(): void {
		$GLOBALS['lusc_http_response'] = new class() {
			public function get_error_message(): string {
				throw new \TypeError( 'x' );
			}
		};

		$this->scheduler()->handleDaily();

		$status = ( new StatusStore() )->read();
		$this->assertCount( 1, $status['log'] );
		$this->assertStringStartsWith( 'The push crashed (TypeError in ', $status['log'][0]['message'] );
		$this->assertCount( 1, self::planned( Scheduler::HOOK_RETRY ) );
	}

	public function test_s11_a_crashed_history_chunk_gets_a_row_and_the_chain_goes_on(): void {
		$this->seedOldestOrder( '2025-01-15 12:00:00' );
		self::crashWith( new \TypeError( 'x' ) );

		$this->scheduler()->handleBackfillChunk( 0, 6 );

		$row = ( new StatusStore() )->read()['log'][0];
		$this->assertSame( 'backfill', $row['kind'] );
		$this->assertSame( '2025-01…2025-06', $row['window'] );
		$this->assertStringStartsWith( 'The push crashed (TypeError in ', $row['message'] );
		$next = self::planned( Scheduler::HOOK_BACKFILL );
		$this->assertCount( 1, $next );
		$this->assertSame( 6, $next[0]['args']['offset_months'] );
	}

	public function test_unschedule_all_clears_the_group(): void {
		$this->scheduler()->ensureScheduled();
		Scheduler::enqueuePushNow();
		$this->assertNotEmpty( $GLOBALS['lusc_test_actions'] );

		Scheduler::unscheduleAll();
		$this->assertSame( [], $GLOBALS['lusc_test_actions'] );
	}

	// --- Retry ladder -------------------------------------------------------

	public function test_retry_ladder_schedules_5m_30m_2h_then_stops(): void {
		$GLOBALS['lusc_http_response'] = new \LuscTestError( 'connection refused' );
		$scheduler                     = $this->scheduler();

		$scheduler->handleDaily();
		$retries = array_values( array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_RETRY === $a['hook'] ) );
		$this->assertCount( 1, $retries );
		$this->assertSame( $this->now + 300, $retries[0]['timestamp'] );
		$this->assertSame( [ 'kind' => 'daily', 'attempt' => 2 ], $retries[0]['args'] );

		$scheduler->handleRetry( 'daily', 2 );
		$scheduler->handleRetry( 'daily', 3 );
		$retries = array_values( array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_RETRY === $a['hook'] ) );
		$this->assertCount( 3, $retries );
		$this->assertSame( $this->now + 1800, $retries[1]['timestamp'] );
		$this->assertSame( $this->now + 7200, $retries[2]['timestamp'] );

		// 4th attempt (3rd retry) failing must NOT schedule another retry.
		$scheduler->handleRetry( 'daily', 4 );
		$retries = array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_RETRY === $a['hook'] );
		$this->assertCount( 3, $retries, 'ladder must stop after the 3rd retry' );

		$status = ( new StatusStore() )->read();
		$this->assertSame( 4, $status['consecutive_failures'] );
		$this->assertSame( 'failed', $status['last_result'] );
	}

	public function test_success_schedules_no_retry_and_records_ok(): void {
		$GLOBALS['lusc_http_response'] = [
			'response' => [ 'code' => 200 ],
			'body'     => '{"imported":0}',
		];

		$this->scheduler()->handleDaily();

		$this->assertSame( [], array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_RETRY === $a['hook'] ) );
		$status = ( new StatusStore() )->read();
		$this->assertSame( 'ok', $status['last_result'] );
		$this->assertSame( 'daily', $status['log'][0]['kind'] );
		$this->assertSame( '2026-05…2026-07', $status['log'][0]['window'] );
	}

	// --- Backfill chain -----------------------------------------------------

	/**
	 * Fake just enough of an order for the oldest-month lookup.
	 */
	private function seedOldestOrder( string $datetime ): void {
		$createdAt                   = self::at( $datetime );
		$GLOBALS['lusc_test_orders'] = [
			new class( $createdAt ) {
				public function __construct( private \DateTimeImmutable $at ) {}

				public function get_date_created(): \DateTimeImmutable {
					return $this->at;
				}
			},
		];
	}

	public function test_backfill_chunk_pushes_and_schedules_next_chunk(): void {
		$GLOBALS['lusc_http_response'] = [
			'response' => [ 'code' => 200 ],
			'body'     => '{"imported":0}',
		];
		$this->seedOldestOrder( '2025-01-15 12:00:00' ); // 16 months before rolling start.

		$this->scheduler()->handleBackfillChunk( 0, 6 );

		$backfills = array_values( array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_BACKFILL === $a['hook'] ) );
		$this->assertCount( 1, $backfills, 'next chunk must be scheduled' );
		$this->assertSame(
			[ 'offset_months' => 6, 'chunk_size' => 6 ],
			$backfills[0]['args']
		);

		$status = ( new StatusStore() )->read();
		$this->assertSame( 'backfill', $status['log'][0]['kind'] );
		$this->assertSame( '2025-01…2025-06', $status['log'][0]['window'] );
	}

	public function test_backfill_final_chunk_enqueues_rolling_window_push_and_stops(): void {
		$GLOBALS['lusc_http_response'] = [
			'response' => [ 'code' => 200 ],
			'body'     => '{"imported":0}',
		];
		$this->seedOldestOrder( '2025-11-03 09:00:00' ); // Exactly one 6-month chunk before 2026-05.

		$this->scheduler()->handleBackfillChunk( 0, 6 );

		$this->assertSame(
			[],
			array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_BACKFILL === $a['hook'] ),
			'no further chunk after reaching the rolling window'
		);
		$pushNow = array_values( array_filter( $GLOBALS['lusc_test_actions'], fn ( $a ) => Scheduler::HOOK_PUSH_NOW === $a['hook'] ) );
		$this->assertCount( 1, $pushNow, 'chain completion refreshes the rolling window' );

		$this->assertSame( '2025-11…2026-04', ( new StatusStore() )->read()['log'][0]['window'] );
	}

	public function test_backfill_with_no_orders_does_nothing(): void {
		$GLOBALS['lusc_test_orders'] = [];

		$this->scheduler()->handleBackfillChunk( 0, 6 );

		$this->assertSame( [], $GLOBALS['lusc_test_actions'] );
	}

	// --- Order queries (specs/08) --------------------------------------------

	/**
	 * Without an explicit type WooCommerce also returns refunds, which have their own date and
	 * the status "completed". A backfill chunk makes both order queries of the plugin.
	 */
	public function test_r1_every_order_query_asks_for_counted_orders_only(): void {
		$GLOBALS['lusc_http_response'] = [
			'response' => [ 'code' => 200 ],
			'body'     => '{"imported":0}',
		];
		$this->seedOldestOrder( '2025-11-03 09:00:00' );

		$this->scheduler()->handleBackfillChunk( 0, 6 );

		$queries = $GLOBALS['lusc_test_order_queries'];
		$this->assertCount( 2, $queries, 'one oldest-order query and one window query' );
		$this->assertSame( 1, $queries[0]['limit'], 'the first query is the oldest-order lookup' );
		$this->assertArrayHasKey( 'date_created', $queries[1], 'the second query is the window' );
		foreach ( $queries as $query ) {
			$this->assertSame( 'shop_order', $query['type'] ?? null, 'a query without a type also returns refunds' );
			$this->assertSame( [ 'completed', 'processing' ], $query['status'] );
		}
	}
}
