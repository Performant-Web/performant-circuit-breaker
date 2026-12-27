<?php
/**
 * Covers the Plugin rules panel.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's option names.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\HostsScreen;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\Policy\PluginRules;
use Performant\CircuitBreaker\Rest\Routes;
use Performant\CircuitBreaker\State\Store;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_UnitTestCase;

/**
 * SPEC F14 criteria 6 and 7, §10.
 */
class PluginRulesPanelTest extends WP_UnitTestCase {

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
		Plugin::store()->persist();
		delete_option( Mode::OPTION );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function seen( string $host, string $plugin ): void {
		$this->hosts[] = $host;
		Plugin::store()->put( $host, array_merge( Store::fresh_record(), array( 'plugin' => $plugin ) ) );
	}

	private function page(): string {
		ob_start();
		try {
			( new HostsScreen() )->render();
		} finally {
			$html = ob_get_clean();
		}
		return $html;
	}

	public function test_the_empty_state_shows_when_nothing_is_seen_or_ruled() {
		$html = $this->page();

		$this->assertStringContainsString( 'Plugin rules', $html );
		$this->assertStringContainsString( 'Plugins appear here after their first outside call.', $html );
		$this->assertStringNotContainsString( 'id="perfbreaker-plugin-rules"', $html );
	}

	public function test_seen_plugins_are_listed_a_to_z_with_no_rule_selected() {
		$this->seen( 'one.example.test', 'b-plugin' );
		$this->seen( 'two.example.test', 'a-plugin' );
		$html = $this->page();

		$this->assertLessThan( strpos( $html, 'data-plugin="b-plugin"' ), strpos( $html, 'data-plugin="a-plugin"' ) );
		$this->assertSame( 2, preg_match_all( '#<option value="none" selected=\'selected\'>No rule</option>#', $html ) );
		$this->assertStringNotContainsString( 'Not seen lately', $html );
	}

	public function test_a_rule_for_an_unseen_plugin_shows_not_seen_lately_and_remove_rule() {
		update_option( Mode::OPTION, array_merge( Mode::DEFAULTS, array( 'plugin_rules' => array( 'gone-plugin' => 'never' ) ) ) );
		$html = $this->page();

		$this->assertStringContainsString( 'Not seen lately', $html );
		$this->assertStringContainsString( 'Remove rule', $html );
		$this->assertStringContainsString( '<option value="never" selected=\'selected\'>Never block its calls</option>', $html );
	}

	public function test_200_host_records_add_at_most_6_queries() {
		for ( $i = 0; $i < 200; $i++ ) {
			$this->seen( "h{$i}.example.test", 'plugin-' . ( $i % 20 ) );
		}
		Plugin::store()->persist();
		wp_cache_delete( 'alloptions', 'options' );
		wp_load_alloptions();

		$queries = QueryCounter::count( fn() => $this->page() );

		$this->assertLessThanOrEqual( 6, $queries );
	}

	public function test_the_timeout_control_is_off_and_2_on_a_fresh_install_and_shows_what_was_saved() {
		$html = $this->page();

		$this->assertStringContainsString( 'Shorten the timeout for a host that is starting to fail', $html );
		$this->assertMatchesRegularExpression( '#<input[^>]*name="shorten_timeout"(?![^>]*checked)[^>]*>#', $html );
		$this->assertMatchesRegularExpression( '#<input[^>]*name="shortened_timeout"[^>]*value="2"#', $html );

		( new Mode() )->update_timeout( true, 5 );
		$html = $this->page();

		$this->assertMatchesRegularExpression( '#<input[^>]*name="shorten_timeout"[^>]*checked#', $html );
		$this->assertMatchesRegularExpression( '#<input[^>]*name="shortened_timeout"[^>]*value="5"#', $html );
	}

	public function test_201_plugins_render_and_a_save_of_only_the_chosen_rule_saves() {
		for ( $i = 0; $i < 201; $i++ ) {
			$this->seen( "many{$i}.example.test", sprintf( 'plugin-%03d', $i ) );
		}
		$html = $this->page();

		$this->assertSame( 201, substr_count( $html, 'data-plugin="plugin-' ) );

		// The panel's script sends only the choices that are not "No rule", so 201 listed plugins save.
		$request = new \WP_REST_Request( 'POST', '/' . Routes::NAMESPACE . '/settings' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'plugin_rules' => array( 'plugin-007' => 'never' ) ) ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'plugin-007' => 'never' ), ( new PluginRules() )->stored() );
	}

	public function test_an_editor_gets_no_panel() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->expectException( \WPDieException::class );
		$this->page();
	}
}
