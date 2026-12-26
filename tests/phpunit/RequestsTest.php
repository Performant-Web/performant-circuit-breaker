<?php
/**
 * Covers the request log: what it writes, when, how it prunes and how it reads (SPEC F12, §10).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Log\Requests;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\Gate;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use Performant\CircuitBreaker\Tests\Lab\TestClock;
use WP_Error;

/**
 * Covers Log\Requests with the Observer and the Gate feeding it.
 */
class RequestsTest extends LifecycleTestCase {

	const HOST = 'api.example.test';

	/**
	 * The scripted network.
	 *
	 * @var HttpLab
	 */
	private $lab;

	/**
	 * The clock.
	 *
	 * @var TestClock
	 */
	private $clock;

	/**
	 * The log under test.
	 *
	 * @var Requests
	 */
	private $requests;

	/**
	 * The gate.
	 *
	 * @var Gate
	 */
	private $gate;

	/**
	 * The observer.
	 *
	 * @var Observer
	 */
	private $observer;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		delete_option( Store::OPTION );
		delete_option( Mode::OPTION );
		Plugin::gate()->unregister();
		Plugin::observer()->unregister();
		$this->clock    = new TestClock();
		$store          = new Store( $this->clock );
		$this->requests = new Requests( $this->clock );
		$this->gate     = new Gate( $store, $this->clock, $this->requests );
		$this->observer = new Observer( $store, $this->gate, $this->clock, $this->requests );
		$this->gate->register();
		$this->observer->register();
		$this->lab = new HttpLab();
		$this->lab->install();
	}

	public function tear_down() {
		$this->observer->unregister();
		$this->gate->unregister();
		$this->requests->reset();
		Plugin::gate()->register();
		Plugin::observer()->register();
		$this->lab->reset();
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
		$table = Lifecycle::requests_table();
		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
	}

	/**
	 * Inserts rows directly.
	 *
	 * @param int $count Number of rows.
	 * @param int $days  Their age in days.
	 */
	private function seed( int $count, int $days = 0 ): void {
		global $wpdb;
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup.
				Lifecycle::requests_table(),
				array(
					'recorded_at' => gmdate( 'Y-m-d H:i:s', $this->clock->__invoke() - $days * DAY_IN_SECONDS ),
					'host'        => 'seed.test',
					'result'      => '200',
				)
			);
		}
	}

	public function test_a_call_writes_one_row_without_the_url() {
		wp_remote_get( 'https://' . self::HOST . '/x?key=SECRET' );
		$this->requests->flush();

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( self::HOST, $rows[0]['host'] );
		$this->assertSame( '200', $rows[0]['result'] );
		$this->assertNotNull( $rows[0]['duration_ms'] );
		$dump = wp_json_encode( $rows );
		$this->assertStringNotContainsString( 'SECRET', $dump );
		$this->assertStringNotContainsString( '/x', $dump );
	}

	public function test_a_blocked_call_is_logged_as_blocked_with_no_duration() {
		( new Mode() )->update( 'all', array() );
		$this->lab->script( self::HOST, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );
		for ( $i = 0; $i < 5; $i++ ) {
			wp_remote_get( 'https://' . self::HOST . '/x' );
		}
		$this->requests->flush();
		$calls = $this->lab->calls( self::HOST );

		wp_remote_get( 'https://' . self::HOST . '/x' );
		$this->requests->flush();

		$this->assertSame( $calls, $this->lab->calls( self::HOST ) );
		$rows = $this->rows();
		$last = end( $rows );
		$this->assertSame( 'blocked', $last['result'] );
		$this->assertNull( $last['duration_ms'] );
	}

	public function test_a_timeout_and_a_404_give_their_results() {
		$this->lab->script( 'a.example.test', array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );
		$this->lab->script( 'b.example.test', array( 404 ) );
		wp_remote_get( 'https://a.example.test/' );
		wp_remote_get( 'https://b.example.test/' );
		$this->requests->flush();

		$this->assertSame( array( 'timeout', '404' ), wp_list_pluck( $this->rows(), 'result' ) );
	}

	public function test_no_outside_call_adds_no_query_and_no_row() {
		$queries = QueryCounter::count( fn() => $this->requests->flush() );
		$this->assertSame( 0, $queries );
		$this->assertSame( array(), $this->rows() );
		$this->assertFalse( has_action( 'shutdown', array( $this->requests, 'flush' ) ) );
	}

	public function test_three_calls_are_written_at_shutdown_with_one_insert_and_one_delete() {
		for ( $i = 0; $i < 3; $i++ ) {
			wp_remote_get( 'https://' . self::HOST . '/' );
		}
		$this->assertSame( array(), $this->rows() );

		$queries = QueryCounter::count( fn() => $this->requests->flush() );

		$this->assertCount( 3, $this->rows() );
		$this->assertSame( 2, $queries );
	}

	public function test_pruning_removes_old_rows_and_rows_beyond_the_limit() {
		add_filter(
			'perfbreaker_log_limits',
			fn() => array(
				'days' => 1,
				'rows' => 100,
			)
		);
		$this->seed( 3, 2 );
		$this->seed( 120 );

		wp_remote_get( 'https://' . self::HOST . '/' );
		$this->requests->flush();

		$rows = $this->rows();
		$this->assertCount( 100, $rows );
		$this->assertSame( self::HOST, end( $rows )['host'] );
		$this->assertSame( array(), array_filter( $rows, fn( $r ) => $r['recorded_at'] < gmdate( 'Y-m-d H:i:s', $this->clock->__invoke() - DAY_IN_SECONDS ) ) );
	}

	public function test_with_schema_version_1_nothing_is_written_and_page_errors() {
		update_option( Lifecycle::VERSION_OPTION, 1 );
		wp_remote_get( 'https://' . self::HOST . '/' );
		$this->requests->flush();

		$this->assertSame( array(), $this->rows() );
		$page = $this->requests->page( 1 );
		$this->assertWPError( $page );
		$this->assertSame( 'perfbreaker_requests_unreadable', $page->get_error_code() );
	}

	public function test_page_two_of_120_rows_is_rows_51_to_100_newest_first() {
		$this->seed( 120 );
		$all  = array_reverse( wp_list_pluck( $this->rows(), 'id' ) );
		$page = $this->requests->page( 2 );

		$this->assertSame( 120, $page['total'] );
		$this->assertSame( array_map( 'intval', array_slice( $all, 50, 50 ) ), wp_list_pluck( $page['rows'], 'id' ) );
		$this->assertNull( $page['rows'][0]['duration_ms'] );
	}
}
