<?php
/**
 * The F11 drill: five failures, the pause, the trial, and the log in order (SPEC §12).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Log\Trips;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\Gate;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use Performant\CircuitBreaker\Tests\Lab\TestClock;
use WP_Error;

/**
 * Covers the log through the real gate, observer and recorder.
 */
class DrillTest extends LifecycleTestCase {

	/**
	 * Parts under test.
	 *
	 * @var Gate
	 */
	private $gate;

	/**
	 * Observer.
	 *
	 * @var Observer
	 */
	private $observer;

	/**
	 * Log.
	 *
	 * @var Trips
	 */
	private $trips;

	/**
	 * Network.
	 *
	 * @var HttpLab
	 */
	private $lab;

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		delete_option( Store::OPTION );
		delete_option( 'perfbreaker_never_block' );
		Plugin::gate()->unregister();
		Plugin::observer()->unregister();
		Plugin::trips()->unregister();
		$clock          = new TestClock();
		$this->clock    = $clock;
		$store          = new Store( $clock );
		$this->gate     = new Gate( $store, $clock );
		$this->observer = new Observer( $store, $this->gate, $clock );
		$this->trips    = new Trips( $clock );
		$this->trips->register();
		$this->gate->register();
		$this->observer->register();
		$this->lab = new HttpLab();
		$this->lab->install();
		( new Mode() )->update( 'all', array() );
	}

	/**
	 * Clock.
	 *
	 * @var TestClock
	 */
	private $clock;

	public function tear_down() {
		$this->observer->unregister();
		$this->gate->unregister();
		$this->trips->unregister();
		Plugin::trips()->register();
		Plugin::gate()->register();
		Plugin::observer()->register();
		$this->lab->reset();
		parent::tear_down();
	}

	public function test_the_log_shows_tripped_trial_closed_in_order() {
		$host  = 'api.example.test';
		$error = 'cURL error 28: Operation timed out for https://' . $host . '/x?key=SECRET';
		$this->lab->script( $host, array( new WP_Error( 'http_request_failed', $error ), new WP_Error( 'http_request_failed', $error ), new WP_Error( 'http_request_failed', $error ), new WP_Error( 'http_request_failed', $error ), new WP_Error( 'http_request_failed', $error ), 200 ) );
		for ( $i = 0; $i < 5; $i++ ) {
			wp_remote_get( 'https://' . $host . '/x?key=SECRET' );
		}
		$this->clock->advance( 300 );
		wp_remote_get( 'https://' . $host . '/x?key=SECRET' );
		$this->trips->flush();

		$events = array_column( array_reverse( $this->trips->recent() ), 'event' );
		$this->assertSame( array( 'tripped', 'trial', 'closed' ), $events );
		$this->assertSame( array( $host ), array_unique( array_column( $this->trips->recent(), 'host' ) ) );
	}

	public function test_nothing_stored_holds_the_path_or_the_key() {
		$error = 'cURL error 28: Operation timed out for https://api.example.test/x?key=SECRET';
		$this->lab->script( 'api.example.test', array_fill( 0, 5, new WP_Error( 'http_request_failed', $error ) ) );
		for ( $i = 0; $i < 5; $i++ ) {
			wp_remote_get( 'https://api.example.test/x?key=SECRET' );
		}
		$this->trips->flush();

		$stored = wp_json_encode( $this->trips->recent( 1000 ) ) . wp_json_encode( get_option( Store::OPTION ) );
		$this->assertNotEmpty( $this->trips->recent( 1000 ) );
		$this->assertStringContainsString( 'api.example.test', $stored );
		$this->assertStringNotContainsString( 'SECRET', $stored );
		$this->assertStringNotContainsString( '/x', $stored );
	}
}
