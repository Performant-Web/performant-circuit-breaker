<?php
/**
 * Covers Request\Observer.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Observer.
 */
class ObserverTest extends WP_UnitTestCase {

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
		parent::tear_down();
	}

	public function test_a_200_lists_the_host_closed_and_is_returned() {
		$response = wp_remote_get( 'https://api.example.test/x' );

		$this->assertSame( 200, wp_remote_retrieve_response_code( $response ) );
		$record = $this->store->get( 'api.example.test' );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertArrayHasKey( 'api.example.test', $this->store->all() );
	}

	public function test_failures_open_the_host_and_the_store_holds_no_url_parts() {
		$this->lab->script( 'api.example.test', array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );
		for ( $i = 0; $i < 5; $i++ ) {
			wp_remote_get( 'https://API.example.test:8443/x?key=SECRET' );
		}
		$this->store->persist();

		$this->assertSame( 'open', $this->store->get( 'api.example.test' )['state'] );
		$dump = maybe_serialize( get_option( Store::OPTION ) );
		$this->assertStringNotContainsString( 'SECRET', $dump );
		$this->assertStringNotContainsString( '/x', $dump );
		$this->assertStringNotContainsString( '8443', $dump );
	}

	public function test_own_site_and_loopback_calls_record_nothing() {
		$error = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$this->lab->script( (string) wp_parse_url( home_url(), PHP_URL_HOST ), array( $error ) );
		$this->lab->script( '127.0.0.1', array( $error ) );

		wp_remote_get( home_url( '/wp-cron.php' ) );
		wp_remote_get( 'http://127.0.0.1/' );

		$this->assertSame( array(), $this->store->all() );
	}

	/**
	 * Core fires http_api_debug once per call, with the first URL, even when the call was redirected to
	 * another host. So a redirect is the first host's call: only that host is recorded.
	 */
	public function test_five_timeouts_on_a_redirect_open_the_first_host_and_record_nothing_for_the_final_one() {
		$error = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->observe_redirect( $error );
		}

		$this->assertSame( 'open', $this->store->get( 'a.example.test' )['state'] );
		$this->assertArrayNotHasKey( 'b.example.test', $this->store->all() );
	}

	public function test_a_200_on_a_redirect_resets_the_first_hosts_failure_count() {
		$error = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->observe_redirect( $error );
		}
		$this->assertCount( 4, $this->store->get( 'a.example.test' )['failures'] );

		$this->observe_redirect( array( 'response' => array( 'code' => 200 ) ) );

		$this->assertSame( array(), $this->store->get( 'a.example.test' )['failures'] );
		$this->assertSame( 'closed', $this->store->get( 'a.example.test' )['state'] );
		$this->assertArrayNotHasKey( 'b.example.test', $this->store->all() );
	}

	/**
	 * Reports one finished call as core does after a call that was redirected from a.example.test to
	 * b.example.test. Core does not follow redirects under the lab, so the response is passed in directly.
	 *
	 * @param mixed $response WP_Error or response array: the final host's answer.
	 */
	private function observe_redirect( $response ): void {
		$this->observer->observe(
			$response,
			'response',
			'WpOrg\\Requests\\Requests',
			array(
				'timeout'     => 5,
				'redirection' => 5,
			),
			'https://a.example.test/x'
		);
	}

	public function test_404s_leave_the_host_closed_with_no_failures() {
		$this->lab->script( 'api.example.test', array( 404 ) );
		for ( $i = 0; $i < 5; $i++ ) {
			wp_remote_get( 'https://api.example.test/x' );
		}

		$record = $this->store->get( 'api.example.test' );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertSame( array(), $record['failures'] );
		$this->assertArrayHasKey( 'api.example.test', $this->store->all() );
	}
}
