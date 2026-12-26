<?php
/**
 * Covers the trip log: what it writes, how it prunes and how it reads (SPEC F11, §10).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Log\Trips;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use Performant\CircuitBreaker\Tests\Lab\TestClock;

/**
 * Covers Log\Trips.
 */
class TripsTest extends LifecycleTestCase {

	/**
	 * The clock.
	 *
	 * @var TestClock
	 */
	private $clock;

	/**
	 * The log under test.
	 *
	 * @var Trips
	 */
	private $trips;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		$this->clock = new TestClock();
		$this->trips = new Trips( $this->clock );
		$this->trips->register();
	}

	public function tear_down() {
		$this->trips->unregister();
		remove_all_filters( 'perfbreaker_log_limits' );
		parent::tear_down();
	}

	/**
	 * All rows, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function rows(): array {
		global $wpdb;
		$table = Lifecycle::table();
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
	}

	/**
	 * Stores a row recorded some days before the clock's now.
	 *
	 * @param string $host Host.
	 * @param int    $days Age in days.
	 */
	private function insert_row( string $host, int $days ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup.
			Lifecycle::table(),
			array(
				'recorded_at' => gmdate( 'Y-m-d H:i:s', $this->clock->__invoke() - $days * DAY_IN_SECONDS ),
				'host'        => $host,
				'event'       => 'closed',
			)
		);
	}

	/**
	 * Fires a transition and runs the shutdown callback.
	 *
	 * @param string $host   Host.
	 * @param string $event  Event.
	 * @param array  $record Record.
	 */
	private function fire( string $host, string $event, array $record = array() ): void {
		do_action( 'perfbreaker_transition', $host, $event, $record );
		$this->trips->flush();
	}

	public function test_a_transition_writes_one_row() {
		$this->fire(
			'a.example.test',
			'tripped',
			array(
				'last_error' => 'cURL error 28',
				'plugin'     => 'acme',
			)
		);

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'a.example.test', $rows[0]['host'] );
		$this->assertSame( 'tripped', $rows[0]['event'] );
		$this->assertSame( 'cURL error 28', $rows[0]['detail'] );
		$this->assertSame( 'acme', $rows[0]['plugin'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->clock->__invoke() ), $rows[0]['recorded_at'] );
	}

	public function test_an_unknown_event_writes_nothing() {
		$this->fire( 'a.example.test', 'other' );
		$this->assertSame( array(), $this->rows() );
		$this->assertFalse( has_action( 'shutdown', array( $this->trips, 'flush' ) ) );
	}

	public function test_no_transition_means_no_work() {
		$this->assertFalse( has_action( 'shutdown', array( $this->trips, 'flush' ) ) );
		$this->assertSame( 0, QueryCounter::count( array( $this->trips, 'flush' ) ) );
	}

	public function test_one_transition_costs_an_insert_and_a_delete() {
		$count = QueryCounter::count(
			function () {
				$this->fire( 'a.example.test', 'closed' );
			}
		);
		$this->assertSame( 2, $count );
	}

	public function test_retention_removes_rows_older_than_the_limit() {
		foreach ( array( 31, 29 ) as $days ) {
			$this->insert_row( "d{$days}.example.test", $days );
		}
		$this->fire( 'new.example.test', 'closed' );

		$this->assertSame( array( 'd29.example.test', 'new.example.test' ), array_column( $this->rows(), 'host' ) );
	}

	public function test_the_cap_keeps_the_highest_ids() {
		add_filter(
			'perfbreaker_log_limits',
			static function () {
				return array( 'rows' => 100 );
			}
		);
		for ( $i = 1; $i <= 105; $i++ ) {
			do_action( 'perfbreaker_transition', "h{$i}.example.test", 'closed', array() );
		}
		$this->trips->flush();

		$rows = $this->rows();
		$this->assertCount( 100, $rows );
		$this->assertSame( 'h6.example.test', $rows[0]['host'] );
		$this->assertSame( 'h105.example.test', $rows[99]['host'] );
	}

	public function test_the_limits_are_clamped() {
		add_filter(
			'perfbreaker_log_limits',
			static function () {
				return array(
					'days' => 0,
					'rows' => 5,
				);
			}
		);
		$this->insert_row( 'old.example.test', 2 );
		for ( $i = 1; $i <= 10; $i++ ) {
			do_action( 'perfbreaker_transition', "h{$i}.example.test", 'closed', array() );
		}
		$this->trips->flush();

		$hosts = array_column( $this->rows(), 'host' );
		$this->assertNotContains( 'old.example.test', $hosts ); // days 0 became 1.
		$this->assertCount( 10, $hosts ); // rows 5 became 100.
	}

	public function test_a_missing_table_means_no_write_and_no_error() {
		delete_option( Lifecycle::VERSION_OPTION );
		$count = QueryCounter::count(
			function () {
				$this->fire( 'a.example.test', 'closed' );
			}
		);
		$this->assertSame( 0, $count );
		$this->assertSame( array(), $this->trips->recent() );
	}

	public function test_recent_reads_newest_first_and_by_host() {
		$this->fire( 'a.example.test', 'tripped' );
		$this->fire( 'b.example.test', 'tripped' );
		$this->fire( 'b.example.test', 'closed' );

		$recent = $this->trips->recent( 2 );
		$this->assertCount( 2, $recent );
		$this->assertGreaterThan( $recent[1]['id'], $recent[0]['id'] );
		$this->assertSame( 'closed', $recent[0]['event'] );

		$only_b = $this->trips->recent( 20, 'b.example.test' );
		$this->assertSame( array( 'b.example.test', 'b.example.test' ), array_column( $only_b, 'host' ) );
	}

	public function test_no_row_holds_a_path_or_query() {
		// The Recorder stores the error after Normaliser::scrub(), so the log receives the scrubbed text.
		$scrubbed = Normaliser::scrub( 'cURL error 28: Operation timed out for https://api.example.test/x?key=SECRET' );
		$this->fire( 'api.example.test', 'tripped', array( 'last_error' => $scrubbed ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		foreach ( $rows as $row ) {
			$this->assertStringNotContainsString( 'SECRET', implode( ' ', $row ) );
			$this->assertStringNotContainsString( '/x', implode( ' ', $row ) );
		}
	}

	public function test_a_failed_insert_stops_the_writes_and_the_pruning() {
		$this->insert_row( 'old.example.test', 31 );
		$queries = array();
		$inserts = 0;
		$fail    = static function ( $query ) use ( &$queries, &$inserts ) {
			$queries[] = $query;
			if ( 0 === strpos( $query, 'INSERT' ) && 2 === ++$inserts ) {
				return 'SELECT * FROM perfbreaker_no_such_table';
			}
			return $query;
		};
		add_filter( 'query', $fail );

		do_action( 'perfbreaker_transition', 'a.example.test', 'closed', array() );
		do_action( 'perfbreaker_transition', 'b.example.test', 'closed', array() );
		$this->trips->flush();
		remove_filter( 'query', $fail );

		$deletes = array_filter( $queries, static fn( $query ) => 0 === strpos( $query, 'DELETE' ) );
		$this->assertSame( array(), $deletes );
		$this->assertSame( array( 'old.example.test', 'a.example.test' ), array_column( $this->rows(), 'host' ) );
	}

	public function test_a_non_array_record_writes_a_row_without_a_warning() {
		do_action( 'perfbreaker_transition', 'a.example.test', 'tripped', 'not-an-array' );
		$this->trips->flush();

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '', $rows[0]['plugin'] );
		$this->assertSame( '', $rows[0]['detail'] );
	}

	public function test_the_plugin_has_a_trip_log() {
		$this->assertInstanceOf( Trips::class, Plugin::trips() );
	}
}
