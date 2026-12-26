<?php
/**
 * Covers State\Recorder: the trip and recovery rules.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\State\Recorder;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use Performant\CircuitBreaker\Tests\Lab\TestClock;
use WP_UnitTestCase;

/**
 * Covers Recorder.
 */
class RecorderTest extends WP_UnitTestCase {

	const HOST = 'api.example.test';

	/**
	 * The test clock.
	 *
	 * @var TestClock
	 */
	private $clock;

	/**
	 * The store.
	 *
	 * @var Store
	 */
	private $store;

	/**
	 * The recorder.
	 *
	 * @var Recorder
	 */
	private $recorder;

	/**
	 * Events fired as [ host, event ].
	 *
	 * @var array
	 */
	private $events = array();

	public function set_up() {
		parent::set_up();
		delete_option( Store::OPTION );
		$this->events   = array();
		$this->clock    = new TestClock();
		$this->store    = new Store( $this->clock );
		$this->recorder = new Recorder( $this->store, $this->clock );
		add_action(
			'perfbreaker_transition',
			function ( $host, $event ) {
				$this->events[] = array( $host, $event );
			},
			10,
			2
		);
	}

	public function tear_down() {
		remove_all_filters( 'perfbreaker_thresholds' );
		remove_all_actions( 'perfbreaker_transition' );
		parent::tear_down();
	}

	private function fail_call( bool $trial = false, string $error = 'timed out' ) {
		$this->recorder->record(
			self::HOST,
			array(
				'outcome' => 'failure',
				'reason'  => 'timeout',
				'error'   => $error,
			),
			$trial
		);
	}

	private function succeed_call( bool $trial = false ) {
		$this->recorder->record(
			self::HOST,
			array(
				'outcome' => 'success',
				'reason'  => '',
				'error'   => '',
			),
			$trial
		);
	}

