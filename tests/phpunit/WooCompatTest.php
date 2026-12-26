<?php
/**
 * Covers the WooCommerce compatibility declaration: HPOS and block checkout (SPEC §11).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Performant\CircuitBreaker\Plugin;
use WP_UnitTestCase;

/**
 * Covers Plugin::declare_woocommerce_compatibility().
 *
 * Each test runs in its own process so that a double of FeaturesUtil loaded by one test
 * cannot make the "WooCommerce not loaded" test see the class as present.
 */
class WooCompatTest extends WP_UnitTestCase {

	/**
	 * After boot, the declaration is hooked to WooCommerce's init action.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_boot_hooks_the_declaration_to_before_woocommerce_init() {
		Plugin::boot();

		$this->assertNotFalse( has_action( 'before_woocommerce_init', array( Plugin::class, 'declare_woocommerce_compatibility' ) ) );
	}

	/**
	 * Without WooCommerce the call is a no-op: no error, no warning, no class created.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_without_woocommerce_the_declaration_does_nothing() {
		$this->assertFalse( class_exists( FeaturesUtil::class, false ) );

		Plugin::declare_woocommerce_compatibility();

		$this->assertFalse( class_exists( FeaturesUtil::class, false ) );
	}

	/**
	 * With WooCommerce present, both features are declared for this plugin file, as compatible.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_with_woocommerce_both_features_are_declared_compatible() {
		require_once __DIR__ . '/Fixtures/FeaturesUtilDouble.php';

		Plugin::declare_woocommerce_compatibility();

		$this->assertSame(
			array(
				array( 'custom_order_tables', PERFBREAKER_FILE, true ),
				array( 'cart_checkout_blocks', PERFBREAKER_FILE, true ),
			),
			FeaturesUtil::$calls
		);
	}
}
