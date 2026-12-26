<?php
/**
 * "Try now": one call to a host the site already calls, started by the owner.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Request;

use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\State\Recorder;
use Performant\CircuitBreaker\State\Store;
use WP_Error;

/**
 * SPEC F5, §13. A HEAD to the host's root over HTTPS; the Classifier decides the result.
 */
final class Probe {

	/**
	 * The host store; the plugin's own when null.
	 *
	 * @var Store|null
	 */
	private $store;

	/**
	 * The gate; the plugin's own when null.
	 *
	 * @var Gate|null
	 */
	private $gate;

	/**
	 * Constructor.
	 *
	 * @param Store|null $store The host store.
	 * @param Gate|null  $gate  The gate.
	 */
	public function __construct( ?Store $store = null, ?Gate $gate = null ) {
		$this->store = $store;
		$this->gate  = $gate;
	}

	/**
	 * The answer while a trial holds the host's lock; shared with Reset.
	 *
	 * @return WP_Error 409.
	 */
	public static function trial_running(): WP_Error {
		return new WP_Error(
			'perfbreaker_trial_running',
			__( 'A trial call to this host is already under way.', 'performant-circuit-breaker' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Makes one call to the host.
	 *
	 * @param string $host Normalised host with a record.
	 * @return array{outcome: string, reason: string}|WP_Error WP_Error 409 when a trial is already running.
	 */
	public function try_now( string $host ) {
		$store = $this->store ?? Plugin::store();
		$gate  = $this->gate ?? Plugin::gate();

		if ( ! $store->acquire_lock( $host ) ) {
			return self::trial_running();
		}

		$url     = 'https://' . $host . '/';
		$timeout = (float) ( new Recorder( $store ) )->thresholds()['trial_timeout'];
		$record  = $store->get( $host );
		if ( 'open' === $record['state'] ) {
			// Same trail as Gate::decide_trial(): tripped, trial, then closed or reopened (F11).
			$gate->mark_trial( $url );
			do_action( 'perfbreaker_transition', $host, 'trial', $record );
		}

		$start    = microtime( true );
		$response = wp_remote_head(
			$url,
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
			)
		);
		$result   = Classifier::classify( $response, microtime( true ) - $start, $timeout );

		// The Observer normally ends a trial; this covers a call answered before it ran.
		$gate->finish( $url );
		$store->release_lock( $host );

		return array(
			'outcome' => (string) $result['outcome'],
			'reason'  => (string) $result['reason'],
		);
	}
}
