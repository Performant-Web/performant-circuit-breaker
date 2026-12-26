<?php
/**
 * Lowers the timeout of a call to a host that has started failing.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Request;

use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\State\Recorder;
use Performant\CircuitBreaker\State\Store;

/**
 * SPEC F13, §9 component 19. Never raises a timeout, never touches a trial, a streamed download or a host
 * that is never blocked. Reads state from the autoloaded host option: no query of its own (§10).
 */
final class TimeoutLimiter {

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
	 * The limit in seconds of each call shortened in this request, keyed by URL.
	 *
	 * @var array<string, int>
	 */
	private $shortened = array();

	/**
	 * Constructor.
	 *
	 * @param Store|null    $store The host store; defaults to the plugin's.
	 * @param callable|null $now   Returns the current Unix time; defaults to time().
	 */
	public function __construct( ?Store $store = null, ?callable $now = null ) {
		$this->store = $store;
		$this->now   = $now ?? 'time';
	}

	/**
	 * Adds the hook: after other plugins' filters, before the Gate's trial cap and the Observer's note_start.
	 */
	public function register(): void {
		add_filter( 'http_request_args', array( $this, 'limit' ), PHP_INT_MAX - 1, 2 );
	}

	/**
	 * Removes the hook.
	 */
	public function unregister(): void {
		remove_filter( 'http_request_args', array( $this, 'limit' ), PHP_INT_MAX - 1 );
	}

	/**
	 * Lowers the timeout when the host has started failing. Returns the args otherwise unchanged.
	 *
	 * @param mixed  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public function limit( $args, $url = '' ) {
		if ( ! is_array( $args ) || ! empty( $args['stream'] ) ) {
			return $args;
		}
		$host = Normaliser::from_url( (string) $url );
		if ( null === $host ) {
			return $args;
		}
		$record = $this->store()->get( $host );
		if ( 'closed' !== $record['state'] || ! $this->failing( $record ) ) {
			return $args;
		}
		if ( ! $this->mode()->shorten_timeout() || ! $this->mode()->blocks( $host ) || $this->policy()->is_protected( $host ) ) {
			return $args;
		}

		$limit   = $this->recorder()->thresholds()['lowered_timeout'];
		$timeout = (float) ( $args['timeout'] ?? 0 );
		if ( $timeout <= $limit ) {
			return $args;
		}

		$args['timeout']                  = $limit;
		$this->shortened[ (string) $url ] = $limit;

		return $args;
	}

	/**
	 * Forgets a finished call and says whether, and to what limit, it was shortened.
	 *
	 * @param string $url Request URL.
	 * @return int|null The limit in seconds, or null when the call was not shortened.
	 */
	public function finish( string $url ): ?int {
		if ( ! isset( $this->shortened[ $url ] ) ) {
			return null;
		}
		$limit = $this->shortened[ $url ];
		unset( $this->shortened[ $url ] );

		return $limit;
	}

	/**
	 * Whether the record holds at least `lower_after` failures inside the window.
	 *
	 * @param array<string, mixed> $record The host's record.
	 */
	private function failing( array $record ): bool {
		if ( empty( $record['failures'] ) ) {
			return false;
		}
		$t      = $this->recorder()->thresholds();
		$cutoff = (int) ( $this->now )() - $t['window'];
		$recent = array_filter( (array) $record['failures'], static fn( $at ) => (int) $at > $cutoff );

		return count( $recent ) >= $t['lower_after'];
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
}
