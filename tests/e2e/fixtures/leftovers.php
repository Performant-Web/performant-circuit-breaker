<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfbreaker_like  = '%' . $wpdb->esc_like( 'perfbreaker' ) . '%';
$perfbreaker_found = array();
$perfbreaker_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfbreaker_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfbreaker_found[] = $where . ':' . $name;
	}
};

$perfbreaker_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfbreaker_sites as $perfbreaker_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfbreaker_site );
	}
	$perfbreaker_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfbreaker_like ) );
	$perfbreaker_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfbreaker_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfbreaker_hooks ) {
		foreach ( array_keys( (array) $perfbreaker_hooks ) as $perfbreaker_hook ) {
			if ( false !== strpos( (string) $perfbreaker_hook, 'perfbreaker' ) ) {
				$perfbreaker_found[] = 'cron:' . $perfbreaker_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfbreaker_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfbreaker' ) . '%' ) );
	$perfbreaker_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfbreaker_groups ) ) ) ) {
		$perfbreaker_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfbreaker_groups} WHERE slug LIKE %s", $perfbreaker_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfbreaker_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfbreaker_like ) );
}
$perfbreaker_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfbreaker_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfbreaker*' ) as $perfbreaker_path ) {
	$perfbreaker_found[] = 'uploads:' . basename( (string) $perfbreaker_path );
}

$perfbreaker_found = array_values( array_unique( $perfbreaker_found ) );
sort( $perfbreaker_found );
echo wp_json_encode( $perfbreaker_found );
