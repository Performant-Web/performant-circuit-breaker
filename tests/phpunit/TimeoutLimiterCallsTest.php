<?php
/**
 * Covers F13: the limiter lowers the timeout of a failing host and records a shortened timeout as such.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\Request\TimeoutLimiter;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_Error;

/**
 * The limiter on scripted calls.
 */
class TimeoutLimiterCallsTest extends GateTestCase {

	/**
	 * The limiter under test.
	 *
	 * @var TimeoutLimiter
	 */
	private $limiter;

	public function set_up() {
		parent::set_up();
		$this->observer->unregister();
		Plugin::limiter()->unregister();
		$this->limiter  = new TimeoutLimiter( $this->store, $this->clock );
		$this->observer = new Observer( $this->store, $this->gate, $this->clock, null, $this->limiter );
		$this->limiter->register();
		$this->observer->register();
		Plugin::requests()->reset();
	}

	public function tear_down() {
		$this->limiter->unregister();
		Plugin::limiter()->register();
		Plugin::requests()->reset();
		parent::tear_down();
	}

	private function enable( string $mode = 'all', array $chosen = array() ): void {
		$this->set_mode( $mode, $chosen );
		( new Mode() )->update_timeout( true, 2 );
	}

	private function fail_times( int $n, string $host = self::HOST, string $state = 'closed' ): void {
		$record             = $this->store->get( $host );
		$record['state']    = $state;
		$record['failures'] = array_fill( 0, $n, $this->clock->__invoke() - 5 );
		$this->store->put( $host, $record );
	}

	private function timeout_for( string $host = self::HOST, array $args = array( 'timeout' => 30 ) ) {
		wp_remote_get( 'https://' . $host . '/x', $args );
		return $this->lab->last_args( $host )['timeout'];
	}

	public function test_setting_off_or_mode_off_keeps_the_timeout() {
		$this->set_mode( 'all' );
		$this->fail_times( 4 );
		$this->assertSame( 30, $this->timeout_for() );

		$this->enable( 'off' );
		$this->assertSame( 30, $this->timeout_for() );
	}

	public function test_a_host_with_two_failures_is_lowered_never_raised() {
		$this->enable();
		$this->fail_times( 2 );
		$this->assertEquals( 2, $this->timeout_for() );
		$this->assertEquals( 1, $this->timeout_for( self::HOST, array( 'timeout' => 1 ) ) );
	}

	public function test_a_host_with_no_failures_keeps_the_timeout() {
		$this->enable();
		$this->assertSame( 30, $this->timeout_for() );
		$this->fail_times( 1 );
		$this->assertSame( 30, $this->timeout_for() );
	}

	public function test_failures_outside_the_window_do_not_count() {
		$this->enable();
		$this->fail_times( 3 );
		$this->clock->advance( 4000 );
		$this->assertSame( 30, $this->timeout_for() );
	}

	public function test_protected_hosts_and_streams_are_not_lowered() {
		( new \Performant\CircuitBreaker\Policy\NeverBlock() )->save( array( 'hosts' => array( 'mine.example.test' ) ) );
		$this->enable();
		add_filter( 'perfbreaker_protected_hosts', static fn() => array( 'api.stripe.com' ) );
		$own = wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( array( 'api.wordpress.org', 'api.stripe.com', $own ) as $host ) {
			$this->fail_times( 4, $host );
			$this->assertSame( 30, $this->timeout_for( $host ), $host );
		}
		$this->fail_times( 4, 'mine.example.test' );
		$this->assertSame( 30, $this->timeout_for( 'mine.example.test' ) );

		$this->fail_times( 4 );
		$args = array(
			'timeout'  => 30,
			'stream'   => true,
			'filename' => wp_tempnam(),
		);
		$this->assertSame( 30, $this->timeout_for( self::HOST, $args ) );
	}

	public function test_a_trial_keeps_the_gate_cap() {
		$this->enable();
		$this->fail_times( 4, self::HOST, 'open' );
		$record                  = $this->store->get( self::HOST );
		$record['next_trial_at'] = $this->clock->__invoke() - 1;
		$this->store->put( self::HOST, $record );
		$this->assertEquals( 3, $this->timeout_for() );
	}

	public function test_mode_chosen_lowers_only_a_chosen_host() {
		$this->enable( 'chosen', array( 'other.example.test' ) );
		$this->fail_times( 3 );
		$this->assertSame( 30, $this->timeout_for() );
	}

	public function test_mode_chosen_lowers_a_chosen_host() {
		$this->enable( 'chosen', array( self::HOST ) );
		$this->fail_times( 3 );
		$this->assertEquals( 2, $this->timeout_for() );
	}

	public function test_a_shortened_timeout_is_recorded_as_such() {
		$this->enable();
		$this->fail_times( 2 );
		$this->lab->script( self::HOST, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );
		wp_remote_get( 'https://' . self::HOST . '/x', array( 'timeout' => 30 ) );

		$record = $this->store->get( self::HOST );
		$this->assertCount( 3, $record['failures'] );
		$this->assertStringEndsWith( '(shortened timeout: 2 s)', $record['last_error'] );

		$buffer = new \ReflectionProperty( Plugin::requests(), 'buffer' );
		$buffer->setAccessible( true );
		$rows = $buffer->getValue( Plugin::requests() );
		$this->assertSame( 'timeout_shortened', end( $rows )['result'] );
	}

	public function test_a_shortened_call_that_succeeds_empties_the_count() {
		$this->enable();
		$this->fail_times( 2 );
		$this->lab->script( self::HOST, array( 200 ) );
		wp_remote_get( 'https://' . self::HOST . '/x', array( 'timeout' => 30 ) );
		$this->assertSame( array(), $this->store->get( self::HOST )['failures'] );
	}

	public function test_a_lowered_call_adds_no_queries() {
		$this->enable();
		$this->fail_times( 2 );
		$this->lab->script( self::HOST, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );
		wp_load_alloptions( true );

		$seen = array();
		add_filter( 'query', function ( $q ) use ( &$seen ) { $seen[] = $q; return $q; } );
		$queries = QueryCounter::count(
			static function () {
				wp_remote_get( 'https://' . self::HOST . '/x', array( 'timeout' => 30 ) );
			}
		);

		$this->assertSame( 2, $this->lab->last_args( self::HOST )['timeout'] );
		$this->assertSame( 0, $queries, implode( "\n", $seen ) );
	}
}
