<?php
/**
 * Covers Policy\Mode.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\PluginRules;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Mode: off by default, all or chosen hosts, and a corrupt option never turns blocking on.
 */
class ModeTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Mode::OPTION );
	}

	public function test_fresh_site_is_off_and_blocks_nothing() {
		$mode = new Mode();
		$this->assertSame( 'off', $mode->current() );
		$this->assertSame( array(), $mode->chosen() );
		$this->assertFalse( $mode->blocks( 'a.example.test' ) );
	}

	public function test_all_blocks_any_host() {
		$mode = new Mode();
		$this->assertTrue( $mode->update( 'all' ) );
		$this->assertTrue( $mode->blocks( 'a.example.test' ) );
		$this->assertTrue( $mode->blocks( 'b.example.test' ) );
	}

	public function test_chosen_blocks_only_chosen_hosts_exactly() {
		$mode = new Mode();
		$this->assertTrue( $mode->update( 'chosen', array( 'a.example.test' ) ) );
		$this->assertTrue( $mode->blocks( 'a.example.test' ) );
		$this->assertFalse( $mode->blocks( 'b.example.test' ) );
		$this->assertFalse( $mode->blocks( 'example.test' ) );
	}

	public function test_chosen_does_not_block_a_subdomain_of_a_chosen_host() {
		$mode = new Mode();
		$mode->update( 'chosen', array( 'api.example.test' ) );
		$this->assertFalse( $mode->blocks( 'example.test' ) );
		$this->assertFalse( $mode->blocks( 'x.api.example.test' ) );
	}

	public function test_unknown_mode_is_rejected_and_nothing_changes() {
		$mode = new Mode();
		$mode->update( 'chosen', array( 'a.example.test' ) );

		$result = $mode->update( 'everything' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfbreaker_invalid_mode', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'chosen', $mode->current() );
		$this->assertSame( array( 'a.example.test' ), $mode->chosen() );
	}

	public function test_invalid_chosen_host_is_rejected_and_nothing_changes() {
		$mode = new Mode();
		$mode->update( 'all' );

		$result = $mode->update( 'chosen', array( 'bad host' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfbreaker_invalid_host', $result->get_error_code() );
		$this->assertSame( 'all', $mode->current() );
	}

	public function test_chosen_hosts_are_normalised_and_deduplicated() {
		$mode = new Mode();
		$mode->update( 'chosen', array( 'https://A.example.test/path', 'a.example.test' ) );
		$this->assertSame( array( 'a.example.test' ), $mode->chosen() );
	}

	public function test_more_than_the_cap_is_cut_to_200_hosts() {
		$mode  = new Mode();
		$hosts = array();
		for ( $i = 0; $i < 250; $i++ ) {
			$hosts[] = "h{$i}.example.test";
		}
		$mode->update( 'chosen', $hosts );
		$this->assertCount( 200, $mode->chosen() );
	}

	public function test_corrupt_option_reads_as_off() {
		update_option( Mode::OPTION, 'all' );
		$mode = new Mode();
		$this->assertSame( 'off', $mode->current() );
		$this->assertFalse( $mode->blocks( 'a.example.test' ) );
	}

	public function test_unknown_stored_mode_reads_as_off() {
		update_option(
			Mode::OPTION,
			array(
				'mode'   => 'everything',
				'chosen' => array(),
			)
		);
		$mode = new Mode();
		$this->assertSame( 'off', $mode->current() );
		$this->assertFalse( $mode->blocks( 'a.example.test' ) );
	}

	public function test_option_with_only_timeout_keys_reads_as_off_and_keeps_them() {
		update_option(
			Mode::OPTION,
			array(
				'shorten_timeout'   => true,
				'shortened_timeout' => 4,
			)
		);
		$mode = new Mode();
		$this->assertSame( 'off', $mode->current() );
		$this->assertTrue( $mode->shorten_timeout() );
		$this->assertSame( 4, $mode->shortened_timeout() );
	}

	public function test_option_is_not_autoloaded() {
		$mode = new Mode();
		$mode->update( 'all' );

		$this->assertArrayNotHasKey( Mode::OPTION, wp_load_alloptions() );
	}

	public function test_saving_the_mode_keeps_plugin_rules_and_saving_rules_keeps_the_mode() {
		$mode = new Mode();
		$mode->update( 'chosen', array( 'a.example.test' ) );
		( new PluginRules() )->save( array( 'woocommerce' => 'never' ) );

		$this->assertSame( 'chosen', ( new Mode() )->current() );
		$this->assertSame( array( 'a.example.test' ), ( new Mode() )->chosen() );

		( new Mode() )->update( 'all' );
		$this->assertSame( array( 'woocommerce' => 'never' ), ( new PluginRules() )->stored() );
	}
}
