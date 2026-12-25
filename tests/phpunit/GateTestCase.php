<?php
/**
 * Shared set-up for the Gate tests: a store, gate and observer on one clock, and the scripted network.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\Gate;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\HttpLab;
use Performant\CircuitBreaker\Tests\Lab\TestClock;
use WP_Error;
use WP_UnitTestCase;

/**
 * Base class for GateTest and RecoveryTest.
 */
abstract class GateTestCase extends WP_UnitTestCase {

	const HOST = 'api.example.test';

	/**
	 * The scripted network.
	 *
	 * @var HttpLab
	 */
	protected $lab;

	/**
	 * The test clock.
	 *
	 * @var TestClock
	 */
	protected $clock;

	/**
	 * The store.
	 *
	 * @var Store
	 */
	protected $store;

	/**
	 * The gate under test.
	 *
	 * @var Gate
	 */
	protected $gate;

	/**
	 * The observer.
	 *
	 * @var Observer
	 */
	protected $observer;

	public function set_up() {
		parent::set_up();
		delete_option( Store::OPTION );
		delete_option( Mode::OPTION );
		delete_option( 'perfbreaker_never_block' );
		Plugin::gate()->unregister();
		Plugin::observer()->unregister();
		$this->clock    = new TestClock();
		$this->store    = new Store( $this->clock );
		$this->gate     = new Gate( $this->store, $this->clock );
		$this->observer = new Observer( $this->store, $this->gate, $this->clock );
		$this->gate->register();
		$this->observer->register();
		$this->lab = new HttpLab();
		$this->lab->install();
	}

	public function tear_down() {
		$this->observer->unregister();
		$this->gate->unregister();
		Plugin::gate()->register();
		Plugin::observer()->register();
		$this->lab->reset();
		parent::tear_down();
	}

	/**
	 * Saves the mode.
	 *
	 * @param string $mode   off, all or chosen.
	 * @param array  $chosen Chosen hosts.
	 */
	protected function set_mode( string $mode, array $chosen = array() ): void {
		( new Mode() )->update( $mode, $chosen );
	}

	/**
	 * Makes five timeouts happen for a host, which opens it.
	 *
	 * @param string $host Host name.
	 */
	protected function trip( string $host = self::HOST ): void {
		$this->lab->script( $host, array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) );
		for ( $i = 0; $i < 5; $i++ ) {
			wp_remote_get( 'https://' . $host . '/x' );
		}
	}
}
