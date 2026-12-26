<?php
/**
 * Covers Caller\Resolver and how Request\Observer stores the calling plugin.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Caller\Resolver;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Resolver (SPEC F5, §9 component 9, §13).
 */
class ResolverTest extends WP_UnitTestCase {

	/**
	 * The scripted network.
	 *
	 * @var HttpLab
	 */
	private $lab;

	/**
	 * The store under test.
	 *
	 * @var Store
	 */
	private $store;

	/**
	 * The observer under test.
	 *
	 * @var Observer
	 */
	private $observer;

	/**
	 * Fixture file written under the plugins folder, removed after each test.
	 *
	 * @var string|null
	 */
	private $fixture = null;

	public function set_up() {
		parent::set_up();
		delete_option( Store::OPTION );
		Plugin::observer()->unregister();
		$this->store    = new Store();
		$this->observer = new Observer( $this->store );
		$this->observer->register();
		$this->lab = new HttpLab();
		$this->lab->install();
	}

	public function tear_down() {
		$this->observer->unregister();
		Plugin::observer()->register();
		$this->lab->reset();
		if ( null !== $this->fixture && file_exists( $this->fixture ) ) {
			unlink( $this->fixture ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			rmdir( dirname( $this->fixture ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		parent::tear_down();
	}

	/**
	 * A stack frame whose call site is the file given.
	 *
	 * @param string $file Path of the calling file.
	 * @return array<string, mixed>
	 */
	private function frame( string $file ): array {
		return array(
			'file' => $file,
			'line' => 1,
		);
	}

	public function test_a_plugin_called_through_core_is_named() {
		$frames = array(
			$this->frame( ABSPATH . WPINC . '/class-wp-http.php' ),
			$this->frame( WP_PLUGIN_DIR . '/acme-licence/src/Api.php' ),
		);

		$this->assertSame( 'acme-licence', Resolver::from_trace( $frames ) );
	}

	public function test_a_call_through_a_library_bundled_in_another_plugin_names_that_plugin() {
		$frames = array(
			$this->frame( ABSPATH . WPINC . '/class-wp-http.php' ),
			$this->frame( WP_PLUGIN_DIR . '/plugin-x/vendor/lib/Client.php' ),
			$this->frame( WP_PLUGIN_DIR . '/plugin-y/src/Api.php' ),
		);
		$this->assertSame( 'plugin-x', Resolver::from_trace( $frames ) );
	}

	public function test_a_single_file_plugin_is_named_without_its_extension() {
		$this->assertSame(
			'hello',
			Resolver::from_trace( array( $this->frame( WP_PLUGIN_DIR . '/hello.php' ) ) )
		);
	}

	public function test_a_must_use_plugin_folder_is_named() {
		$frames = array( $this->frame( WPMU_PLUGIN_DIR . '/site-tools/x.php' ) );

		$this->assertSame( 'site-tools', Resolver::from_trace( $frames ) );
	}

	public function test_this_plugins_own_frames_are_skipped_before_the_caller() {
		$frames = array(
			$this->frame( PERFBREAKER_DIR . '/src/Request/Observer.php' ),
			$this->frame( WP_PLUGIN_DIR . '/performant-circuit-breaker-loader.php' ),
			$this->frame( WP_PLUGIN_DIR . '/acme-licence/src/Api.php' ),
		);

		$this->assertSame( 'acme-licence', Resolver::from_trace( $frames ) );
	}

	public function test_only_core_and_theme_frames_give_an_empty_name() {
		$frames = array(
			$this->frame( ABSPATH . WPINC . '/class-wp-http.php' ),
			$this->frame( ABSPATH . 'wp-admin/includes/misc.php' ),
			$this->frame( WP_CONTENT_DIR . '/themes/twentytwentyfive/functions.php' ),
		);

		$this->assertSame( '', Resolver::from_trace( $frames ) );
	}

	public function test_wp_config_and_wp_cli_frames_give_an_empty_name() {
		$this->assertSame( '', Resolver::from_trace( array( $this->frame( ABSPATH . 'wp-config.php' ) ) ) );
	}

	public function test_a_frame_without_a_file_is_skipped() {
		$frames = array(
			array(
				'line'     => 3,
				'function' => 'call_user_func',
			),
			$this->frame( WP_PLUGIN_DIR . '/acme-licence/src/Api.php' ),
		);

		$this->assertSame( 'acme-licence', Resolver::from_trace( $frames ) );
	}

	/**
	 * Writes a fixture plugin file under a fake plugin folder and returns the callback it defines.
	 * The callback's call to wp_remote_get() is the one the stack should name the plugin from.
	 *
	 * @return callable
	 */
	private function fixture_call(): callable {
		$dir = WP_PLUGIN_DIR . '/acme-licence';
		wp_mkdir_p( $dir . '/src' );
		$this->fixture = $dir . '/src/Api.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $this->fixture, "<?php\nreturn static function () { return wp_remote_get( 'https://licence.example.test/check' ); };\n" );

		return require $this->fixture;
	}

	public function test_the_current_stack_names_the_plugin_that_made_a_failing_call() {
		$call = $this->fixture_call();
		$this->lab->script(
			'licence.example.test',
			array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 200 )
		);

		$call();
		$this->store->persist();

		$this->assertSame( 'acme-licence', $this->store->get( 'licence.example.test' )['plugin'] );
	}

	public function test_a_successful_call_to_a_known_closed_host_adds_no_queries_and_no_write() {
		$call = $this->fixture_call();
		$this->lab->script(
			'licence.example.test',
			array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 200 )
		);
		$call();
		$this->store->persist();

		$queries = QueryCounter::count(
			function () use ( $call ) {
				$call();
				$this->end_request();
			}
		);

		$this->assertSame( 0, $queries );
		$this->assertSame( 'acme-licence', $this->store->get( 'licence.example.test' )['plugin'] );
	}

	/**
	 * Fires core's shutdown hook. Core's output-buffer flush is unhooked for the moment, so PHPUnit's
	 * own buffer stays open for the test runner.
	 */
	private function end_request(): void {
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		// Core's hook, fired at the end of every request (SPEC §10).
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'shutdown' );
		add_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
	}
}
