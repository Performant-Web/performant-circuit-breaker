<?php
/**
 * Covers Host\Normaliser: host names only, owner input validated, URLs scrubbed from error text (SPEC §6, §9, §13).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Host\Normaliser;
use WP_UnitTestCase;

/**
 * Covers Normaliser::from_url(), from_input() and scrub().
 */
class NormaliserTest extends WP_UnitTestCase {

	public function test_from_url_keeps_only_the_lower_case_host() {
		$this->assertSame( 'api.example.test', Normaliser::from_url( 'https://API.Example.test:8443/x?key=SECRET#y' ) );
	}

	public function test_from_url_drops_user_info() {
		$this->assertSame( 'example.test', Normaliser::from_url( 'http://user:pw@example.test/' ) );
	}

	public function test_from_url_keeps_ip_addresses() {
		$this->assertSame( '203.0.113.5', Normaliser::from_url( 'https://203.0.113.5/x' ) );
		$this->assertSame( '::1', Normaliser::from_url( 'http://[::1]:8080/' ) );
	}

	public function test_from_url_lower_cases_ascii_hosts() {
		$this->assertSame( 'api.example.test', Normaliser::from_url( 'https://API.Example.TEST/' ) );
	}

	public function test_from_url_keeps_idn_hosts_as_received() {
		$this->assertSame( 'bücher.example', Normaliser::from_url( 'https://bücher.example/' ) );
		$this->assertSame( 'xn--bcher-kva.example', Normaliser::from_url( 'https://xn--bcher-kva.example/' ) );
	}

	public function test_from_url_removes_a_trailing_dot() {
		$this->assertSame( 'example.test', Normaliser::from_url( 'https://example.test./' ) );
	}

	public function test_from_url_returns_null_without_a_host() {
		$this->assertNull( Normaliser::from_url( 'not a url' ) );
		$this->assertNull( Normaliser::from_url( '' ) );
	}

	public function test_from_input_accepts_a_bare_host_and_a_url() {
		$this->assertSame( 'licence.example.test', Normaliser::from_input( 'licence.example.test' ) );
		$this->assertSame( 'licence.example.test', Normaliser::from_input( ' https://licence.example.test/path ' ) );
		$this->assertSame( 'licence.example.test', Normaliser::from_input( 'LICENCE.example.test.' ) );
	}

	public function test_from_input_accepts_a_host_of_exactly_253_characters() {
		$host = str_repeat( 'a.', 126 ) . 'a';

		$this->assertSame( 253, strlen( $host ) );
		$this->assertSame( $host, Normaliser::from_input( $host ) );
	}

	public function test_from_input_accepts_ip_addresses() {
		$this->assertSame( '203.0.113.5', Normaliser::from_input( '203.0.113.5' ) );
		$this->assertSame( '::1', Normaliser::from_input( '[::1]' ) );
	}

	public function test_from_input_rejects_invalid_input() {
		$this->assertNull( Normaliser::from_input( 'bad host' ) );
		$this->assertNull( Normaliser::from_input( 'a_b.test' ) );
		$this->assertNull( Normaliser::from_input( str_repeat( 'a', 254 ) ) );
		// 255 characters made only of valid 1-character labels: only the 253-character total limit rejects it.
		$this->assertNull( Normaliser::from_input( str_repeat( 'a.', 127 ) . 'a' ) );
		$this->assertNull( Normaliser::from_input( str_repeat( 'a', 64 ) . '.test' ) );
		$this->assertNull( Normaliser::from_input( '' ) );
	}

	public function test_scrub_replaces_a_url_with_its_host() {
		$text = Normaliser::scrub( 'cURL error 28: Failed to connect to https://api.example.test/x?key=SECRET' );

		$this->assertStringContainsString( 'api.example.test', $text );
		$this->assertStringNotContainsString( 'SECRET', $text );
		$this->assertStringNotContainsString( '/x', $text );
	}

	public function test_scrub_cuts_text_to_the_maximum_length() {
		$this->assertSame( 200, mb_strlen( Normaliser::scrub( str_repeat( 'a', 500 ) ) ) );
		$this->assertSame( 5, mb_strlen( Normaliser::scrub( str_repeat( 'a', 500 ), 5 ) ) );
	}
}
