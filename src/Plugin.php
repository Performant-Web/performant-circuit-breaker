<?php
/**
 * Plugin entry point.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Performant\CircuitBreaker\Log\Requests;
use Performant\CircuitBreaker\Log\Trips;
use Performant\CircuitBreaker\Request\Gate;
use Performant\CircuitBreaker\Request\Observer;
use Performant\CircuitBreaker\Request\TimeoutLimiter;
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
	 * The timeout limiter.
	 *
	 * @var TimeoutLimiter|null
	 */
	private static ?TimeoutLimiter $limiter = null;

	/**
	 * The trip log.
	 *
	 * @var Trips|null
	 */
	private static ?Trips $trips = null;

	/**
	 * The request log.
	 *
	 * @var Requests|null
	 */
	private static ?Requests $requests = null;

	/**
	 * The request log.
	 */
	public static function requests(): Requests {
		if ( null === self::$requests ) {
			self::$requests = new Requests();
		}
		return self::$requests;
	}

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
	 * The timeout limiter.
	 */
	public static function limiter(): TimeoutLimiter {
		if ( null === self::$limiter ) {
			self::$limiter = new TimeoutLimiter();
		}
		return self::$limiter;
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
	 * Declares HPOS and block checkout compatible with WooCommerce (SPEC §11).
	 *
	 * Only runs when WooCommerce is loaded. The plugin reads no order data, so both are safe to declare.
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			FeaturesUtil::declare_compatibility( $feature, PERFBREAKER_FILE, true );
		}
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
		self::limiter()->register();
		self::observer()->register();
		Lifecycle::register();
		Admin\PrivacyText::register();
		add_action( 'rest_api_init', array( new Rest\Routes(), 'register' ) );
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );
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
