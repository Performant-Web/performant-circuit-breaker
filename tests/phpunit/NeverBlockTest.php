<?php
/**
 * Covers Policy\NeverBlock.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\Tests\Lab\QueryCounter;
use WP_UnitTestCase;

/**
 * Covers NeverBlock.
 */
class NeverBlockTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( NeverBlock::OPTION );
	}

	public function test_wordpress_org_and_subdomains() {
		$policy = new NeverBlock();
		foreach ( array( 'wordpress.org', 'api.wordpress.org', 'downloads.wordpress.org' ) as $host ) {
			$this->assertSame( 'wordpress_org', $policy->reason( $host ) );
		}
		$this->assertNull( $policy->reason( 'notwordpress.org' ) );
	}

	public function test_own_site_and_loopback_without_queries() {
		$policy = new NeverBlock();
		$home   = Normaliser::from_url( home_url() );
		foreach ( array( $home, 'localhost', '127.0.0.1', '::1' ) as $host ) {
			$this->assertSame( 'own_site', $policy->reason( $host ) );
		}
		$queries = QueryCounter::count(
			function () use ( $policy, $home ) {
				$policy->is_own_site( $home );
				$policy->is_own_site( 'api.example.test' );
			}
		);
		$this->assertSame( 0, $queries );
	}

	public function test_owner_list_covers_subdomains() {
		update_option( NeverBlock::OPTION, array( 'hosts' => array( 'licence.example.test' ) ) );
		$policy = new NeverBlock();
		$this->assertSame( 'owner', $policy->reason( 'licence.example.test' ) );
		$this->assertSame( 'owner', $policy->reason( 'eu.licence.example.test' ) );
		$this->assertNull( $policy->reason( 'api.example.test' ) );
		$this->assertTrue( $policy->is_protected( 'licence.example.test' ) );
	}

	public function test_payment_hosts_and_owner_removal() {
		$add = function () {
			return array( 'pay.example.test' );
		};
		add_filter( 'perfbreaker_protected_hosts', $add );
		$this->assertSame( 'payment', ( new NeverBlock() )->reason( 'pay.example.test' ) );

		update_option( NeverBlock::OPTION, array( 'unprotected' => array( 'pay.example.test' ) ) );
		$this->assertNull( ( new NeverBlock() )->reason( 'pay.example.test' ) );
		remove_filter( 'perfbreaker_protected_hosts', $add );
	}

	public function test_sanitise_rejects_bad_host_and_normalises() {
		$policy = new NeverBlock();
		$error  = $policy->sanitise( array( 'hosts' => array( 'bad host' ) ) );
		$this->assertWPError( $error );
		$this->assertSame( 'perfbreaker_invalid_host', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertSame( 'bad host', $error->get_error_data()['host'] );

		$ok = $policy->sanitise( array( 'hosts' => array( ' https://Licence.example.test/x ', 'licence.example.test' ) ) );
		$this->assertSame( array( 'licence.example.test' ), $ok['hosts'] );
	}

	public function test_unprotected_keeps_only_payment_hosts() {
		$add = function () {
			return array( 'pay.example.test' );
		};
		add_filter( 'perfbreaker_protected_hosts', $add );
		$ok = ( new NeverBlock() )->sanitise( array( 'unprotected' => array( 'pay.example.test', 'other.example.test' ) ) );
		remove_filter( 'perfbreaker_protected_hosts', $add );
		$this->assertSame( array( 'pay.example.test' ), $ok['unprotected'] );
	}

	public function test_corrupt_option_reads_as_empty() {
		update_option( NeverBlock::OPTION, 'garbage' );
		$this->assertNull( ( new NeverBlock() )->reason( 'api.example.test' ) );
	}
}
