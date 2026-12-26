<?php
/**
 * Covers the early loader (SPEC F7).
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test fixtures in a temporary folder.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's REST server global.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\HostsScreen;
use Performant\CircuitBreaker\Loader\MuInstaller;
use Performant\CircuitBreaker\Rest\Routes;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Loader\MuInstaller, its routes and its screen section.
 */
class MuInstallerTest extends WP_UnitTestCase {

	/**
	 * A temporary folder for this test.
	 *
	 * @var string
	 */
	private $base;

	public function set_up() {
		parent::set_up();
		$this->base = untrailingslashit( get_temp_dir() ) . '/perfbreaker-mu-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->base );
		// The test files' owner is not the PHP user here; a site where it is gets `direct` by itself.
		add_filter( 'filesystem_method', array( $this, 'direct' ) );
	}

	public function direct(): string {
		return 'direct';
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->delete_tree( $this->base );
		parent::tear_down();
	}

	public function test_install_creates_the_folder_and_one_valid_file_and_remove_deletes_it() {
		$dir       = $this->base . '/mu-plugins';
		$installer = new MuInstaller( $dir );
		$this->assertSame( 'missing', $installer->status() );

		$this->assertTrue( $installer->install() );

		$this->assertSame( 'installed', $installer->status() );
		$this->assertSame( array( MuInstaller::FILE ), array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ) );
		$source = file_get_contents( $installer->path() );
		$this->assertStringStartsWith( '<?php', $source );
		$this->assertStringContainsString( MuInstaller::MARKER, $source );
		$this->assertStringContainsString( plugin_basename( PERFBREAKER_FILE ), $source );
		$this->assertParses( $source );

		$this->assertTrue( $installer->install(), 'Our own file is rewritten.' );
		$this->assertTrue( $installer->remove() );
		$this->assertSame( 'missing', $installer->status() );
		$this->assertFileDoesNotExist( $installer->path() );
		$this->assertTrue( $installer->remove(), 'Removing a missing file is fine.' );
	}

	public function test_a_foreign_file_is_never_changed() {
		$installer = new MuInstaller( $this->base );
		file_put_contents( $installer->path(), "<?php\n// Someone else's file.\n" );

		$this->assertSame( 'foreign', $installer->status() );
		foreach ( array( $installer->install(), $installer->remove() ) as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'perfbreaker_loader_foreign', $result->get_error_code() );
			$this->assertSame( 409, $result->get_error_data()['status'] );
		}
		$this->assertSame( "<?php\n// Someone else's file.\n", file_get_contents( $installer->path() ) );
	}

	public function test_without_direct_file_access_install_is_refused_and_nothing_is_written() {
		remove_filter( 'filesystem_method', array( $this, 'direct' ) );
		add_filter( 'filesystem_method', static fn() => 'ftpext' );
		$installer = new MuInstaller( $this->base );

		$result = $installer->install();

		$this->assertWPError( $result );
		$this->assertSame( 'perfbreaker_loader_unwritable', $result->get_error_code() );
		$this->assertFileDoesNotExist( $installer->path() );
	}

	public function test_a_folder_path_that_is_a_file_is_unwritable() {
		file_put_contents( $this->base . '/not-a-folder', 'x' );
		$installer = new MuInstaller( $this->base . '/not-a-folder' );

		$this->assertSame( 'unwritable', $installer->status() );
		$result = $installer->install();
		$this->assertWPError( $result );
		$this->assertSame( 'perfbreaker_loader_unwritable', $result->get_error_code() );
	}

	public function test_the_loader_does_nothing_while_the_plugin_is_inactive() {
		$installer = new MuInstaller( $this->base );
		$source    = $installer->contents();

		$this->assertStringContainsString( "get_option( 'active_plugins'", $source );
		$this->assertStringContainsString( "get_site_option( 'active_sitewide_plugins'", $source );
		$this->assertStringContainsString( 'Plugin::boot()', $source );
	}

	public function test_the_routes_refuse_an_editor_and_install_for_an_administrator() {
		$installer = new MuInstaller( $this->base . '/mu-plugins' );
		global $wp_rest_server;
		// Only our routes, on a folder of this test's own (the test case restores the hooks afterwards).
		remove_all_actions( 'rest_api_init' );
		add_action( 'rest_api_init', array( new Routes( $installer ), 'register' ) );
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( '/loader/install' )->get_status() );
		$this->assertSame( 403, $this->post( '/loader/remove' )->get_status() );
		$this->assertSame( 'missing', $installer->status() );

		$this->become_administrator();
		$response = $this->post( '/loader/install' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'status' => 'installed' ), $response->get_data() );

		$response = $this->post( '/loader/remove' );
		$this->assertSame( array( 'status' => 'missing' ), $response->get_data() );
	}

	public function test_on_a_network_a_site_administrator_may_not_install() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (the multisite PHPUnit run).' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( MuInstaller::can_manage() );
	}

	public function test_the_screen_shows_the_contents_to_place_by_hand_when_unwritable() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->become_administrator();
		set_current_screen( 'tools_page_performant-circuit-breaker' );
		file_put_contents( $this->base . '/not-a-folder', 'x' );
		$installer = new MuInstaller( $this->base . '/not-a-folder' );

		ob_start();
		( new HostsScreen( $installer ) )->render();
		$html = (string) ob_get_clean();
		set_current_screen( 'front' );

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'The mu-plugins folder is not writable.', $html );
		$this->assertStringContainsString( esc_textarea( $installer->contents() ), $html );
		$this->assertMatchesRegularExpression( '/<textarea readonly[^>]*>/', $html );
		$this->assertStringNotContainsString( 'data-action="install"', $html );
	}

	private function become_administrator(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );
	}

	private function post( string $route ) {
		return rest_do_request( new WP_REST_Request( 'POST', '/' . Routes::NAMESPACE . $route ) );
	}

	private function assertParses( string $source ): void {
		try {
			token_get_all( $source, TOKEN_PARSE );
		} catch ( \ParseError $error ) {
			$this->fail( 'The loader does not parse: ' . $error->getMessage() );
		}
		$this->addToAssertionCount( 1 );
	}

	private function delete_tree( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( array_diff( scandir( $path ), array( '.', '..' ) ) as $entry ) {
				$this->delete_tree( $path . '/' . $entry );
			}
			rmdir( $path );
		} elseif ( file_exists( $path ) ) {
			unlink( $path );
		}
	}
}
