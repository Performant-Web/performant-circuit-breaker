<?php
/**
 * Covers the REST routes.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global and hook.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Try now, Reset and settings.
 */
class RestRoutesTest extends WP_UnitTestCase {

	const HOST = 'api.example.test';
	const BASE = '/performant-circuit-breaker/v1';

	/**
	 * The scripted network.
	 *
	 * @var HttpLab
	 */
	private $lab;

	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		delete_option( Mode::OPTION );
		delete_option( 'perfbreaker_never_block' );
		delete_option( 'perfbreaker_keep_data' );
		$this->lab = new HttpLab();
		$this->lab->install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		Plugin::store()->forget( self::HOST );
		Plugin::store()->release_lock( self::HOST );
		$this->lab->reset();
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	private function open_host(): void {
		Plugin::store()->put(
			self::HOST,
			array_merge(
				Store::fresh_record(),
				array(
					'state'         => 'open',
					'pause'         => 300,
					'next_trial_at' => time() + 300,
				)
			)
		);
	}

	private function post( string $route, array $body = array() ) {
		$request = new WP_REST_Request( 'POST', self::BASE . $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_without_manage_options_every_route_is_refused() {
		$this->open_host();
		$routes = array( '/hosts/' . self::HOST . '/try', '/hosts/' . self::HOST . '/reset', '/settings' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( $routes as $route ) {
			$this->assertSame( 403, $this->post( $route )->get_status(), $route );
		}
		wp_set_current_user( 0 );
		foreach ( $routes as $route ) {
			$this->assertSame( 401, $this->post( $route )->get_status(), $route );
		}
		$this->assertSame( 0, $this->lab->calls( self::HOST ) );
	}

	public function test_try_now_makes_one_head_call_and_updates_the_row() {
		( new Mode() )->update( 'all' );
		$this->open_host();

		$response = $this->post( '/hosts/' . self::HOST . '/try' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->lab->calls( self::HOST ) );
		$args = $this->lab->last_args( self::HOST );
		$this->assertSame( 'HEAD', $args['method'] );
		$this->assertLessThanOrEqual( 3, $args['timeout'] );
		$this->assertSame( 'watching', $data['row']['status'] );
		$this->assertSame( 'success', $data['result']['outcome'] );
	}

	public function test_try_now_while_the_lock_is_held_is_409() {
		$this->open_host();
		Plugin::store()->acquire_lock( self::HOST );

		$response = $this->post( '/hosts/' . self::HOST . '/try' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfbreaker_trial_running', $response->get_data()['code'] );
		$this->assertSame( 0, $this->lab->calls( self::HOST ) );
	}

	public function test_try_now_rejects_a_bad_host_and_an_unknown_host() {
		$bad = $this->post( '/hosts/' . rawurlencode( 'bad host' ) . '/try' );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'perfbreaker_invalid_host', $bad->get_data()['code'] );

		$unknown = $this->post( '/hosts/other.example.test/try' );
		$this->assertSame( 404, $unknown->get_status() );
		$this->assertSame( 'perfbreaker_unknown_host', $unknown->get_data()['code'] );
	}

	public function test_reset_closes_an_open_host_and_fires_reset_once() {
		$this->open_host();
		$fired = 0;
		$count = function ( $host, $event ) use ( &$fired ) {
			if ( 'reset' === $event ) {
				++$fired;
			}
		};
		add_action( 'perfbreaker_transition', $count, 10, 2 );

		$response = $this->post( '/hosts/' . self::HOST . '/reset' );
		remove_action( 'perfbreaker_transition', $count, 10 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'watching', $response->get_data()['row']['status'] );
		$this->assertSame( 'closed', Plugin::store()->get( self::HOST )['state'] );
		$this->assertSame( 1, $fired );
	}

	public function test_settings_saves_mode_and_chosen() {
		$response = $this->post(
			'/settings',
			array(
				'mode'   => 'chosen',
				'chosen' => array( 'a.example.test' ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$mode = new Mode();
		$this->assertSame( 'chosen', $mode->current() );
		$this->assertSame( array( 'a.example.test' ), $mode->chosen() );
	}

	public function test_settings_with_one_bad_host_saves_nothing() {
		$response = $this->post(
			'/settings',
			array(
				'mode'        => 'all',
				'never_block' => array( 'ok.example.test', 'bad host' ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'bad host', $response->get_data()['data']['host'] );
		$this->assertSame( 'off', ( new Mode() )->current() );
		$this->assertFalse( get_option( 'perfbreaker_never_block' ) );
	}

	public function test_settings_keep_data_true_saves_1_and_false_deletes_it() {
		$response = $this->post( '/settings', array( 'keep_data' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['keep_data'] );
		$this->assertSame( '1', get_option( 'perfbreaker_keep_data' ) );

		$response = $this->post( '/settings', array( 'keep_data' => false ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['keep_data'] );
		$this->assertFalse( get_option( 'perfbreaker_keep_data' ) );
	}

	public function test_settings_with_a_non_boolean_keep_data_saves_nothing() {
		$response = $this->post(
			'/settings',
			array(
				'mode'      => 'all',
				'keep_data' => 'yes',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 'off', ( new Mode() )->current() );
		$this->assertFalse( get_option( 'perfbreaker_keep_data' ) );
	}

	public function test_without_manage_options_keep_data_is_not_saved() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( '/settings', array( 'keep_data' => true ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( '/settings', array( 'keep_data' => true ) )->get_status() );
		$this->assertFalse( get_option( 'perfbreaker_keep_data' ) );
	}
}
