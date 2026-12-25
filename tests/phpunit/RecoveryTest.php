<?php
/**
 * Covers the trial and recovery path through Gate, Observer and Recorder (SPEC F4).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use WP_Error;

/**
 * Covers recovery.
 */
class RecoveryTest extends GateTestCase {

	/**
	 * Count of trial events.
	 *
	 * @var int
	 */
	private $trials = 0;

	public function set_up() {
		parent::set_up();
		$this->trials = 0;
		add_action(
			'perfbreaker_transition',
			function ( $host, $event ) {
				if ( 'trial' === $event ) {
					++$this->trials;
				}
			},
			10,
			2
		);
		$this->set_mode( 'all' );
		$this->trip();
	}

	/**
	 * One call to the host.
	 *
	 * @return mixed
	 */
	private function call() {
		return wp_remote_get( 'https://' . self::HOST . '/x' );
	}

	public function test_one_trial_after_the_pause_with_a_three_second_timeout() {
		$this->clock->advance( 299 );
		$this->assertSame( 'perfbreaker_open', $this->call()->get_error_code() );
		$this->assertSame( 5, $this->lab->calls( self::HOST ) );

		$this->clock->advance( 1 );
		$this->call();

		$this->assertSame( 6, $this->lab->calls( self::HOST ) );
		$this->assertEquals( 3, $this->lab->last_args( self::HOST )['timeout'] );
		$this->assertSame( 1, $this->trials );
	}

	public function test_a_later_filter_cannot_lengthen_the_trial() {
		add_filter(
			'http_request_args',
			static function ( $args ) {
				$args['timeout'] = 30;
				return $args;
			},
			999
		);
		$this->clock->advance( 300 );
		$this->call();

		$this->assertLessThanOrEqual( 3, $this->lab->last_args( self::HOST )['timeout'] );
	}

	public function test_a_successful_trial_closes_the_host() {
		$this->lab->script( self::HOST, array( 200 ) );
		$this->clock->advance( 300 );
		$this->call();

		$record = $this->store->get( self::HOST );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertSame( array(), $record['failures'] );
		$this->assertNotInstanceOf( WP_Error::class, $this->call() );
	}

	public function test_a_failed_trial_reopens_with_a_longer_pause() {
		$this->clock->advance( 300 );
		$this->call();

		$record = $this->store->get( self::HOST );
		$this->assertSame( 'open', $record['state'] );
		$this->assertSame( 600, $record['pause'] );
		$this->assertSame( 'perfbreaker_open', $this->call()->get_error_code() );
	}

	public function test_a_second_request_during_the_trial_is_blocked() {
		$this->clock->advance( 300 );
		$this->assertTrue( $this->store->acquire_lock( self::HOST ) );

		$result = $this->call();

		$this->assertSame( 'perfbreaker_open', $result->get_error_code() );
		$this->assertStringContainsString( 'trial call is under way', $result->get_error_message() );
		$this->assertSame( 5, $this->lab->calls( self::HOST ) );
	}
}
