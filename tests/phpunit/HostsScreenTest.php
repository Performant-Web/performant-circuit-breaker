<?php
/**
 * Covers Tools → Circuit Breaker.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's option and filter names.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\HostsScreen;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_UnitTestCase;

/**
 * SPEC F5, F9, §10, §11.
 */
class HostsScreenTest extends WP_UnitTestCase {

	/**
	 * Hosts this test stored.
	 *
	 * @var string[]
	 */
	private $hosts = array();

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		delete_option( Mode::OPTION );
		delete_option( NeverBlock::OPTION );
		delete_option( 'perfbreaker_keep_data' );
		foreach ( array_keys( Plugin::store()->all() ) as $host ) {
			Plugin::store()->forget( $host );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'tools_page_performant-circuit-breaker' );
	}

	public function tear_down() {
		foreach ( $this->hosts as $host ) {
			Plugin::store()->forget( $host );
		}
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function store( string $host, array $record = array() ): void {
		$this->hosts[] = $host;
		Plugin::store()->put( $host, array_merge( Store::fresh_record(), $record ) );
	}

	private function open( string $host, string $plugin = 'acme' ): void {
		$this->store(
			$host,
			array(
				'state'         => 'open',
				'failures'      => array( time() - 5, time() - 3, time() - 1 ),
				'pause'         => 300,
				'next_trial_at' => time() + 300,
				'last_error'    => 'cURL error 28: Operation timed out',
				'last_error_at' => time() - 1,
				'plugin'        => $plugin,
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

	/**
	 * The text of a host's row.
	 *
	 * @param string $html The page.
	 * @param string $host The row's host.
	 */
	private function row( string $html, string $host ): string {
		$this->assertMatchesRegularExpression( '#<tr data-host="' . preg_quote( $host, '#' ) . '">.*?</tr>#s', $html );
		preg_match( '#<tr data-host="' . preg_quote( $host, '#' ) . '">(.*?)</tr>#s', $html, $match );
		return $match[1];
	}

	public function test_with_no_records_the_page_has_the_empty_state_and_the_f9_notice() {
		$html = $this->page();

		$this->assertStringContainsString( 'No outside calls recorded yet. Circuit Breaker watches every call made through the WordPress HTTP API and lists each host here after its first call.', $html );
		$this->assertStringContainsString( 'Calls made with raw cURL, SDKs with their own client, or from the browser are not seen.', $html );
	}

	public function test_rows_show_each_status() {
		( new Mode() )->update( 'chosen', array( 'paused.example.test' ) );
		$this->store( 'closed.example.test' );
		$this->open( 'paused.example.test' );
		$this->open( 'would.example.test' );
		$this->open( 'api.wordpress.org' );

		$html = $this->page();

		$this->assertStringContainsString( 'Watching', $this->row( $html, 'closed.example.test' ) );
		$this->assertStringContainsString( 'Paused until', $this->row( $html, 'paused.example.test' ) );
		$this->assertStringContainsString( 'This host failed 3 times in a row. Calls to it are paused', $this->row( $html, 'paused.example.test' ) );
		$this->assertStringContainsString( 'Would be paused', $this->row( $html, 'would.example.test' ) );
		$this->assertStringContainsString( 'data-action="reset"', $this->row( $html, 'would.example.test' ) );
		$this->assertStringContainsString( 'Never blocked', $this->row( $html, 'api.wordpress.org' ) );
		$this->assertStringNotContainsString( 'data-action="reset"', $this->row( $html, 'closed.example.test' ) );
		$this->assertLessThan( strpos( $html, 'would.example.test' ), strpos( $html, 'paused.example.test' ), 'paused rows come first' );
	}

	public function test_open_hosts_in_mode_all_are_paused_and_in_mode_off_would_be() {
		$this->open( 'api.example.test' );
		$this->assertStringContainsString( 'Would be paused', $this->row( $this->page(), 'api.example.test' ) );

		( new Mode() )->update( 'all' );
		$this->assertStringContainsString( 'Paused until', $this->row( $this->page(), 'api.example.test' ) );
	}

	public function test_a_record_without_a_plugin_shows_unknown() {
		$this->open( 'api.example.test', '' );

		$this->assertStringContainsString( 'unknown', $this->row( $this->page(), 'api.example.test' ) );
	}

	public function test_with_200_hosts_rendering_adds_at_most_six_queries() {
		for ( $i = 0; $i < Store::MAX_HOSTS; $i++ ) {
			$this->open( "h{$i}.example.test" );
		}
		Plugin::store()->persist();
		wp_cache_delete( 'alloptions', 'options' );
		wp_load_alloptions();

		$queries = QueryCounter::count( fn() => $this->page() );

		$this->assertLessThanOrEqual( 6, $queries );
	}

	public function test_the_screen_shows_the_diagnostics_text_and_a_copy_button() {
		$this->open( 'api.example.test' );
		$html = $this->page();
		$this->assertStringContainsString( '<textarea id="perfbreaker-diagnostics"', $html );
		$this->assertStringContainsString( 'rows="12" readonly', $html );
		$this->assertStringContainsString( 'api.example.test | would_pause', $html );
		$this->assertStringContainsString( 'id="perfbreaker-copy"', $html );
		$this->assertStringContainsString( 'Copy diagnostics', $html );
	}

	public function test_an_editor_is_refused() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->expectException( \WPDieException::class );
		$this->page();
	}

	public function test_another_blocker_is_named() {
		update_option( 'active_plugins', array( 'reqlock/reqlock.php' ) );

		$this->assertStringContainsString( 'reqlock also blocks outside calls. Two blockers can hide each other&#039;s results.', $this->page() );
	}

	public function test_payment_hosts_show_a_line_when_empty_and_a_ticked_box_each_otherwise() {
		$none  = static fn() => array();
		add_filter( 'perfbreaker_protected_hosts', $none );
		$empty = $this->page();
		remove_filter( 'perfbreaker_protected_hosts', $none );
		$this->assertStringContainsString( 'No payment hosts are listed yet.', $empty );

		$one  = static fn() => array( 'pay.example.test' );
		add_filter( 'perfbreaker_protected_hosts', $one );
		$html = $this->page();
		remove_filter( 'perfbreaker_protected_hosts', $one );

		$this->assertStringNotContainsString( 'No payment hosts are listed yet.', $html );
		$this->assertSame( 1, preg_match_all( '#<input type="checkbox" name="protected" value="pay\.example\.test" checked=\'checked\'#', $html ) );
	}

	/**
	 * The label of the tab the page marks as current.
	 *
	 * @param string $html The page.
	 */
	private function active_tab( string $html ): string {
		preg_match( '#<a [^>]*class="nav-tab nav-tab-active"[^>]*>([^<]+)</a>#', $html, $match );
		return $match[1] ?? '';
	}

	/**
	 * The tab a raw `tab` query value selects.
	 *
	 * @param mixed $value The value of `$_GET['tab']`.
	 */
	private function tab_for( $value ): string {
		$_GET['tab'] = $value;
		try {
			return $this->active_tab( $this->page() );
		} finally {
			unset( $_GET['tab'] );
		}
	}

	public function test_the_tab_query_is_sanitised_before_it_selects_a_tab() {
		$this->assertSame( 'Request log', $this->tab_for( 'requests' ) );
		$this->assertSame( 'Request log', $this->tab_for( 'REQUESTS' ) );
		$this->assertSame( 'Hosts', $this->tab_for( 'requests/../x' ) );
		$this->assertSame( 'Hosts', $this->tab_for( '<b>requests</b>' ) );
		$this->assertSame( 'Hosts', $this->tab_for( 'nope' ) );
		$this->assertSame( 'Hosts', $this->active_tab( $this->page() ), 'no tab asked for' );
	}

	public function test_the_keep_data_box_is_unticked_by_default_and_ticked_when_the_option_is_1() {
		$box = '#<input type="checkbox" id="perfbreaker-keep-data" name="keep_data" value="1" aria-describedby="perfbreaker-keep-data-help"( checked=\'checked\')?> Keep the trip log when the plugin is deleted</label>#';

		$html = $this->page();
		$this->assertSame( 1, preg_match( $box, $html, $match ) );
		$this->assertArrayNotHasKey( 1, $match );
		$this->assertStringContainsString( 'Settings and host states are always removed.', $html );

		update_option( 'perfbreaker_keep_data', '1', false );
		$this->assertSame( 1, preg_match( $box, $this->page(), $match ) );
		$this->assertSame( " checked='checked'", $match[1] );
	}
}
