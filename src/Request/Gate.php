<?php
/**
 * Decides, for every call through the WordPress HTTP API, whether it passes, is blocked or is the trial.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Request;

use Performant\CircuitBreaker\Caller\Resolver;
use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Log\Requests;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\Policy\PluginRules;
use Performant\CircuitBreaker\State\Recorder;
use Performant\CircuitBreaker\State\Store;
use WP_Error;

/**
 * SPEC F2, F3, F4, F6, §9 component 1. A closed host costs no query beyond reading the host option
 * (already loaded for the Observer); the mode and the never-block lists are read only for an open host.
 */
final class Gate {

	/**
	 * The host store; the plugin's own when null.
	 *
	 * @var Store|null
	 */
	private $store;

	/**
	 * Returns the current Unix time.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * The request log; the plugin's own when null.
	 *
	 * @var Requests|null
	 */
	private $requests;

	/**
	 * Built on first need.
	 *
	 * @var Mode|null
	 */
	private $mode = null;

	/**
	 * Built on first need.
	 *
	 * @var NeverBlock|null
	 */
	private $policy = null;

	/**
	 * Built on first need.
	 *
	 * @var Recorder|null
	 */
	private $recorder = null;

	/**
	 * Built on first need.
	 *
	 * @var PluginRules|null
	 */
	private $rules = null;

	/**
	 * Names the calling plugin; Resolver::current() when null. A test seam.
	 *
	 * @var callable|null
	 */
	private $caller;

	/**
	 * Hosts whose trial is under way in this request, keyed by URL.
	 *
	 * @var array<string, string>
	 */
	private $trials = array();

	/**
	 * Trial URLs whose one admitted call has already gone out, so a second call in the same window is blocked.
	 *
	 * @var array<string, true>
	 */
	private $admitted = array();

	/**
	 * Constructor.
	 *
	 * @param Store|null    $store The host store; defaults to the plugin's.
	 * @param callable|null $now   Returns the current Unix time; defaults to time().
	 * @param Requests|null $requests The request log; defaults to the plugin's.
	 * @param callable|null $caller   Returns the calling plugin's folder; defaults to Resolver::current().
	 */
	public function __construct( ?Store $store = null, ?callable $now = null, ?Requests $requests = null, ?callable $caller = null ) {
		$this->store    = $store;
		$this->now      = $now ?? 'time';
		$this->requests = $requests;
		$this->caller   = $caller;
	}

