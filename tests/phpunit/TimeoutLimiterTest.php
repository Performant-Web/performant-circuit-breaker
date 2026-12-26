<?php
/**
 * Covers the shortened-timeout setting (F13): stored, validated and saved through POST /settings.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global and hook.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Policy\Mode;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * The F13 setting. The limiter that applies it is a later issue.
 */
class TimeoutLimiterTest extends WP_UnitTestCase {

	const BASE = '/performant-circuit-breaker/v1';

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		delete_option( Mode::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		delete_option( Mode::OPTION );
		parent::tear_down();
	}

	private function post( array $body ) {
		$request = new WP_REST_Request( 'POST', self::BASE . '/settings' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_fresh_install_reads_off_and_two_seconds() {
		$mode = new Mode();
		$this->assertFalse( $mode->shorten_timeout() );
		$this->assertSame( 2, $mode->shortened_timeout() );
	}

	public function test_out_of_range_or_non_integer_values_are_refused_and_nothing_changes() {
		$before = get_option( Mode::OPTION, false );

		foreach ( array( 0, 11, '2.5' ) as $value ) {
			$response = $this->post(
				array(
					'shorten_timeout'   => true,
					'shortened_timeout' => $value,
				)
			);

			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'perfbreaker_invalid_timeout', $response->get_data()['code'] );
			$this->assertStringContainsString( 'between 1 and 10', $response->get_data()['message'] );
			$this->assertSame( $before, get_option( Mode::OPTION, false ) );
		}
	}

	public function test_a_bad_timeout_with_a_good_mode_saves_neither() {
		$response = $this->post(
			array(
				'mode'              => 'all',
				'shorten_timeout'   => true,
				'shortened_timeout' => 11,
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'off', ( new Mode() )->current() );
	}

	public function test_the_upper_limit_is_saved_with_the_switch() {
		$response = $this->post(
			array(
				'shorten_timeout'   => true,
				'shortened_timeout' => 10,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['shorten_timeout'] );
		$this->assertSame( 10, $response->get_data()['shortened_timeout'] );
		$this->assertTrue( ( new Mode() )->shorten_timeout() );
		$this->assertSame( 10, ( new Mode() )->shortened_timeout() );
	}

	public function test_an_editor_is_refused_and_nothing_changes() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->post(
			array(
				'shorten_timeout'   => true,
				'shortened_timeout' => 5,
			)
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( ( new Mode() )->shorten_timeout() );
	}
}
