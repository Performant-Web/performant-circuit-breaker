<?php
/**
 * Plugin entry point.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker;

use Performant\CircuitBreaker\Log\Trips;
use Performant\CircuitBreaker\Request\Gate;
use Performant\CircuitBreaker\Request\Observer;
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
	 * The request observer.
	 *
	 * @var Observer|null
	 */
	private static ?Observer $observer = null;

	/**
	 * The request gate.
	 *
	 * @var Gate|null
	 */
	private static ?Gate $gate = null;

	/**
	 * The trip log.
	 *
	 * @var Trips|null
	 */
	private static ?Trips $trips = null;

	/**
	 * The trip log.
	 */
	public static function trips(): Trips {
		if ( null === self::$trips ) {
			self::$trips = new Trips();
		}
		return self::$trips;
	}

	/**
	 * The request gate.
	 */
	public static function gate(): Gate {
		if ( null === self::$gate ) {
			self::$gate = new Gate();
		}
		return self::$gate;
	}

	/**
	 * The request observer.
	 */
	public static function observer(): Observer {
		if ( null === self::$observer ) {
			self::$observer = new Observer();
		}
		return self::$observer;
	}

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
		self::trips()->register();
		self::gate()->register();
		self::observer()->register();
		Lifecycle::register();
		Admin\PrivacyText::register();
		add_action( 'rest_api_init', array( new Rest\Routes(), 'register' ) );
		if ( is_admin() ) {
			( new Admin\HostsScreen() )->register();
			( new Admin\Diagnostics() )->register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'circuit-breaker', Cli\Command::class );
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfbreaker_loaded' );
	}
}
