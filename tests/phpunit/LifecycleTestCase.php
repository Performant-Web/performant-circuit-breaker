<?php
/**
 * Shared set-up for the Lifecycle tests: real tables, cleaned up afterwards.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Lifecycle;
use WP_UnitTestCase;

/**
 * The WordPress test case turns CREATE TABLE into CREATE TEMPORARY TABLE, which `SHOW TABLES LIKE`
 * can't see, so these tests create real tables. DDL commits the open transaction, so tear_down()
 * deletes what the test stored before it drops the tables (the drop commits the deletes).
 */
abstract class LifecycleTestCase extends WP_UnitTestCase {

	/**
	 * Sites created by the test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	protected array $sites = array();

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down() {
		global $wpdb;
		$this->delete_our_options();
		foreach ( $this->sites as $site ) {
			wp_delete_site( $site );
		}
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::requests_table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test clean-up.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test clean-up.
		parent::tear_down();
	}

	/**
	 * Whether a table exists, as SHOW TABLES sees it.
	 *
	 * @param string $table Table name.
	 */
	protected function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test check.
	}

	/**
	 * Our option names on the current site, sorted.
	 *
	 * @return string[]
	 */
	protected function our_options(): array {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'perfbreaker' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test check.
		sort( $names );
		return $names;
	}

	/**
	 * The autoload flag of an option.
	 *
	 * @param string $name Option name.
	 */
	protected function autoload_of( string $name ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test check.
	}

	/**
	 * Delete every option of ours on the current site.
	 */
	private function delete_our_options(): void {
		foreach ( $this->our_options() as $name ) {
			delete_option( $name );
		}
	}
}
