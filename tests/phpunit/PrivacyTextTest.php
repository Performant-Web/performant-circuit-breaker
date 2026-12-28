<?php
/**
 * Covers the privacy policy suggestion text.
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.GlobalVariablesOverride.Prohibited -- Core's hooks and privacy list, reset per test.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\PrivacyText;
use Performant\CircuitBreaker\Log\Trips;
use WP_Privacy_Policy_Content;
use WP_UnitTestCase;

/**
 * SPEC §13.
 */
class PrivacyTextTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$GLOBALS['wp_privacy_policy_content'] = array();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
	}

	public function tear_down() {
		$GLOBALS['wp_privacy_policy_content'] = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_admin_init_adds_one_entry_with_the_text() {
		$this->assertNotFalse( has_action( 'admin_init', array( PrivacyText::class, 'add' ) ) );
		// Only ours: core's own admin_init callbacks would call WordPress.org. The test case restores the hooks.
		remove_all_actions( 'admin_init' );
		PrivacyText::register();
		do_action( 'admin_init' );

		$ours = array_values(
			array_filter(
				WP_Privacy_Policy_Content::get_suggested_policy_text(),
				static fn( $entry ) => 'Performant Circuit Breaker' === $entry['plugin_name']
			)
		);
		$this->assertCount( 1, $ours );
		$this->assertSame( '<p>' . PrivacyText::text() . '</p>', $ours[0]['policy_text'] );
		// The request log keeps every call, not only failures, so the text covers both logs.
		$this->assertStringContainsString( 'It keeps these records for 30 days and no more than 1,000 rows of each kind', $ours[0]['policy_text'] );
		$this->assertStringContainsString( 'the name of the plugin that made the call', $ours[0]['policy_text'] );
	}

	public function test_readme_privacy_section_matches_the_policy_text() {
		$readme = (string) file_get_contents( PERFBREAKER_DIR . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$this->assertSame( 1, preg_match( '/^== Privacy ==\n\n([^\n]+)\n\n/m', $readme, $match ) );
		$this->assertSame( PrivacyText::text(), $match[1] );
	}

	public function test_retention_in_the_text_matches_the_default_limits() {
		// Trips::read_limits() is what the trip and request logs prune with, so the text is checked against the same code.
		$limits = Trips::read_limits();
		$this->assertSame( 30, $limits['days'] );
		$this->assertSame( 1000, $limits['rows'] );
		$this->assertStringContainsString( $limits['days'] . ' days and no more than ' . number_format( $limits['rows'] ) . ' rows of each kind', PrivacyText::text() );
	}

	public function test_no_exporter_or_eraser_is_registered() {
		$mine = static fn( array $items ) => array_filter(
			$items,
			static fn( $item, $key ) => false !== stripos( (string) $key . wp_json_encode( $item['exporter_friendly_name'] ?? $item['eraser_friendly_name'] ?? '' ), 'circuit' ),
			ARRAY_FILTER_USE_BOTH
		);
		$this->assertSame( array(), $mine( apply_filters( 'wp_privacy_personal_data_exporters', array() ) ) );
		$this->assertSame( array(), $mine( apply_filters( 'wp_privacy_personal_data_erasers', array() ) ) );
	}
}
