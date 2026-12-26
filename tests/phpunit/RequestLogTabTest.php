<?php
/**
 * Covers the Request log tab on Tools → Circuit Breaker.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's option and filter names.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\HostsScreen;
use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;

/**
 * SPEC F12 criteria 1, 2, 6, 7, 8, §10.
 */
class RequestLogTabTest extends LifecycleTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		global $wpdb;
		$wpdb->query( 'DELETE FROM `' . Lifecycle::requests_table() . '`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test setup.
		$_GET['tab'] = 'requests';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'tools_page_performant-circuit-breaker' );
	}

	public function tear_down() {
		unset( $_GET['tab'], $_REQUEST['paged'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function row( string $host, ?int $duration, string $result ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup.
			Lifecycle::requests_table(),
			array(
				'recorded_at' => gmdate( 'Y-m-d H:i:s' ),
				'host'        => $host,
				'plugin'      => 'acme',
				'duration_ms' => $duration,
				'result'      => $result,
			)
		);
	}

	private function page(): string {
		ob_start();
		try {
			( new HostsScreen() )->render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	public function test_with_no_rows_the_empty_state_and_the_f9_notice_show() {
		$html = $this->page();
		$this->assertStringContainsString( 'No outside calls recorded yet. Calls made through the WordPress HTTP API are listed here from now on.', $html );
		$this->assertStringContainsString( 'Calls made with raw cURL', $html );
		$this->assertStringContainsString( 'nav-tab-active', $html );
	}

	public function test_results_are_worded_for_people() {
		$this->row( 'blocked.test', null, 'blocked' );
		$this->row( 'down.test', 12, '503' );
		$html = $this->page();
		$this->assertStringContainsString( 'Blocked, no network call', $html );
		$this->assertStringContainsString( '–', $html );
		$this->assertStringContainsString( 'HTTP 503', $html );
		$this->assertStringContainsString( '12 ms', $html );
	}

	public function test_an_unreadable_table_shows_the_error_and_no_list() {
		update_option( Lifecycle::VERSION_OPTION, 1 );
		$html = $this->page();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( Lifecycle::requests_table(), $html );
		$this->assertStringNotContainsString( 'wp-list-table', $html );
	}

	public function test_a_thousand_rows_list_fifty_newest_first_in_at_most_six_queries() {
		global $wpdb;
		$values = array();
		for ( $i = 1; $i <= 1000; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s)', gmdate( 'Y-m-d H:i:s' ), 'host' . $i . '.test', '200' );
		}
		$wpdb->query( 'INSERT INTO `' . Lifecycle::requests_table() . '` (recorded_at, host, result) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test setup.

		$html  = '';
		$count = QueryCounter::count(
			function () use ( &$html ) {
				$html = $this->page();
			}
		);
		$this->assertLessThanOrEqual( 6, $count );
		$this->assertSame( 50, substr_count( $html, '<strong>host' ) );
		$this->assertStringContainsString( '<strong>host1000.test', $html );
		$this->assertStringNotContainsString( '<strong>host950.test', $html );
	}

	public function test_an_editor_is_refused() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->expectException( \WPDieException::class );
		$this->page();
	}
}
