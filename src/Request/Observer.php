<?php
/**
 * Watches every finished call made through the WordPress HTTP API.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Request;

use Performant\CircuitBreaker\Caller\Resolver;
use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Log\Requests;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\State\Recorder;
use Performant\CircuitBreaker\State\Store;

/**
 * Times, classifies and records each call (SPEC F1, §9 component 2). It blocks nothing. Adding the
 * hooks is all it does until a call finishes: the collaborators are built on the first one (F8, §10).
 */
final class Observer {

	/**
	 * Starts and timeouts of calls in flight, per URL, newest last.
	 *
	 * @var array<string, array<int, array{0: float, 1: float}>>
	 */
	private $pending = array();

	/**
	 * The host store; the plugin's own when null.
	 *
	 * @var Store|null
	 */
	private $store;

	/**
	 * Applies results; built on the first call.
	 *
	 * @var Recorder|null
	 */
	private $recorder = null;

	/**
	 * The never-block policy; built on the first call.
	 *
	 * @var NeverBlock|null
	 */
	private $policy = null;

	/**
	 * The gate that knows which call was a trial; the plugin's own when null.
	 *
	 * @var Gate|null
	 */
	private $gate;

	/**
	 * The limiter that knows which call had its timeout shortened; the plugin's own when null.
	 *
	 * @var TimeoutLimiter|null
	 */
	private $limiter;

	/**
	 * Returns the current Unix time.
	 *
	 * @var callable|null
	 */
	private $now;

	/**
	 * The request log; the plugin's own when null.
	 *
	 * @var Requests|null
	 */
	private $requests;

	/**
	 * Constructor.
	 *
	 * @param Store|null          $store    The host store; defaults to the plugin's.
	 * @param Gate|null           $gate     The gate; defaults to the plugin's.
	 * @param callable|null       $now      Returns the current Unix time; defaults to time().
	 * @param Requests|null       $requests The request log; defaults to the plugin's.
	 * @param TimeoutLimiter|null $limiter  The timeout limiter; defaults to the plugin's.
	 */
	public function __construct( ?Store $store = null, ?Gate $gate = null, ?callable $now = null, ?Requests $requests = null, ?TimeoutLimiter $limiter = null ) {
		$this->limiter  = $limiter;
		$this->store    = $store;
		$this->gate     = $gate;
		$this->now      = $now;
		$this->requests = $requests;
	}

	/**
	 * Adds the two hooks.
	 */
	public function register(): void {
		add_filter( 'http_request_args', array( $this, 'note_start' ), PHP_INT_MAX, 2 );
		add_action( 'http_api_debug', array( $this, 'observe' ), 10, 5 );
	}

	/**
	 * Removes the two hooks.
	 */
	public function unregister(): void {
		remove_filter( 'http_request_args', array( $this, 'note_start' ), PHP_INT_MAX );
		remove_action( 'http_api_debug', array( $this, 'observe' ), 10 );
	}

	/**
	 * Notes when a call starts and its final timeout. Returns the args unchanged.
	 *
	 * @param mixed  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public function note_start( $args, $url = '' ) {
		$timeout                          = is_array( $args ) ? (float) ( $args['timeout'] ?? 0 ) : 0.0;
		$this->pending[ (string) $url ][] = array( microtime( true ), $timeout );

		return $args;
	}

	/**
	 * Records one finished call.
	 *
	 * @param mixed  $response WP_Error or response array.
	 * @param string $context  Only 'response' is a finished call.
	 * @param string $class_name Transport class; unused.
	 * @param mixed  $args     The call's args.
	 * @param string $url      The first URL of the call.
	 */
	public function observe( $response, $context = '', $class_name = '', $args = array(), $url = '' ): void {
		if ( 'response' !== $context ) {
			return;
		}

		list( $start, $timeout ) = $this->take( (string) $url, $args );
		$trial                   = ( $this->gate ?? Plugin::gate() )->finish( (string) $url );
		$limit                   = ( $this->limiter ?? Plugin::limiter() )->finish( (string) $url );
		$host                    = Normaliser::from_url( (string) $url );
		if ( null === $host || $this->policy()->is_own_site( $host ) ) {
			return;
		}

		$elapsed = null === $start ? 0.0 : microtime( true ) - $start;
		$result  = Classifier::classify( $response, $elapsed, $timeout );
		$text    = $this->result_text( $response, $result );
		if ( null !== $limit && 'timeout' === $result['reason'] && Classifier::OUTCOME_FAILURE === $result['outcome'] ) {
			$result['error'] .= sprintf( ' (shortened timeout: %d s)', $limit );
			$text             = 'timeout_shortened';
		}

		$store = $this->store();
		$known = isset( $store->all()[ $host ] );

		// A reachable host is listed even when nothing is counted (F1), so the screen can show it.
		if ( ! $known ) {
			$store->put( $host, Store::fresh_record() );
		}
		$this->recorder()->record( $host, $result, $trial );

		// Walking the stack costs time, so only a failure or a host seen for the first time pays it (SPEC §10).
		if ( ! $known || Classifier::OUTCOME_FAILURE === $result['outcome'] ) {
			$this->note_caller( $host );
		}

		$duration_ms = (int) round( $elapsed * 1000 );
		( $this->requests ?? Plugin::requests() )->add( $host, (string) $store->get( $host )['plugin'], $duration_ms, $text );
	}

	/**
	 * The result column: the status code, or the failure reason for an error.
	 *
	 * @param mixed                $response The call's response.
	 * @param array<string,string> $result   The classification.
	 */
	private function result_text( $response, array $result ): string {
		if ( is_array( $response ) ) {
			return (string) (int) ( $response['response']['code'] ?? 0 );
		}
		return (string) $result['reason'];
	}

	/**
	 * Stores the calling plugin's folder on the host's record. Unknown callers never wipe a known one.
	 *
	 * @param string $host Normalised host name.
	 */
	private function note_caller( string $host ): void {
		$plugin = Resolver::current();
		if ( '' === $plugin ) {
			return;
		}

		$store  = $this->store();
		$record = $store->get( $host );
		if ( $plugin === $record['plugin'] ) {
			return;
		}

		$record['plugin'] = $plugin;
		$store->put( $host, $record );
	}

	/**
	 * Takes the newest start noted for the URL.
	 *
	 * @param string $url  The URL.
	 * @param mixed  $args The call's args, for the timeout when no start was noted.
	 * @return array{0: float|null, 1: float}
	 */
	private function take( string $url, $args ): array {
		if ( ! empty( $this->pending[ $url ] ) ) {
			$noted = array_pop( $this->pending[ $url ] );
			if ( empty( $this->pending[ $url ] ) ) {
				unset( $this->pending[ $url ] );
			}
			return array( $noted[0], $noted[1] );
		}

		return array( null, is_array( $args ) ? (float) ( $args['timeout'] ?? 0 ) : 0.0 );
	}

	/**
	 * The host store.
	 */
	private function store(): Store {
		return $this->store ?? Plugin::store();
	}

	/**
	 * The recorder, built on first use.
	 */
	private function recorder(): Recorder {
		if ( null === $this->recorder ) {
			$this->recorder = new Recorder( $this->store(), $this->now );
		}
		return $this->recorder;
	}

	/**
	 * The never-block policy, built on first use.
	 */
	private function policy(): NeverBlock {
		if ( null === $this->policy ) {
			$this->policy = new NeverBlock();
		}
		return $this->policy;
	}
}
