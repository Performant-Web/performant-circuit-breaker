<?php
/**
 * Covers deactivation: every blocked host is released, data is kept (SPEC §14).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\State\Store;

/**
 * Covers Lifecycle::deactivate().
 */
class DeactivationTest extends LifecycleTestCase {

	public function test_deactivation_releases_open_hosts_once_and_keeps_the_table() {
		Lifecycle::activate( false );
		$open   = array_merge(
			Store::fresh_record(),
			array(
				'state'         => 'open',
				'failures'      => array( 1 ),
				'pause'         => 300,
				'opened_at'     => 100,
				'next_trial_at' => 400,
				'last_error'    => 'timed out',
			)
		);
		$closed = array_merge( Store::fresh_record(), array( 'failures' => array( 5 ) ) );
		update_option(
			Store::OPTION,
			array(
				'down.test' => $open,
				'fine.test' => $closed,
			),
			true
		);
		add_option( 'perfbreaker_lock_' . md5( 'down.test' ), time() + 30, '', false );

		$events = array();
		$listen = static function ( $host, $event ) use ( &$events ) {
			$events[] = array( $host, $event );
		};
		add_action( 'perfbreaker_transition', $listen, 10, 2 );
		$writes = 0;
		$count  = static function ( $query ) use ( &$writes ) {
			if ( false !== strpos( $query, Store::OPTION ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $query ) ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $count );
		Lifecycle::deactivate( false );
		remove_filter( 'query', $count );

		$this->assertSame( array( array( 'down.test', 'released' ) ), $events );
		$this->assertSame( 1, $writes );
		$hosts = get_option( Store::OPTION );
		$this->assertSame( 'closed', $hosts['down.test']['state'] );
		$this->assertSame( array(), $hosts['down.test']['failures'] );
		$this->assertSame( 0, $hosts['down.test']['pause'] );
		$this->assertSame( 'closed', $hosts['fine.test']['state'] );
		$this->assertSame( array( 5 ), $hosts['fine.test']['failures'] );
		$this->assertFalse( get_option( 'perfbreaker_lock_' . md5( 'down.test' ) ) );
		$this->assertTrue( $this->table_exists( Lifecycle::table() ) );
		$this->assertSame( 'off', get_option( 'perfbreaker_mode' )['mode'] );
	}

	public function test_deactivation_with_nothing_open_writes_nothing() {
		update_option( Store::OPTION, array( 'fine.test' => Store::fresh_record() ), true );
		$writes = 0;
		$count  = static function ( $query ) use ( &$writes ) {
			if ( false !== strpos( $query, Store::OPTION ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $query ) ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $count );
		Lifecycle::deactivate( false );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $writes );
	}

	public function test_network_deactivation_releases_hosts_on_each_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (the multisite PHPUnit run).' );
		}
		$site          = self::factory()->blog->create();
		$this->sites[] = $site;
		switch_to_blog( $site );
		update_option( Store::OPTION, array( 'down.test' => array_merge( Store::fresh_record(), array( 'state' => 'open' ) ) ), true );
		restore_current_blog();

		Lifecycle::deactivate( true );

		switch_to_blog( $site );
		$this->assertSame( 'closed', get_option( Store::OPTION )['down.test']['state'] );
		restore_current_blog();
	}
}
