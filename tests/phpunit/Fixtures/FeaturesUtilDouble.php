<?php
/**
 * Test double for WooCommerce's FeaturesUtil. Loaded only by WooCompatTest, in its own process.
 *
 * @package Performant\CircuitBreaker
 */

namespace Automattic\WooCommerce\Utilities; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Must match WooCommerce's class name.

/**
 * Records declare_compatibility() calls instead of changing WooCommerce.
 */
class FeaturesUtil {

	/**
	 * Each call as array( feature_id, plugin_file, positive_compatibility ).
	 *
	 * @var array<int, array{0: string, 1: string, 2: bool}>
	 */
	public static array $calls = array();

	/**
	 * Records the declaration.
	 *
	 * @param string $feature_id             WooCommerce feature key.
	 * @param string $plugin_file            Main plugin file.
	 * @param bool   $positive_compatibility Whether the plugin is compatible.
	 */
	public static function declare_compatibility( string $feature_id, string $plugin_file, bool $positive_compatibility = true ): void {
		self::$calls[] = array( $feature_id, $plugin_file, $positive_compatibility );
	}
}
