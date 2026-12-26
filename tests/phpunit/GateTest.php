<?php
/**
 * Covers Request\Gate: pass or block.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_Error;

/**
 * Covers Gate.
 */
class GateTest extends GateTestCase {

	public function test_mode_all_blocks_the_sixth_call_without_a_network_call() {
		$this->set_mode( 'all' );
		$this->trip();
		$this->assertSame( 5, $this->lab->calls( self::HOST ) );

		$result = wp_remote_get( 'https://' . self::HOST . '/x' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfbreaker_open', $result->get_error_code() );
		$this->assertStringContainsString( self::HOST, $result->get_error_message() );
		$this->assertStringContainsString( '5 minutes', $result->get_error_message() );
		$this->assertSame( 5, $this->lab->calls( self::HOST ) );
	}

	public function test_mode_off_lets_the_sixth_call_through() {
		$this->set_mode( 'off' );
		$this->trip();
		wp_remote_get( 'https://' . self::HOST . '/x' );

		$this->assertSame( 6, $this->lab->calls( self::HOST ) );
	}

	public function test_mode_chosen_blocks_only_the_chosen_host() {
		$this->set_mode( 'chosen', array( 'a.example.test' ) );
		$this->trip( 'a.example.test' );
		$this->trip( 'b.example.test' );

		$a = wp_remote_get( 'https://a.example.test/x' );
		wp_remote_get( 'https://b.example.test/x' );

		$this->assertSame( 'perfbreaker_open', $a->get_error_code() );
		$this->assertSame( 6, $this->lab->calls( 'b.example.test' ) );
	}

	public function test_never_block_hosts_pass_in_mode_all() {
		update_option( 'perfbreaker_never_block', array( 'hosts' => array( 'owner.example.test' ) ) );
		add_filter(
			'perfbreaker_protected_hosts',
			static function ( $hosts ) {
				$hosts[] = 'filtered.example.test';
				return $hosts;
			}
		);
		$this->set_mode( 'all' );

		foreach ( array( 'api.wordpress.org', 'owner.example.test', 'filtered.example.test' ) as $host ) {
			$this->trip( $host );
			wp_remote_get( 'https://' . $host . '/x' );
			$this->assertSame( 6, $this->lab->calls( $host ), $host );
		}
	}

	/**
	 * A redirect is gated by the host of the URL the call was made to, the first host: a closed final host
	 * is not blocked because the first host is open.
	 */
	public function test_a_call_to_a_closed_host_passes_while_the_first_host_is_open() {
		$this->set_mode( 'all' );
		$this->trip( 'a.example.test' );

		$final = wp_remote_get( 'https://b.example.test/' );

		$this->assertFalse( is_wp_error( $final ) && 'perfbreaker_open' === $final->get_error_code() );
		$this->assertSame( 1, $this->lab->calls( 'b.example.test' ) );
	}

	public function test_a_call_to_the_open_first_host_is_blocked_in_mode_all() {
		$this->set_mode( 'all' );
		$this->trip( 'a.example.test' );

		$first = wp_remote_get( 'https://a.example.test/' );

		$this->assertSame( 'perfbreaker_open', $first->get_error_code() );
		$this->assertSame( 5, $this->lab->calls( 'a.example.test' ) );
	}

	public function test_a_closed_host_adds_no_queries() {
		$this->set_mode( 'all' );
		wp_remote_get( 'https://' . self::HOST . '/x' );
		// Warm the options this site reads anyway.
		get_option( 'perfbreaker_hosts' );

		$queries = QueryCounter::count(
			function () {
				$this->gate->gate( false, array(), 'https://' . self::HOST . '/x' );
				$this->gate->decide_trial( array( 'timeout' => 5 ), 'https://' . self::HOST . '/x' );
			}
		);

		$this->assertSame( 0, $queries );
		$this->assertFalse( get_option( 'perfbreaker_never_block' ) );
	}

	/**
	 * The site's own address is protected twice (Gate's early return and NeverBlock::reason()); this test fails only when both are removed.
	 */
	public function test_cron_spawn_and_rest_loopback_reach_the_lab_when_the_home_host_is_open() {
		$this->set_mode( 'all' );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		// Written directly: the Observer ignores the site's own host, so trip() would never open it.
		$this->store->put(
			$home,
			array_merge(
				Store::fresh_record(),
				array(
					'state'         => 'open',
					'next_trial_at' => ( $this->clock )() + HOUR_IN_SECONDS,
				)
			)
		);
		// Core's spawn returns early when the cron lock is held or no job is due, so clear the lock and add one due job.
		delete_transient( 'doing_cron' );
		wp_schedule_single_event( time() - MINUTE_IN_SECONDS, 'perfbreaker_test_due' );
		$before = $this->lab->calls( $home );

		spawn_cron( time() + 1000 );
		$after_spawn = $this->lab->calls( $home );
		$rest        = wp_remote_get( home_url( '/wp-json/' ) );

		$this->assertSame( $before + 1, $after_spawn, 'WP-Cron spawn should reach the lab' );
		$this->assertSame( $after_spawn + 1, $this->lab->calls( $home ), 'REST loopback should reach the lab' );
		$this->assertFalse( is_wp_error( $rest ) && 'perfbreaker_open' === $rest->get_error_code() );
	}

	public function test_an_earlier_answer_comes_back_unchanged() {
		$this->set_mode( 'all' );
		$this->trip();
		$answer = array( 'response' => array( 'code' => 418 ) );
		add_filter(
			'pre_http_request',
			static function () use ( $answer ) {
				return $answer;
			},
			0
		);

		$this->assertSame( $answer, wp_remote_get( 'https://' . self::HOST . '/x' ) );
	}
}
