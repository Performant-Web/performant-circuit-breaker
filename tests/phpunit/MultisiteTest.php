<?php
/**
 * Covers per-site state on a network: hosts, settings, locks, the trip log and switch_to_blog (SPEC §11).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Log\Requests;
use Performant\CircuitBreaker\Log\Trips;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\Gate;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\State\Store;

/**
 * Two sites, one request at a time: nothing one site stores may show up on the other.
 */
class MultisiteTest extends GateTestCase {

	/**
	 * The subsite's id.
	 *
	 * @var int
	 */
	private int $sub = 0;

	public function set_up() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'multisite only' );
		}
		parent::set_up();
		// Real tables: the log table is created with DDL (see LifecycleTestCase).
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->sub = (int) self::factory()->blog->create();
		Lifecycle::install();
		switch_to_blog( $this->sub );
		Lifecycle::install();
		delete_option( Store::OPTION );
		delete_option( Mode::OPTION );
		restore_current_blog();
	}

	public function tear_down() {
		if ( $this->sub ) {
			switch_to_blog( $this->sub );
			delete_option( 'perfbreaker_never_block' );
			restore_current_blog();
			wp_delete_site( $this->sub );
		}
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test clean-up.
		parent::tear_down();
	}

	/**
	 * A fresh store, gate and observer, as a new request on the current site would have.
	 */
	private function new_request(): void {
		$this->observer->unregister();
		$this->gate->unregister();
		$this->store    = new Store( $this->clock );
		$this->gate     = new Gate( $this->store, $this->clock );
		$this->observer = new Observer( $this->store, $this->gate, $this->clock );
		$this->gate->register();
		$this->observer->register();
	}

	public function test_a_trip_on_the_subsite_leaves_the_same_host_closed_on_the_main_site() {
		$this->set_mode( 'all' );
		switch_to_blog( $this->sub );
		$this->set_mode( 'all' );
		$this->new_request();
		$this->trip();
		$this->assertSame( 'open', $this->store->get( self::HOST )['state'] );
		$this->store->persist();
		restore_current_blog();

		$this->new_request();
		$calls = $this->lab->calls( self::HOST );
		wp_remote_get( 'https://' . self::HOST . '/x' );
		$this->assertSame( 'closed', $this->store->get( self::HOST )['state'] );
		$this->assertSame( $calls + 1, $this->lab->calls( self::HOST ), 'The call reached the lab.' );
	}

	public function test_settings_saved_on_the_subsite_leave_the_main_site_unchanged() {
		$this->set_mode( 'chosen', array( 'main.example.test' ) );
		update_option( 'perfbreaker_never_block', array( 'main-keep.example.test' ) );
		$mode  = get_option( Mode::OPTION );
		$never = get_option( 'perfbreaker_never_block' );

		switch_to_blog( $this->sub );
		$this->set_mode( 'all', array( 'sub.example.test' ) );
		update_option( 'perfbreaker_never_block', array( 'sub-keep.example.test' ) );
		restore_current_blog();

		$this->assertSame( $mode, get_option( Mode::OPTION ) );
		$this->assertSame( $never, get_option( 'perfbreaker_never_block' ) );
		$this->assertSame( array( 'main.example.test' ), ( new Mode() )->chosen() );
	}

	public function test_the_subsite_trial_lock_does_not_block_the_main_site() {
		if ( wp_using_ext_object_cache() ) {
			$this->markTestSkipped( 'the lock lives in the object cache here' );
		}
		switch_to_blog( $this->sub );
		$this->assertTrue( $this->store->acquire_lock( self::HOST ) );
		restore_current_blog();

		$this->assertTrue( ( new Store( $this->clock ) )->acquire_lock( self::HOST ), 'The main site gets its own trial.' );
		switch_to_blog( $this->sub );
		$this->assertFalse( ( new Store( $this->clock ) )->acquire_lock( self::HOST ), 'The subsite is still locked.' );
		restore_current_blog();
	}

	public function test_a_trip_on_the_subsite_logs_to_the_subsite_table_only() {
		global $wpdb;
		$trips = new Trips( $this->clock );
		$trips->register();
		$this->set_mode( 'all' );
		switch_to_blog( $this->sub );
		$this->set_mode( 'all' );
		$this->new_request();
		$this->trip();
		$trips->flush();
		$sub_table = Lifecycle::table();
		$sub_rows  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$sub_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read.
		restore_current_blog();
		$main_rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test read.
		$trips->unregister();

		$this->assertNotSame( Lifecycle::table(), $sub_table );
		$this->assertGreaterThan( 0, $sub_rows );
		$this->assertSame( 0, $main_rows );
	}

	public function test_a_request_left_switched_at_shutdown_writes_to_its_own_site() {
		$this->set_mode( 'all' );
		switch_to_blog( $this->sub );
		$this->set_mode( 'all' );
		update_option( Store::OPTION, array() );
		restore_current_blog();
		$this->new_request();

		wp_remote_get( 'https://' . self::HOST . '/x' ); // The store loads on the main site.
		switch_to_blog( $this->sub );
		$this->trip();
		$this->store->persist(); // Shutdown, still switched.

		$this->assertSame( get_current_blog_id(), $this->sub, 'The request is still switched.' );
		$this->assertSame( array(), get_option( Store::OPTION ), 'The subsite option is unchanged.' );
		restore_current_blog();
		$this->assertSame( 'open', get_option( Store::OPTION )[ self::HOST ]['state'], 'The failures landed on the main site.' );
	}

	public function test_a_failed_insert_on_one_site_still_writes_the_other_sites_rows() {
		global $wpdb;
		$requests   = new Requests( $this->clock );
		$main_table = Lifecycle::requests_table();
		$requests->add( self::HOST, '', 5, '200' );
		switch_to_blog( $this->sub );
		$requests->add( self::HOST, '', 7, '200' );
		$sub_table = Lifecycle::requests_table();
		restore_current_blog();

		$wpdb->query( "DROP TABLE {$main_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Makes the first site's INSERT fail.
		$requests->flush();
		$sub_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$sub_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test read of our own table.
		$requests->reset();
		Lifecycle::install(); // Put the main site's table back for the next test.

		$this->assertSame( 1, $sub_rows, 'The second site still gets its row after the first site\'s INSERT fails.' );
	}
}
