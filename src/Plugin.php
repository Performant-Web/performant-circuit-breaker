<?php
/**
 * Plugin entry point.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker;

use Performant\CircuitBreaker\State\Store;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * The state store, shared by the components.
	 *
	 * @var Store|null
	 */
	private static ?Store $store = null;

	/**
	 * The state store.
	 */
	public static function store(): Store {
		if ( null === self::$store ) {
			self::$store = new Store();
		}
		return self::$store;
	}

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'shutdown', array( self::store(), 'persist' ) );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfbreaker_loaded' );
	}
}
