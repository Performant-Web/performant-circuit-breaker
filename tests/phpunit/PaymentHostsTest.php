<?php
/**
 * Covers the shipped payment gateway host list.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Policy\NeverBlock;
use WP_UnitTestCase;

/**
 * Covers NeverBlock::PAYMENT_HOSTS.
 */
class PaymentHostsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( NeverBlock::OPTION );
	}

	/**
	 * Every shipped host, one per case.
	 *
	 * @return array<string, array{string}>
	 */
	public function hosts(): array {
		$cases = array();
		foreach ( NeverBlock::PAYMENT_HOSTS as $host ) {
			$cases[ $host ] = array( $host );
		}

		return $cases;
	}

	/**
	 * Each shipped host is protected as payment.
	 *
	 * @dataProvider hosts
	 * @param string $host Shipped host.
	 */
	public function test_each_host_is_protected_as_payment( string $host ) {
		$this->assertSame( 'payment', ( new NeverBlock() )->reason( $host ) );
	}

	/**
	 * Each shipped host is already normalised.
	 *
	 * @dataProvider hosts
	 * @param string $host Shipped host.
	 */
	public function test_each_host_is_already_normalised( string $host ) {
		$this->assertSame( $host, Normaliser::from_input( $host ) );
	}

	public function test_every_read_gateway_has_a_host() {
		$needles = array( 'stripe', 'paypal', 'squareup', 'authorize.net', 'amazon', 'klarna', 'mollie', 'braintree' );
		foreach ( $needles as $needle ) {
			$found = array_filter(
				NeverBlock::PAYMENT_HOSTS,
				static function ( $host ) use ( $needle ) {
					return false !== strpos( $host, $needle );
				}
			);
			$this->assertNotEmpty( $found, $needle );
		}
	}
}