	private function open_host() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->fail_call();
		}
		$this->events = array();
	}

	private function events_named( string $name ): int {
		return count( array_filter( $this->events, fn( $e ) => $e[1] === $name ) );
	}

	public function test_five_failures_ten_seconds_apart_open_the_host() {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->fail_call();
			if ( $i < 4 ) {
				$this->clock->advance( 10 );
			}
		}
		$record = $this->store->get( self::HOST );
		$this->assertSame( 'open', $record['state'] );
		$this->assertSame( $this->clock->__invoke() + 300, $record['next_trial_at'] );
		$this->assertSame( 300, $record['pause'] );
		$this->assertSame( array(), $record['failures'] );
		$this->assertSame( array( array( self::HOST, 'tripped' ) ), $this->events );
	}

	public function test_old_failures_leave_the_window() {
		for ( $i = 0; $i < 4; $i++ ) {
			$this->fail_call();
		}
		$this->clock->advance( 61 );
		$this->fail_call();
		$record = $this->store->get( self::HOST );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertCount( 1, $record['failures'] );
	}

	public function test_a_success_resets_the_count() {
		for ( $i = 0; $i < 4; $i++ ) {
			$this->fail_call();
		}
		$this->succeed_call();
		$record = $this->store->get( self::HOST );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertSame( array(), $record['failures'] );
		$this->assertSame( array(), $this->events );
	}

	public function test_ignored_results_change_nothing_and_write_nothing() {
		$ignore = array(
			'outcome' => 'ignore',
			'reason'  => 'status',
			'error'   => '',
		);
		for ( $i = 0; $i < 5; $i++ ) {
			$this->recorder->record( self::HOST, $ignore );
		}
		$this->assertSame( 'closed', $this->store->get( self::HOST )['state'] );
		$this->assertSame( 0, QueryCounter::count( array( $this->store, 'persist' ) ) );
	}

	public function test_failed_trials_double_the_pause_up_to_the_maximum() {
		$this->open_host();
		foreach ( array( 600, 1200, 2400, 3600, 3600 ) as $pause ) {
			$this->clock->advance( 5 );
			$this->fail_call( true );
			$record = $this->store->get( self::HOST );
			$this->assertSame( $pause, $record['pause'] );
			$this->assertSame( $this->clock->__invoke() + $pause, $record['next_trial_at'] );
		}
		$this->assertSame( 5, $this->events_named( 'reopened' ) );
	}

	public function test_a_successful_trial_closes_the_host() {
		$this->open_host();
		$this->succeed_call( true );
		$record = $this->store->get( self::HOST );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertSame( 0, $record['pause'] );
		$this->assertSame( 0, $record['opened_at'] );
		$this->assertSame( 0, $record['next_trial_at'] );
		$this->assertSame( array( array( self::HOST, 'closed' ) ), $this->events );
	}

	public function test_a_failure_the_mode_let_through_keeps_next_trial_at() {
		$this->open_host();
		$before = $this->store->get( self::HOST )['next_trial_at'];
		$this->clock->advance( 20 );
		$this->fail_call();
		$record = $this->store->get( self::HOST );
		$this->assertSame( 'open', $record['state'] );
		$this->assertSame( $before, $record['next_trial_at'] );
		$this->assertSame( array(), $this->events );
	}

	public function test_thresholds_filter_changes_the_failure_count() {
		add_filter(
			'perfbreaker_thresholds',
			function ( $t ) {
				$t['failures'] = 2;
				return $t;
			}
		);
		$recorder = new Recorder( $this->store, $this->clock );
		$this->fail_call();
		$this->assertSame( 'closed', $this->store->get( self::HOST )['state'] );
		$recorder->record(
			self::HOST,
			array(
				'outcome' => 'failure',
				'reason'  => 'timeout',
				'error'   => 'x',
			)
		);
		$this->assertSame( 'open', $this->store->get( self::HOST )['state'] );
	}

	public function test_lowered_timeout_and_lower_after_have_defaults() {
		$t = ( new Recorder( $this->store, $this->clock ) )->thresholds();
		$this->assertSame( 2, $t['lowered_timeout'] );
		$this->assertSame( 2, $t['lower_after'] );
	}

	public function test_lowered_timeout_follows_the_saved_value() {
		update_option(
			Mode::OPTION,
			array(
				'mode'              => 'all',
				'chosen'            => array(),
				'shorten_timeout'   => true,
				'shortened_timeout' => 5,
			)
		);

		$this->assertSame( 5, ( new Recorder( $this->store, $this->clock ) )->thresholds()['lowered_timeout'] );
		delete_option( Mode::OPTION );
	}

	public function test_lower_after_can_be_set_by_the_filter() {
		add_filter(
			'perfbreaker_thresholds',
			function ( $t ) {
				$t['lower_after'] = 4;
				return $t;
			}
		);
		$this->assertSame( 4, ( new Recorder( $this->store, $this->clock ) )->thresholds()['lower_after'] );
	}

	public function test_lowered_timeout_is_clamped_to_one_to_ten_seconds() {
		add_filter(
			'perfbreaker_thresholds',
			function ( $t ) {
				$t['lowered_timeout'] = 30;
				return $t;
			}
		);
		$this->assertSame( 10, ( new Recorder( $this->store, $this->clock ) )->thresholds()['lowered_timeout'] );
	}

	public function test_lowered_timeout_is_at_least_one_second() {
		add_filter(
			'perfbreaker_thresholds',
			function ( $t ) {
				$t['lowered_timeout'] = 0;
				return $t;
			}
		);
		$this->assertSame( 1, ( new Recorder( $this->store, $this->clock ) )->thresholds()['lowered_timeout'] );
	}

	public function test_lower_after_is_at_least_one_and_at_most_the_failure_count() {
		add_filter(
			'perfbreaker_thresholds',
			function ( $t ) {
				$t['failures']    = 3;
				$t['lower_after'] = 9;
				return $t;
			}
		);
		$this->assertSame( 3, ( new Recorder( $this->store, $this->clock ) )->thresholds()['lower_after'] );
	}

	public function test_trial_timeout_is_clamped_to_three_seconds() {
		add_filter(
			'perfbreaker_thresholds',
			function ( $t ) {
				$t['trial_timeout'] = 30;
				return $t;
			}
		);
		$this->assertSame( 3, ( new Recorder( $this->store, $this->clock ) )->thresholds()['trial_timeout'] );
	}

	public function test_last_error_is_scrubbed() {
		$this->fail_call( false, 'cURL error 28 for https://api.example.test/x?key=SECRET' );
		$error = $this->store->get( self::HOST )['last_error'];
		$this->assertStringNotContainsString( 'SECRET', $error );
		$this->assertStringNotContainsString( '/x', $error );
		$this->assertStringContainsString( 'api.example.test', $error );
	}
}
