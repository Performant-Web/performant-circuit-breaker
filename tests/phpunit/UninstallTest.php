<?php
/**
 * Covers the uninstall routine (SPEC §14, §9 Data).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Lifecycle;

/**
 * Covers Lifecycle::uninstall().
 */
class UninstallTest extends LifecycleTestCase {

	public function test_uninstall_leaves_no_option_transient_or_table() {
		$this->store_everything();

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->our_options() );
		$this->assertFalse( $this->table_exists( Lifecycle::table() ) );
	}

	public function test_with_keep_data_only_the_table_and_the_two_kept_options_remain() {
		$this->store_everything();
		update_option( Lifecycle::KEEP_OPTION, 1, false );

		Lifecycle::uninstall();

		$this->assertSame( array( Lifecycle::VERSION_OPTION, Lifecycle::KEEP_OPTION ), $this->our_options() );
		$this->assertTrue( $this->table_exists( Lifecycle::table() ) );
	}

	public function test_uninstall_cleans_each_site_of_a_network() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only (the multisite PHPUnit run).' );
		}
		$site          = self::factory()->blog->create();
		$this->sites[] = $site;
		switch_to_blog( $site );
		$this->store_everything();
		$table = Lifecycle::table();
		restore_current_blog();

		Lifecycle::uninstall();

		switch_to_blog( $site );
		$this->assertSame( array(), $this->our_options() );
		$this->assertFalse( $this->table_exists( $table ) );
		restore_current_blog();
	}

	public function test_uninstall_php_runs_the_routine() {
		$source = (string) file_get_contents( PERFBREAKER_DIR . '/uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$this->assertStringContainsString( 'Lifecycle::uninstall()', $source );
	}

	/**
	 * Store every kind of data we keep, on the current site.
	 */
	private function store_everything(): void {
		Lifecycle::activate( false );
		update_option( 'perfbreaker_never_block', array( 'x.test' ), false );
		add_option( 'perfbreaker_lock_' . md5( 'x.test' ), time() + 30, '', false );
		set_transient( 'perfbreaker_probe', 1, 60 );
		$this->assertNotSame( array(), $this->our_options() );
	}
}
