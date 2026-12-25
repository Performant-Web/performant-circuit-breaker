<?php
/**
 * Tests for the test lab itself: the scripted HTTP host, the test clock and the query counter.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use Performant\CircuitBreaker\Tests\Lab\TestClock;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers the helpers that milestone 1 and 2 tests rely on (SPEC §12).
 */
class LabTest extends WP_UnitTestCase {

	/**
	 * Lab installed for each test, removed after.
	 *
	 * @var HttpLab
	 */
	private $lab;

	protected function setUp(): void {
		parent::setUp();
		$this->lab = new HttpLab();
		$this->lab->install();
	}

	protected function tearDown(): void {
		$this->lab->reset();
		parent::tearDown();
	}

	private function timeout_error(): WP_Error {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received' );
	}

	public function test_scripted_answers_are_used_in_order_and_the_last_one_repeats() {
		$this->lab->script( 'api.example.test', array( $this->timeout_error(), $this->timeout_error(), 200 ) );

		$first  = wp_remote_get( 'https://api.example.test/x' );
		$second = wp_remote_get( 'https://api.example.test/x' );
		$third  = wp_remote_get( 'https://api.example.test/x' );
		$fourth = wp_remote_get( 'https://api.example.test/x' );

		$this->assertInstanceOf( WP_Error::class, $first );
		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $third ) );
		$this->assertSame( 200, wp_remote_retrieve_response_code( $fourth ) );
		$this->assertSame( 4, $this->lab->calls( 'api.example.test' ) );
	}

	public function test_a_host_with_no_script_answers_200() {
		$response = wp_remote_get( 'https://unscripted.example.test/' );

		$this->assertSame( 200, wp_remote_retrieve_response_code( $response ) );
		$this->assertSame( 1, $this->lab->calls( 'unscripted.example.test' ) );
	}

	public function test_http_api_debug_sees_each_answer_with_its_context_and_url() {
		$this->lab->script( 'api.example.test', array( $this->timeout_error(), 503 ) );
		$seen = array();
		add_action(
			'http_api_debug',
			static function ( $answer, $context, $transport, $args, $url ) use ( &$seen ) {
				$seen[] = array( $answer, $context, $url );
			},
			10,
			5
		);

		wp_remote_get( 'https://api.example.test/x' );
		wp_remote_get( 'https://api.example.test/x' );

		$this->assertCount( 2, $seen );
		$this->assertInstanceOf( WP_Error::class, $seen[0][0] );
		$this->assertSame( 'response', $seen[0][1] );
		$this->assertSame( 'https://api.example.test/x', $seen[0][2] );
		$this->assertSame( 503, wp_remote_retrieve_response_code( $seen[1][0] ) );
		$this->assertSame( 'response', $seen[1][1] );
	}

	public function test_a_callback_earlier_than_the_lab_stops_the_call_before_the_network() {
		add_filter(
			'pre_http_request',
			function () {
				return $this->timeout_error();
			},
			1,
			3
		);

		$response = wp_remote_get( 'https://api.example.test/x' );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 0, $this->lab->calls( 'api.example.test' ) );
	}

	public function test_last_args_holds_the_timeout_passed_to_the_call() {
		wp_remote_get( 'https://api.example.test/x', array( 'timeout' => 3 ) );

		$args = $this->lab->last_args( 'api.example.test' );

		$this->assertIsArray( $args );
		$this->assertSame( 3, $args['timeout'] );
		$this->assertNull( $this->lab->last_args( 'never-called.example.test' ) );
	}

	public function test_reset_removes_scripts_and_counts() {
		$this->lab->script( 'api.example.test', array( 500 ) );
		wp_remote_get( 'https://api.example.test/x' );

		$this->lab->reset();
		$this->lab->install();
		$response = wp_remote_get( 'https://api.example.test/x' );

		$this->assertSame( 200, wp_remote_retrieve_response_code( $response ) );
		$this->assertSame( 1, $this->lab->calls( 'api.example.test' ) );
	}

	public function test_test_clock_returns_its_start_then_advances() {
		$clock = new TestClock();
		$start = $clock();

		$this->assertSame( 1767225600, $start );

		$clock->advance( 60 );

		$this->assertSame( $start + 60, $clock() );
	}

	public function test_query_counter_counts_queries_run_by_the_callback() {
		global $wpdb;

		$count = QueryCounter::count(
			static function () use ( $wpdb ) {
				$wpdb->query( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Counting a raw query is the point.
			}
		);

		$this->assertSame( 1, $count );
	}
}
