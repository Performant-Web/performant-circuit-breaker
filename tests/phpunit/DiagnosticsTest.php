<?php
/**
 * Covers the Copy diagnostics text (CORE C8).
 *
 * @package Performant\CircuitBreaker
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Core's option and filter names.

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Admin\Diagnostics;
use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\State\Store;

/**
 * SPEC §7, §10.
 */
class DiagnosticsTest extends LifecycleTestCase {

	public function set_up() {
		parent::set_up();
		Lifecycle::install();
		delete_option( Mode::OPTION );
	}

	public function tear_down() {
		delete_option( 'active_plugins' );
		parent::tear_down();
	}

	private function open( int $at, string $error = 'cURL error 28: Operation timed out' ): array {
		return array_merge(
			Store::fresh_record(),
			array(
				'state'         => 'open',
				'failures'      => array( $at ),
				'last_error'    => $error,
				'last_error_at' => $at,
				'plugin'        => 'acme',
			)
		);
	}

	private function text( ?array $records = null ): string {
		return ( new Diagnostics( $records ?? array() ) )->text();
	}

	public function test_the_six_sections_appear_in_order() {
		$records = array(
			'a.example.test' => $this->open( 1000 ),
			'b.example.test' => Store::fresh_record(),
		);
		update_option( Mode::OPTION, array( 'mode' => 'all', 'chosen' => array() ) ); // phpcs:ignore
		$text   = $this->text( $records );
		$labels = array( 'Plugin version:', 'Mode:', 'Active plugins:', 'Hosts:', 'Trip log:', 'Problems:' );
		$last   = -1;
		foreach ( $labels as $label ) {
			$at = strpos( $text, $label );
			$this->assertNotFalse( $at, $label );
			$this->assertGreaterThan( $last, $at, $label );
			$last = $at;
		}
		$this->assertStringContainsString( 'a.example.test | paused | 1', $text );
		$this->assertStringContainsString( 'watching=1', $text );
	}

	public function test_no_url_or_secret_is_included() {
		$error = Normaliser::scrub( 'Failed https://api.example.test/x?key=SECRET' );
		$text  = $this->text( array( 'api.example.test' => $this->open( 1000, $error ) ) );
		$this->assertStringContainsString( 'api.example.test', $text );
		$this->assertStringNotContainsString( 'SECRET', $text );
		$this->assertStringNotContainsString( '/x', $text );
		preg_match_all( '#https?://\S*#', $text, $found );
		$home = wp_parse_url( home_url() );
		$this->assertSame( array( $home['scheme'] . '://' . $home['host'] ), array_unique( $found[0] ) );
	}

	public function test_hosts_are_ordered_and_stop_at_twenty() {
		update_option( Mode::OPTION, array( 'mode' => 'all', 'chosen' => array() ) ); // phpcs:ignore
		$records = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$records[ sprintf( 'h%02d.example.test', $i ) ] = $this->open( 5000 );
		}
		$records['old.example.test'] = $this->open( 10 );
		$records['z.example.test']   = $this->open( 9000 );
		$lines                       = array_values( array_filter( explode( "\n", $this->text( $records ) ), fn( $l ) => str_contains( $l, ' | paused | ' ) ) );
		$this->assertCount( 20, $lines );
		$this->assertStringStartsWith( 'z.example.test', $lines[0] );
		$this->assertStringStartsWith( 'h00.example.test', $lines[1] );
		$this->assertStringStartsWith( 'h18.example.test', $lines[19] );
	}

	public function test_empty_store_and_log() {
		$text = $this->text();
		$this->assertStringContainsString( 'Hosts: none recorded yet', $text );
		$this->assertStringContainsString( 'Trip log: empty', $text );
		$this->assertStringContainsString( 'Problems: none', $text );
	}

	public function test_missing_table() {
		delete_option( Lifecycle::VERSION_OPTION );
		$text = $this->text();
		$this->assertStringContainsString( 'Trip log: table missing', $text );
		$this->assertStringContainsString( 'failed verification', $text );
	}

	public function test_problems() {
		update_option( 'active_plugins', array( 'reqlock/reqlock.php' ) );
		$text = $this->text( array( 'a.example.test' => $this->open( 1000 ) ) );
		$this->assertStringContainsString( 'Another blocker is active: reqlock', $text );
		$this->assertStringContainsString( 'Mode is off and 1 hosts would be paused', $text );
	}

	public function test_site_health_gets_the_section() {
		$info = ( new Diagnostics( array() ) )->site_health( array() );
		$this->assertArrayHasKey( 'performant-circuit-breaker', $info );
		$fields = $info['performant-circuit-breaker']['fields'];
		$this->assertArrayHasKey( 'diagnostics', $fields );
		$this->assertSame( 'Diagnostics', $fields['diagnostics']['label'] );
		foreach ( $fields as $field ) {
			$this->assertFalse( $field['private'] );
		}
	}
}
