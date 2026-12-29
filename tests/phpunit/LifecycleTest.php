<?php
/**
 * Covers Lifecycle activation, migrations and multisite tables (SPEC §14, §11).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Lifecycle;

/**
 * Covers activation and the schema version.
 */
class LifecycleTest extends LifecycleTestCase {

	public function test_activation_creates_the_table_with_both_keys() {
		global $wpdb;
		Lifecycle::activate( false );

		$this->assertTrue( $this->table_exists( Lifecycle::table() ) );
		$rows = $wpdb->get_results( 'SHOW INDEX FROM ' . Lifecycle::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test check.
		$keys = array();
		foreach ( $rows as $row ) {
			$keys[ $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		$this->assertSame( array( 1 => 'id' ), $keys['PRIMARY'] );
		$this->assertSame( array( 1 => 'recorded_at' ), $keys['recorded_at'] );
		$this->assertSame(
			array(
				1 => 'host',
				2 => 'recorded_at',
			),
			$keys['host_time']
		);
		$this->assertSame( (string) Lifecycle::DB_VERSION, (string) get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_admin_init_migrates_version_1_by_creating_the_requests_table() {
		Lifecycle::install();
		global $wpdb;
		$wpdb->query( 'DROP TABLE ' . Lifecycle::requests_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test setup.
		update_option( Lifecycle::VERSION_OPTION, 1 );
		Lifecycle::register();

		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'maybe_upgrade' ) ) );
		// Core's own admin_init callbacks call WordPress.org, so run ours alone.
		Lifecycle::maybe_upgrade();

		$this->assertTrue( $this->table_exists( Lifecycle::requests_table() ) );
		$this->assertSame( (string) Lifecycle::DB_VERSION, (string) get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_the_upgrade_switches_an_existing_mode_option_to_autoload() {
		Lifecycle::install();
		update_option( Lifecycle::MODE_OPTION, array( 'mode' => 'all' ), false );
		update_option( Lifecycle::VERSION_OPTION, 2 );

		Lifecycle::maybe_upgrade();

		$this->assertArrayHasKey( Lifecycle::MODE_OPTION, wp_load_alloptions( true ) );
		$this->assertSame( 'all', get_option( Lifecycle::MODE_OPTION )['mode'] );
	}

	public function test_running_activation_twice_changes_nothing() {
		global $wpdb;
		Lifecycle::activate( false );
		$schema  = $wpdb->get_row( 'SHOW CREATE TABLE ' . Lifecycle::table(), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test check.
		$options = $this->option_values();

		Lifecycle::activate( false );

		$this->assertSame( $schema, $wpdb->get_row( 'SHOW CREATE TABLE ' . Lifecycle::table(), ARRAY_N ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test check.
		$this->assertSame( $options, $this->option_values() );
	}

	public function test_activation_keeps_existing_state_and_mode() {
		update_option( 'perfbreaker_hosts', array( 'a.test' => array( 'state' => 'open' ) ), true );
		update_option( 'perfbreaker_mode', array( 'mode' => 'all' ), false );
		Lifecycle::activate( false );
		$this->assertSame( array( 'a.test' => array( 'state' => 'open' ) ), get_option( 'perfbreaker_hosts' ) );
		$this->assertSame( array( 'mode' => 'all' ), get_option( 'perfbreaker_mode' ) );
	}

	public function test_activation_stores_hosts_and_mode_autoloaded() {
		Lifecycle::activate( false );

		$this->assertSame( array(), get_option( 'perfbreaker_hosts' ) );
		$this->assertContains( $this->autoload_of( 'perfbreaker_hosts' ), array( 'on', 'yes' ) );
		$this->assertSame(
			array(
				'mode'   => 'off',
				'chosen' => array(),
			),
			get_option( 'perfbreaker_mode' )
		);
		$this->assertContains( $this->autoload_of( 'perfbreaker_mode' ), array( 'on', 'yes' ) );
	}

	public function test_activation_schedules_no_cron_event() {
		$before = _get_cron_array();
		Lifecycle::activate( false );
		$this->assertSame( $before, _get_cron_array() );
	}

	public function test_admin_init_installs_when_the_version_is_missing_or_older() {
		Lifecycle::maybe_upgrade();
		$this->assertTrue( $this->table_exists( Lifecycle::table() ) );

		update_option( Lifecycle::VERSION_OPTION, 0, true );
		Lifecycle::maybe_upgrade();
		$this->assertSame( (string) Lifecycle::DB_VERSION, (string) get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_maybe_upgrade_is_hooked_to_admin_init() {
		$this->assertNotFalse( has_action( 'admin_init', array( Lifecycle::class, 'maybe_upgrade' ) ) );
	}

	public function test_a_table_that_fails_verification_leaves_the_version_unchanged() {
		$fail = static function ( $query ) {
			return 0 === stripos( ltrim( $query ), 'CREATE TABLE' ) ? 'SELECT 1' : $query;
		};
		add_filter( 'query', $fail );
		$ok = Lifecycle::install();
		remove_filter( 'query', $fail );

		$this->assertFalse( $ok );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_network_activation_creates_the_table_for_each_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (the multisite PHPUnit run).' );
		}
		$this->sites[] = self::factory()->blog->create();
		$this->sites[] = self::factory()->blog->create();

		Lifecycle::activate( true );

		$this->assertTrue( $this->table_exists( Lifecycle::table() ) );
		foreach ( $this->sites as $site ) {
			switch_to_blog( $site );
			$this->assertTrue( $this->table_exists( Lifecycle::table() ), "site {$site}" );
			$this->assertSame( 'off', get_option( 'perfbreaker_mode' )['mode'] );
			restore_current_blog();
		}
	}

	public function test_a_new_site_on_a_network_where_we_are_active_gets_a_table_and_loses_it_on_delete() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (the multisite PHPUnit run).' );
		}
		$active = static function () {
			return array( plugin_basename( PERFBREAKER_FILE ) => time() );
		};
		add_filter( 'pre_site_option_active_sitewide_plugins', $active );
		$site = self::factory()->blog->create();
		remove_filter( 'pre_site_option_active_sitewide_plugins', $active );

		switch_to_blog( $site );
		$table = Lifecycle::table();
		$this->assertTrue( $this->table_exists( $table ) );
		restore_current_blog();

		wp_delete_site( $site );
		$this->assertFalse( $this->table_exists( $table ) );
	}

	/**
	 * Our option values on the current site.
	 *
	 * @return array<string,mixed>
	 */
	private function option_values(): array {
		$values = array();
		foreach ( $this->our_options() as $name ) {
			$values[ $name ] = array( get_option( $name ), $this->autoload_of( $name ) );
		}
		return $values;
	}
}
