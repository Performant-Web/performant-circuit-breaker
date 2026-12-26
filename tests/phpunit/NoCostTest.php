<?php
/**
 * Covers F8 and SPEC §10: no cost without an outside call.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\PluginRules;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_UnitTestCase;

/**
 * Covers the query budget of the observer.
 */
class NoCostTest extends WP_UnitTestCase {

	public function test_booting_and_shutdown_without_a_call_add_no_queries() {
		// Warm the options cache, as on a real page by the time shutdown runs.
		wp_load_alloptions();
		// Flush what earlier tests left in the shared store: this test starts like a fresh request.
		Plugin::store()->persist();
		// Core's own shutdown callback would close PHPUnit's output buffers.
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		$queries = QueryCounter::count(
			static function () {
				Plugin::boot();
				do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
			}
		);
		add_action( 'shutdown', 'wp_ob_end_flush_all', 1 );

		$this->assertSame( 0, $queries );
	}

	public function test_a_page_with_no_outside_call_adds_no_queries_with_rules_stored() {
		( new PluginRules() )->save( array( 'bad' => 'pause' ) );
		wp_load_alloptions();
		Plugin::store()->persist();
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		$queries = QueryCounter::count(
			static function () {
				Plugin::boot();
				do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
			}
		);
		add_action( 'shutdown', 'wp_ob_end_flush_all', 1 );

		$this->assertSame( 0, $queries );
	}

	public function test_a_page_with_no_outside_call_adds_no_queries_with_shortening_on() {
		( new \Performant\CircuitBreaker\Policy\Mode() )->update_timeout( true, 2 );
		wp_load_alloptions();
		Plugin::store()->persist();
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		$queries = QueryCounter::count(
			static function () {
				Plugin::boot();
				do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
			}
		);
		add_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		delete_option( \Performant\CircuitBreaker\Policy\Mode::OPTION );

		$this->assertSame( 0, $queries );
	}

	public function test_a_200_from_a_known_closed_host_adds_no_queries() {
		update_option( Store::OPTION, array( 'api.example.test' => Store::fresh_record() ), true );
		wp_load_alloptions();
		Plugin::observer()->unregister();
		$store    = new Store();
		$observer = new Observer( $store );
		$observer->register();
		$lab = new HttpLab();
		$lab->install();

		$queries = QueryCounter::count(
			static function () use ( $store ) {
				wp_remote_get( 'https://api.example.test/x' );
				$store->persist();
			}
		);

		$observer->unregister();
		Plugin::observer()->register();
		$lab->reset();
		$this->assertSame( 0, $queries );
	}
}
