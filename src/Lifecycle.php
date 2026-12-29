<?php
/**
 * Install, migrations, deactivation and uninstall (SPEC §14, CORE C12).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker;

use Performant\CircuitBreaker\State\Store;

/**
 * Creates and verifies the trip log table and the starting options, releases blocked hosts on
 * deactivation, and removes our data on uninstall. Per site on a network (SPEC §11).
 *
 * The uninstall file loads this file on its own, possibly on an old PHP: no PHP 8 syntax here.
 */
final class Lifecycle {

	const TABLE          = 'perfbreaker_log';
	const REQUESTS_TABLE = 'perfbreaker_requests';
	const DB_VERSION     = 3;
	const VERSION_OPTION = 'perfbreaker_db_version';
	const KEEP_OPTION    = 'perfbreaker_keep_data';
	const MODE_OPTION    = 'perfbreaker_mode';

	/**
	 * Hook the migrations and the multisite table handling. Runs at boot.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_upgrade' ) );
		// After core has created the new site's tables (priority 10).
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 200 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_tables' ) );
	}

	/**
	 * The log table's name on the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * The request log's table name on the current site.
	 */
	public static function requests_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::REQUESTS_TABLE;
	}

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		self::each_site( (bool) $network_wide, array( self::class, 'install' ) );
	}

	/**
	 * Deactivation hook: stop at once and release every blocked host; keep the data.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		// The shared store may hold an older copy of the hosts; it must not write it back at shutdown.
		remove_action( 'shutdown', array( Plugin::store(), 'persist' ) );
		self::each_site( (bool) $network_wide, array( self::class, 'release' ) );
	}

	/**
	 * Uninstall: our data on every site, except what "keep data" keeps, and the early-loader file
	 * when it carries our marker, once for the network ("keep data" does not keep it: SPEC §9 Data).
	 *
	 * @param string $loader_dir The mu-plugins folder; WPMU_PLUGIN_DIR when empty (tests pass another).
	 */
	public static function uninstall( $loader_dir = '' ): void {
		self::each_site( is_multisite(), array( self::class, 'remove_data' ) );
		require_once __DIR__ . '/Loader/MuInstaller.php';
		( new Loader\MuInstaller( (string) $loader_dir ) )->remove();
	}

	/**
	 * Run the install when the stored schema is missing or older. Hooked to admin_init.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create the options and the table on the current site. Idempotent.
	 *
	 * @return bool Whether the table exists afterwards; the version is stored only then.
	 */
	public static function install(): bool {
		// An autoloaded option that doesn't exist costs a query on every outside call (SPEC §10).
		add_option( Store::OPTION, array(), '', true );
		add_option(
			self::MODE_OPTION,
			array(
				'mode'   => 'off',
				'chosen' => array(),
			),
			'',
			true
		);
		// Existing installs saved it with autoload off; the limiter reads it on every outside call (0 queries).
		wp_set_option_autoload_values( array( self::MODE_OPTION => true ) );

		self::create_table();
		self::create_requests_table();
		if ( ! self::table_exists( self::table() ) || ! self::table_exists( self::requests_table() ) ) {
			return false;
		}
		update_option( self::VERSION_OPTION, self::DB_VERSION, true );
		return true;
	}

	/**
	 * Close every open host on the current site, announce each, and write the store once.
	 */
	public static function release(): void {
		$store    = new Store();
		$released = array();
		foreach ( $store->all() as $host => $record ) {
			if ( 'open' !== ( $record['state'] ?? 'closed' ) ) {
				continue;
			}
			$record = array_merge(
				Store::fresh_record(),
				$record,
				array(
					'state'         => 'closed',
					'failures'      => array(),
					'pause'         => 0,
					'opened_at'     => 0,
					'next_trial_at' => 0,
					'changed_at'    => time(),
				)
			);
			$store->put( (string) $host, $record );
			$released[ $host ] = $record;
		}
		$store->persist();

		foreach ( $released as $host => $record ) {
			do_action( 'perfbreaker_transition', (string) $host, 'released', $record );
		}
		self::delete_options_like( 'perfbreaker\_lock\_%' );
	}

	/**
	 * Give a new site its table when we are network-active. Hooked to wp_initialize_site.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public static function initialize_site( $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! defined( 'PERFBREAKER_FILE' ) || ! is_plugin_active_for_network( plugin_basename( PERFBREAKER_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Add our table to the ones dropped with a deleted site. Hooked to wpmu_drop_tables, which runs
	 * switched to that site.
	 *
	 * @param string[] $tables Table names.
	 * @return string[]
	 */
	public static function drop_tables( $tables ): array {
		$tables   = (array) $tables;
		$tables[] = self::table();
		$tables[] = self::requests_table();
		return array_values( array_unique( $tables ) );
	}

	/**
	 * Remove our data from the current site.
	 */
	public static function remove_data(): void {
		global $wpdb;
		$keep = (bool) get_option( self::KEEP_OPTION, false );
		$kept = $keep ? array( self::KEEP_OPTION, self::VERSION_OPTION ) : array();

		self::delete_options_like( 'perfbreaker\_%', $kept );
		self::delete_options_like( '\_transient\_perfbreaker\_%' );
		self::delete_options_like( '\_transient\_timeout\_perfbreaker\_%' );

		if ( ! $keep ) {
			foreach ( array( self::table(), self::requests_table() ) as $table ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing our own table on uninstall.
			}
		}
	}

	/**
	 * Run a callback on the current site, or on every site of the network.
	 *
	 * @param bool     $every_site Whether to run on every site.
	 * @param callable $callback   Takes no arguments.
	 */
	private static function each_site( bool $every_site, callable $callback ): void {
		if ( ! $every_site || ! is_multisite() ) {
			call_user_func( $callback );
			return;
		}
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site ) {
			switch_to_blog( (int) $site );
			call_user_func( $callback );
			restore_current_blog();
		}
	}

	/**
	 * Create or update the log table with dbDelta.
	 */
	private static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		// The host key uses a 191-character prefix so it fits the 767-byte index limit of older MySQL.
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				recorded_at datetime NOT NULL,
				host varchar(253) NOT NULL DEFAULT '',
				event varchar(20) NOT NULL DEFAULT '',
				detail varchar(255) NOT NULL DEFAULT '',
				plugin varchar(100) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY recorded_at (recorded_at),
				KEY host_time (host(191),recorded_at)
			) {$charset};"
		);
	}

	/**
	 * Create or update the request log table with dbDelta (SPEC F12).
	 */
	private static function create_requests_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::requests_table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				recorded_at datetime NOT NULL,
				host varchar(253) NOT NULL DEFAULT '',
				plugin varchar(100) NOT NULL DEFAULT '',
				duration_ms int(10) unsigned NULL DEFAULT NULL,
				result varchar(20) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY recorded_at (recorded_at),
				KEY host_time (host(191),recorded_at)
			) {$charset};"
		);
	}

	/**
	 * Whether a table exists on the current site (STANDARDS §5.1).
	 *
	 * @param string $table Table name.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A schema check, not cacheable.
	}

	/**
	 * Delete the current site's options whose names match a LIKE pattern.
	 *
	 * @param string   $like   LIKE pattern, already escaped.
	 * @param string[] $except Names to keep.
	 */
	private static function delete_options_like( string $like, array $except = array() ): void {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Names to delete one by one, so the caches are cleared.
		foreach ( array_diff( (array) $names, $except ) as $name ) {
			delete_option( $name );
		}
	}
}