	/**
	 * Adds the two hooks. Call before the Observer's, so at equal priority the Gate runs first.
	 */
	public function register(): void {
		add_filter( 'http_request_args', array( $this, 'decide_trial' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_http_request', array( $this, 'gate' ), 1, 3 );
	}

	/**
	 * Removes the two hooks.
	 */
	public function unregister(): void {
		remove_filter( 'http_request_args', array( $this, 'decide_trial' ), PHP_INT_MAX );
		remove_filter( 'pre_http_request', array( $this, 'gate' ), 1 );
	}

	/**
	 * Makes a due call the one trial: takes the lock and caps the timeout. The only place the timeout can change.
	 *
	 * @param mixed  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public function decide_trial( $args, $url = '' ) {
		$found = $this->blocked_host( (string) $url );
		if ( null === $found || ! is_array( $args ) || $this->time() < (int) $found[1]['next_trial_at'] ) {
			return $args;
		}
		list( $host, $record ) = $found;
		if ( ! $this->store()->acquire_lock( $host ) ) {
			return $args;
		}

		$this->trials[ (string) $url ] = $host;
		$cap                           = (float) $this->recorder()->thresholds()['trial_timeout'];
		$timeout                       = (float) ( $args['timeout'] ?? 0 );
		$args['timeout']               = $timeout > 0 ? min( $timeout, $cap ) : $cap;

		do_action( 'perfbreaker_transition', $host, 'trial', $record );

		return $args;
	}

	/**
	 * Marks a URL as the trial of its open host, so it passes and the Observer ends the trial.
	 * The caller holds the host's lock.
	 *
	 * @param string $url Request URL.
	 */
	public function mark_trial( string $url ): void {
		$host = Normaliser::from_url( $url );
		if ( null !== $host ) {
			$this->trials[ $url ] = $host;
		}
	}

	/**
	 * Lets a call through (false) or answers it with the block error.
	 *
	 * @param mixed  $pre  Answer so far; false when none.
	 * @param mixed  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public function gate( $pre, $args = array(), $url = '' ) {
		if ( false !== $pre ) {
			$this->finish( (string) $url );
			return $pre;
		}
		if ( isset( $this->trials[ (string) $url ] ) && ! isset( $this->admitted[ (string) $url ] ) ) {
			$this->admitted[ (string) $url ] = true;
			return false;
		}
		$found = $this->blocked_host( (string) $url );
		if ( null === $found ) {
			return false;
		}

		( $this->requests ?? Plugin::requests() )->add( $found[0], $found[2] ?? (string) $found[1]['plugin'], null, 'blocked' );

		return $this->error( $found[0], $found[1], $found[2] );
	}

	/**
	 * Ends the trial of a URL, if it was one.
	 *
	 * @param string $url Request URL.
	 * @return bool Whether the call was a trial.
	 */
	public function finish( string $url ): bool {
		if ( ! isset( $this->trials[ $url ] ) ) {
			return false;
		}
		$this->store()->release_lock( $this->trials[ $url ] );
		unset( $this->trials[ $url ], $this->admitted[ $url ] );

		return true;
	}

	/**
	 * The host and record when the URL's host is open and would be blocked; null when the call passes.
	 * The third item is the plugin whose `pause` rule blocked the call, or null when the mode did (SPEC §9 component 20).
	 *
	 * @param string $url Request URL.
	 * @return array{0: string, 1: array<string, mixed>, 2: string|null}|null
	 */
	private function blocked_host( string $url ): ?array {
		$host = Normaliser::from_url( $url );
		if ( null === $host || $this->policy()->is_own_site( $host ) ) {
			return null;
		}
		$record = $this->store()->get( $host );
		if ( 'open' !== $record['state'] ) {
			return null;
		}
		if ( $this->policy()->is_protected( $host ) ) {
			return null;
		}

		$rule = $this->rules()->has_any() ? $this->rules()->rule_for( $this->caller_name() ) : 'none';
		if ( 'never' === $rule ) {
			return null;
		}
		if ( 'pause' === $rule ) {
			return 'off' === $this->mode()->current() ? null : array( $host, $record, $this->caller_name() );
		}

		return $this->mode()->blocks( $host ) ? array( $host, $record, null ) : null;
	}

	/**
	 * The error for a blocked call, made without a network call.
	 *
	 * @param string               $host   Host name.
	 * @param array<string, mixed> $record Its record.
	 * @param string|null          $plugin The plugin whose rule blocked the call; null for a block by mode.
	 */
	private function error( string $host, array $record, ?string $plugin = null ): WP_Error {
		$due  = (int) $record['next_trial_at'];
		$now  = $this->time();
		$data = array(
			'host'          => $host,
			'next_trial_at' => $due,
		);
		if ( null !== $plugin ) {
			$data['plugin'] = $plugin;
		}

		return new WP_Error( 'perfbreaker_open', $this->message( $host, $due - $now, $plugin ), $data );
	}

	/**
	 * The words of the block error.
	 *
	 * @param string      $host    Host name.
	 * @param int         $seconds Seconds to the next trial; zero or less when due.
	 * @param string|null $plugin  The plugin whose rule blocked the call, or null.
	 */
	private function message( string $host, int $seconds, ?string $plugin ): string {
		if ( null !== $plugin ) {
			if ( $seconds <= 0 ) {
				return sprintf(
					/* translators: 1: plugin folder name, 2: host name. */
					__( 'Performant Circuit Breaker paused %1$s\'s calls to %2$s after repeated failures. A trial call is under way now.', 'performant-circuit-breaker' ),
					$plugin,
					$host
				);
			}
			$minutes = max( 1, (int) ceil( $seconds / 60 ) );
			return sprintf(
				/* translators: 1: plugin folder name, 2: host name, 3: minutes to the next trial. */
				_n(
					'Performant Circuit Breaker paused %1$s\'s calls to %2$s after repeated failures. The next trial is in %3$d minute.',
					'Performant Circuit Breaker paused %1$s\'s calls to %2$s after repeated failures. The next trial is in %3$d minutes.',
					$minutes,
					'performant-circuit-breaker'
				),
				$plugin,
				$host,
				$minutes
			);
		}
		if ( $seconds <= 0 ) {
			return sprintf(
				/* translators: %s: host name. */
				__( 'Performant Circuit Breaker paused calls to %s after repeated failures. A trial call is under way now.', 'performant-circuit-breaker' ),
				$host
			);
		}
		$minutes = max( 1, (int) ceil( $seconds / 60 ) );

		return sprintf(
			/* translators: 1: host name, 2: minutes to the next trial. */
			_n(
				'Performant Circuit Breaker paused calls to %1$s after repeated failures. The next trial is in %2$d minute.',
				'Performant Circuit Breaker paused calls to %1$s after repeated failures. The next trial is in %2$d minutes.',
				$minutes,
				'performant-circuit-breaker'
			),
			$host,
			$minutes
		);
	}

	/**
	 * The calling plugin's folder; '' when unknown. Walks the stack, so ask only for an open host with rules set.
	 */
	private function caller_name(): string {
		return (string) ( $this->caller ? ( $this->caller )() : Resolver::current() );
	}

	/**
	 * The plugin rules, built on first use.
	 */
	private function rules(): PluginRules {
		if ( null === $this->rules ) {
			$this->rules = new PluginRules();
		}
		return $this->rules;
	}

	/**
	 * The host store.
	 */
	private function store(): Store {
		return $this->store ?? Plugin::store();
	}

	/**
	 * The mode, built on first use.
	 */
	private function mode(): Mode {
		if ( null === $this->mode ) {
			$this->mode = new Mode();
		}
		return $this->mode;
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

	/**
	 * The recorder, used for the thresholds only.
	 */
	private function recorder(): Recorder {
		if ( null === $this->recorder ) {
			$this->recorder = new Recorder( $this->store(), $this->now );
		}
		return $this->recorder;
	}

	/**
	 * Current Unix time.
	 */
	private function time(): int {
		return (int) ( $this->now )();
	}
}
