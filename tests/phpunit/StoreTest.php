<?php
/**
 * Covers State\Store: one autoloaded option, one write at shutdown, cap 200.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_UnitTestCase;

/**
 * Covers Store reads, writes and the cap.
 */
class StoreTest extends WP_UnitTestCase {

	public function test_persist_writes_nothing_when_nothing_was_called() {
		$store = new Store();
		$this->assertSame( 0, QueryCounter::count( array( $store, 'persist' ) ) );
	}

	public function test_get_on_an_unknown_host_is_closed_with_no_failures() {
		$record = ( new Store() )->get( 'nope.test' );
		$this->assertSame( 'closed', $record['state'] );
		$this->assertSame( array(), $record['failures'] );
	}

	public function test_put_then_persist_writes_once_with_autoload() {
		global $wpdb;
		delete_option( Store::OPTION );
		$store = new Store();
		$store->put( 'a.test', array( 'state' => 'open' ) );
		$store->put( 'b.test', array( 'state' => 'closed' ) );
		$writes = array();
		$count  = function ( $query ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE)/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$store->persist();
		$store->persist();
		remove_filter( 'query', $count );
		$this->assertCount( 1, $writes );
		$this->assertMatchesRegularExpression( "/(VALUES \(|option_name`?\s*=\s*)'perfbreaker_hosts'/", $writes[0] );
		$sql      = $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Store::OPTION );
		$autoload = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Test reads the autoload flag.
		$this->assertContains( $autoload, array( 'on', 'yes', 'auto' ) );
	}

	public function test_loading_without_a_change_makes_no_write() {
		update_option( Store::OPTION, array( 'a.test' => Store::fresh_record() ), true );
		$store = new Store();
		$store->get( 'a.test' );
		$this->assertSame( 0, QueryCounter::count( array( $store, 'persist' ) ) );
	}

	public function test_get_adds_no_queries_when_the_option_is_cached() {
		update_option( Store::OPTION, array( 'a.test' => Store::fresh_record() ), true );
		get_option( Store::OPTION );
		$store = new Store();
		$this->assertSame(
			0,
			QueryCounter::count(
				function () use ( $store ) {
					$store->get( 'a.test' );
				}
			)
		);
	}

	public function test_over_200_hosts_drops_the_oldest_closed_host() {
		$store = new Store();
		for ( $i = 1; $i <= 201; $i++ ) {
			$state                = ( 1 === $i ) ? 'open' : 'closed';
			$record               = Store::fresh_record();
			$record['state']      = $state;
			$record['changed_at'] = 1000 + $i;
			$store->put( "h$i.test", $record );
		}
		$store->persist();
		$all = $store->all();
		$this->assertCount( 200, $all );
		$this->assertArrayHasKey( 'h1.test', $all, 'An open host is kept.' );
		$this->assertArrayNotHasKey( 'h2.test', $all );
	}

	public function test_a_non_array_option_reads_as_no_hosts() {
		update_option( Store::OPTION, 'garbage', true );
		$this->assertSame( array(), ( new Store() )->all() );
	}

	public function test_persist_makes_exactly_one_write_when_changed_and_none_otherwise() {
		update_option( Store::OPTION, array(), true );
		$writes = 0;
		$count  = function ( $query ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE)/i', $query ) ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$store = new Store();
		$store->get( 'a.test' );
		$store->persist();
		$this->assertSame( 0, $writes, 'No write when nothing changed.' );
		$store->put( 'a.test', Store::fresh_record() );
		$store->persist();
		$store->persist();
		remove_filter( 'query', $count );
		$this->assertSame( 1, $writes, 'One write for a change.' );
	}
}
