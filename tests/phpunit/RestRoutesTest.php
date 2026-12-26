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
use Performant\CircuitBreaker\Policy\PluginRules;
use Performant\CircuitBreaker\Rest\Routes;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Try now, Reset and settings.
 */
class RestRoutesTest extends LifecycleTestCase {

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

	private function get_requests( array $params = array() ) {
		$request = new WP_REST_Request( 'GET', self::BASE . '/requests' );
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	private function seed_requests( int $count ): void {
		global $wpdb;
		$table = \Performant\CircuitBreaker\Lifecycle::requests_table();
		$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test setup.
		for ( $i = 0; $i < $count; $i++ ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup.
				$table,
				array(
					'recorded_at' => gmdate( 'Y-m-d H:i:s' ),
					'host'        => 'seed.test',
					'result'      => '200',
				)
			);
		}
	}

	public function test_requests_answers_a_page_for_an_administrator_and_refuses_others() {
		\Performant\CircuitBreaker\Lifecycle::install();
		$this->seed_requests( 60 );

		$response = $this->get_requests();
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 60, $data['total'] );
		$this->assertSame( 2, $data['pages'] );
		$this->assertCount( 50, $data['rows'] );

		$past = $this->get_requests( array( 'page' => 99 ) );
		$this->assertSame( 200, $past->get_status() );
		$this->assertSame( array(), $past->get_data()['rows'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get_requests()->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get_requests()->get_status() );
	}

	public function test_requests_is_500_when_the_table_cannot_be_read() {
		update_option( \Performant\CircuitBreaker\Lifecycle::VERSION_OPTION, 1 );
		$response = $this->get_requests();
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfbreaker_requests_unreadable', $response->get_data()['code'] );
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

	public function test_reset_while_a_trial_runs_is_409_and_changes_nothing() {
		$this->open_host();
		Plugin::store()->acquire_lock( self::HOST );
		$before = Plugin::store()->get( self::HOST );
		$fired  = 0;
		$count  = function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'perfbreaker_transition', $count, 10, 2 );

		$response = $this->post( '/hosts/' . self::HOST . '/reset' );
		remove_action( 'perfbreaker_transition', $count, 10 );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfbreaker_trial_running', $response->get_data()['code'] );
		$this->assertSame( $before, Plugin::store()->get( self::HOST ) );
		$this->assertSame( 0, $fired );
	}

	public function test_try_now_on_an_open_host_fires_trial_then_closed() {
		( new Mode() )->update( 'all' );
		$this->open_host();
		$events = array();
		$log    = function ( $host, $event ) use ( &$events ) {
			$events[] = $event;
		};
		add_action( 'perfbreaker_transition', $log, 10, 2 );

		$response = $this->post( '/hosts/' . self::HOST . '/try' );
		remove_action( 'perfbreaker_transition', $log, 10 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'trial', 'closed' ), $events );
	}

	public function test_try_now_on_a_closed_host_fires_no_trial() {
		( new Mode() )->update( 'all' );
		Plugin::store()->put( self::HOST, array_merge( Store::fresh_record(), array( 'state' => 'closed' ) ) );
		$events = array();
		$log    = function ( $host, $event ) use ( &$events ) {
			$events[] = $event;
		};
		add_action( 'perfbreaker_transition', $log, 10, 2 );

		$response = $this->post( '/hosts/' . self::HOST . '/try' );
		remove_action( 'perfbreaker_transition', $log, 10 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotContains( 'trial', $events );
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

	public function test_settings_saves_plugin_rules_and_answers_them() {
		$response = $this->post(
			'/settings',
			array(
				'plugin_rules' => array(
					'a' => 'never',
					'b' => 'none',
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertEquals( (object) array( 'a' => 'never' ), $response->get_data()['plugin_rules'] );
		$this->assertSame( array( 'a' => 'never' ), ( new PluginRules() )->stored() );
	}

	public function test_a_bad_rule_list_with_a_valid_mode_saves_neither() {
		$response = $this->post(
			'/settings',
			array(
				'mode'         => 'all',
				'plugin_rules' => array( 'a/b' => 'never' ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfbreaker_invalid_plugin_rules', $response->get_data()['code'] );
		$this->assertStringContainsString( 'a/b', $response->get_data()['message'] );
		$this->assertSame( 'off', ( new Mode() )->current() );
		$this->assertSame( array(), ( new PluginRules() )->stored() );
	}

	public function test_an_editor_cannot_save_plugin_rules() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( '/settings', array( 'plugin_rules' => array( 'a' => 'never' ) ) )->get_status() );
		$this->assertSame( array(), ( new PluginRules() )->stored() );
	}

	public function test_settings_keep_data_true_saves_1_and_false_deletes_it() {
		$on = $this->post( '/settings', array( 'keep_data' => true ) );

		$this->assertSame( 200, $on->get_status() );
		$this->assertSame( '1', get_option( 'perfbreaker_keep_data' ) );
		$this->assertTrue( $on->get_data()['keep_data'] );

		$off = $this->post( '/settings', array( 'keep_data' => false ) );

		$this->assertSame( 200, $off->get_status() );
		$this->assertFalse( get_option( 'perfbreaker_keep_data' ) );
		$this->assertFalse( $off->get_data()['keep_data'] );
	}

	public function test_settings_with_a_non_boolean_keep_data_saves_nothing() {
		update_option( 'perfbreaker_keep_data', '1' );

		$response = $this->post(
			'/settings',
			array(
				'mode'      => 'all',
				'keep_data' => 'maybe',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( '1', get_option( 'perfbreaker_keep_data' ) );
		$this->assertSame( 'off', ( new Mode() )->current() );
	}

	public function test_without_manage_options_keep_data_is_not_saved() {
		update_option( 'perfbreaker_keep_data', '1' );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( '/settings', array( 'keep_data' => false ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( '/settings', array( 'keep_data' => false ) )->get_status() );

		$this->assertSame( '1', get_option( 'perfbreaker_keep_data' ) );
	}

	public function test_reset_releases_the_lock_when_a_transition_hook_throws() {
		$this->open_host();
		$boom = static function () {
			throw new \RuntimeException( 'hook failed' );
		};
		add_action( 'perfbreaker_transition', $boom, 10, 2 );

		try {
			Routes::reset_host( self::HOST );
			$this->fail( 'The hook exception should reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'hook failed', $e->getMessage() );
		} finally {
			remove_action( 'perfbreaker_transition', $boom, 10 );
		}

		$this->assertTrue( Plugin::store()->acquire_lock( self::HOST ), 'The trial lock must be released after a throw.' );
	}

	public function test_saving_the_mode_alone_keeps_both_timeout_keys_and_plugin_rules() {
		$this->post(
			'/settings',
			array(
				'shorten_timeout'   => true,
				'shortened_timeout' => 7,
				'plugin_rules'      => array( 'akismet' => 'never' ),
			)
		);

		$this->post( '/settings', array( 'mode' => 'all' ) );

		$mode = new Mode();
		$this->assertSame( 'all', $mode->current() );
		$this->assertTrue( $mode->shorten_timeout() );
		$this->assertSame( 7, $mode->shortened_timeout() );
		$this->assertSame( array( 'akismet' => 'never' ), ( new PluginRules() )->stored() );
	}
}
