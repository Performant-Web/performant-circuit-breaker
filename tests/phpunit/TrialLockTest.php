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

	/**
	 * Store A reads the expired lock; inside that read, store B tries the same
	 * expired lock. Only one of them may end up holding it.
	 */
	public function test_two_stores_cannot_both_take_over_one_expired_lock() {
		$name = 'perfbreaker_lock_' . md5( 'a.test' );
		add_option( $name, time() - 5, '', false );

		// add_option() reads the option once before store A reads the stale
		// value, so the second read is A's stale read: store B runs there.
		$reads  = 0;
		$second = null;
		$hook   = function ( $value ) use ( &$reads, &$second ) {
			if ( 2 === ++$reads ) {
				$second = ( new Store() )->acquire_lock( 'a.test' );
			}
			return $value;
		};
		add_filter( 'option_' . $name, $hook );

		$first = ( new Store() )->acquire_lock( 'a.test' );
		remove_filter( 'option_' . $name, $hook );

		$this->assertNotNull( $second, 'The interleaving point was reached.' );
		$this->assertSame( 1, (int) $first + (int) $second, 'Exactly one store holds the lock.' );
	}
}
