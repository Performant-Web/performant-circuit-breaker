<?php
/**
 * Covers the Store trial lock without an object cache.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\State\Store;
use WP_UnitTestCase;

/**
 * Covers acquire_lock() and release_lock().
 */
class TrialLockTest extends WP_UnitTestCase {

	public function test_second_acquire_fails_until_released() {
		$store = new Store();
		$this->assertTrue( $store->acquire_lock( 'a.test' ) );
		$this->assertFalse( $store->acquire_lock( 'a.test' ) );
		$store->release_lock( 'a.test' );
		$this->assertTrue( $store->acquire_lock( 'a.test' ) );
	}

	public function test_an_expired_lock_can_be_taken() {
		add_option( 'perfbreaker_lock_' . md5( 'a.test' ), time() - 5, '', false );
		$this->assertTrue( ( new Store() )->acquire_lock( 'a.test' ) );
	}
}
