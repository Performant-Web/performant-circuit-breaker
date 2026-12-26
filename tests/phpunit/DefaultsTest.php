<?php
/**
 * Drills the shipped defaults (SPEC §9) against a dead host, flaky hosts, a slow trickle and a 4xx storm.
 * SPEC §15 question 4. No network and no sleep: the test clock moves by the stated intervals.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\TimeoutLimiter;
use WP_Error;

/**
 * Only a host that only fails may trip (SPEC §9 Defaults: five failures in 60 seconds is a pattern).
 */
class DefaultsTest extends GateTestCase {

	public function set_up() {
		parent::set_up();
		$this->set_mode( 'all' );
	}

	/**
	 * One call to the host.
	 *
	 * @return mixed
	 */
	private function call() {
		return wp_remote_get( 'https://' . self::HOST . '/x' );
	}

	/**
	 * A transport timeout, as cURL reports it.
	 *
	 * @return WP_Error
	 */
	private function timeout(): WP_Error {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	/**
	 * The host's state from the store.
	 *
	 * @return string
	 */
	private function state(): string {
		return $this->store->get( self::HOST )['state'];
	}

	/**
	 * Calls the host $calls times, $step seconds apart, answering the nth call with $answer( n ).
	 *
	 * @param int      $calls  Number of calls.
	 * @param int      $step   Seconds between calls.
	 * @param callable $answer Returns a WP_Error or a status code for call n (zero-based).
	 * @return string[] The host's state after each call.
	 */
	private function drill( int $calls, int $step, callable $answer ): array {
		$this->lab->script( self::HOST, array_map( $answer, range( 0, $calls - 1 ) ) );
		$states = array();
		for ( $i = 0; $i < $calls; $i++ ) {
			$this->call();
			$states[] = $this->state();
			$this->clock->advance( $step );
		}
		return $states;
	}

	public function test_a_dead_host_trips_on_the_fifth_timeout_and_is_tried_after_five_minutes() {
		$this->lab->script( self::HOST, array( $this->timeout() ) );

		for ( $i = 0; $i < 4; $i++ ) {
			$this->call();
			$this->assertSame( 'closed', $this->state() );
			$this->clock->advance( 5 );
		}
		$this->call();
		$this->assertSame( 'open', $this->state() );
		$this->assertSame( 5, $this->lab->calls( self::HOST ) );
		$this->clock->advance( 5 );

		// Calls from 25 s to 315 s are blocked without reaching the network.
		for ( $i = 0; $i < 59; $i++ ) {
			$this->assertSame( 'perfbreaker_open', $this->call()->get_error_code() );
			$this->clock->advance( 5 );
		}
		$this->assertSame( 5, $this->lab->calls( self::HOST ) );

		// At 320 s, five minutes after the trip, one trial goes through with a timeout of 3 s at most.
		$this->call();
		$this->assertSame( 6, $this->lab->calls( self::HOST ) );
		$this->assertEquals( 3, $this->lab->last_args( self::HOST )['timeout'] );
		$this->assertSame( 'open', $this->state() );
		$this->assertSame( 600, $this->store->get( self::HOST )['pause'] );
	}

	public function test_a_flaky_host_every_fourth_call_at_five_second_intervals_never_trips() {
		$states = $this->drill( 120, 5, fn( $i ) => 3 === $i % 4 ? $this->timeout() : 200 );

		$this->assertNotContains( 'open', $states );
		$this->assertSame( 120, $this->lab->calls( self::HOST ) );
	}

	public function test_a_flaky_but_busy_host_every_fourth_call_at_one_second_intervals_never_trips() {
		$states = $this->drill( 120, 1, fn( $i ) => 3 === $i % 4 ? $this->timeout() : 200 );

		$this->assertNotContains( 'open', $states );
		$this->assertSame( 120, $this->lab->calls( self::HOST ) );
	}

	public function test_a_slow_trickle_of_timeouts_every_fifteen_seconds_never_trips() {
		// Four failures fall in any 60 s window: one short of the five that trip.
		$states = $this->drill( 21, 15, fn() => $this->timeout() );

		$this->assertNotContains( 'open', $states );
		$this->assertSame( 21, $this->lab->calls( self::HOST ) );
	}

	public function test_a_storm_of_404_and_500_answers_never_trips() {
		// Answers that show the host is alive (SPEC §6 rule 10). All 100 land in one second, inside the 60 s window.
		$states = $this->drill( 100, 0, fn( $i ) => $i < 50 ? 404 : 500 );

		$this->assertNotContains( 'open', $states );
		$this->assertSame( 100, $this->lab->calls( self::HOST ) );
	}

	/**
	 * Sets up F13 with a host that answers in 2.5 s: a call with a timeout under 2.5 s times out, any other succeeds.
	 *
	 * @return TimeoutLimiter The limiter, to be unregistered by the test.
	 */
	private function slow_but_working_host(): TimeoutLimiter {
		( new Mode() )->update_timeout( true, 2 );
		Plugin::limiter()->unregister();
		$limiter = new TimeoutLimiter( $this->store, $this->clock );
		$limiter->register();
		$timeout = $this->timeout();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $timeout ) {
				$answer = (float) $args['timeout'] < 2.5 ? $timeout : array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, as the lab fires it.
				do_action( 'http_api_debug', $answer, 'response', 'WpOrg\\Requests\\Requests', $args, $url );
				return $answer;
			},
			5,
			3
		);
		return $limiter;
	}

	public function test_a_slow_but_working_host_is_never_shortened_and_never_trips() {
		$limiter = $this->slow_but_working_host();
		$states  = array();
		for ( $i = 0; $i < 30; $i++ ) {
			wp_remote_get( 'https://' . self::HOST . '/x', array( 'timeout' => 30 ) );
			$states[] = $this->state();
			$this->clock->advance( 1 );
		}
		$limiter->unregister();
		Plugin::limiter()->register();

		// Every answer is a success, which empties the failure count: the host never has the two failures F13 waits for.
		$this->assertNotContains( 'open', $states );
		$this->assertSame( array(), $this->store->get( self::HOST )['failures'] );
	}

	public function test_a_slow_host_that_also_failed_twice_is_cut_off_and_trips_on_the_fifth_failure() {
		$limiter = $this->slow_but_working_host();
		$record  = $this->store->get( self::HOST );

		$record['failures'] = array( $this->clock->__invoke() - 2, $this->clock->__invoke() - 1 );
		$this->store->put( self::HOST, $record );
		$states = array();
		for ( $i = 0; $i < 3; $i++ ) {
			wp_remote_get( 'https://' . self::HOST . '/x', array( 'timeout' => 30 ) );
			$states[] = $this->state();
			$this->clock->advance( 1 );
		}
		$limiter->unregister();
		Plugin::limiter()->register();

		// Shortened to 2 s, the 2.5 s answer is cut off each time and counts as a failure: two earlier plus three.
		$this->assertSame( array( 'closed', 'closed', 'open' ), $states );
	}
}
