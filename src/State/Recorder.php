<?php
/**
 * Applies one classified result to a host's record and runs the trip and recovery rules.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\State;

use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\Classifier;

/**
 * The one state machine, the same in every mode: only the Gate asks the mode whether an open
 * host is blocked (SPEC F2, F3, F4, §9 component 8).
 */
final class Recorder {

	const DEFAULTS = array(
		'failures'        => 5,
		'window'          => 60,
		'pause'           => 300,
		'max_pause'       => 3600,
		'trial_timeout'   => 3,
		'lowered_timeout' => Mode::TIMEOUT_DEFAULT,
		'lower_after'     => 2,
	);

	/**
	 * The host store.
	 *
	 * @var Store
	 */
	private $store;

	/**
	 * Returns the current Unix time.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Thresholds, read once per request.
	 *
	 * @var array<string, int>|null
	 */
	private $thresholds = null;

	/**
	 * Constructor.
	 *
	 * @param Store         $store The host store.
	 * @param callable|null $now     Returns the current Unix time; defaults to time().
	 */
	public function __construct( Store $store, ?callable $now = null ) {
		$this->store = $store;
		$this->now   = $now ?? 'time';
	}

	/**
	 * Applies one classified result to a host.
	 *
	 * @param string               $host     Normalised host name.
	 * @param array<string, mixed> $result The Classifier's { outcome, reason, error }.
	 * @param bool                 $trial   True when the call was the trial of an open host.
	 */
	public function record( string $host, array $result, bool $trial = false ): void {
		$outcome = $result['outcome'] ?? Classifier::OUTCOME_IGNORE;
		$record  = $this->store->get( $host );

		if ( Classifier::OUTCOME_SUCCESS === $outcome ) {
			$this->succeed( $host, $record );
		} elseif ( Classifier::OUTCOME_FAILURE === $outcome ) {
			$this->fail( $host, $record, (string) ( $result['error'] ?? '' ), $trial );
		}
	}

	/**
	 * The thresholds, filtered, cast and clamped.
	 *
	 * @return array<string, int> Keys: failures, window, pause, max_pause, trial_timeout, lowered_timeout, lower_after.
	 */
	public function thresholds(): array {
		if ( null === $this->thresholds ) {
			// The F13 limit defaults to the saved setting; the filter may still change it.
			$defaults = array_merge( self::DEFAULTS, array( 'lowered_timeout' => ( new Mode() )->shortened_timeout() ) );
			$set      = array_merge( $defaults, (array) apply_filters( 'perfbreaker_thresholds', $defaults ) );
			$pause    = $this->clamp( $set['pause'], 60, 3600 );
			$failures = $this->clamp( $set['failures'], 1, 100 );

			$this->thresholds = array(
				'failures'        => $failures,
				'window'          => $this->clamp( $set['window'], 1, 3600 ),
				'pause'           => $pause,
				'max_pause'       => $this->clamp( $set['max_pause'], $pause, 86400 ),
				'trial_timeout'   => $this->clamp( $set['trial_timeout'], 1, 3 ),
				'lowered_timeout' => $this->clamp( $set['lowered_timeout'], Mode::TIMEOUT_MIN, Mode::TIMEOUT_MAX ),
				'lower_after'     => $this->clamp( $set['lower_after'], 1, $failures ),
			);
		}
		return $this->thresholds;
	}

	/**
	 * A success closes an open host and empties a closed host's count.
	 *
	 * @param string               $host     Host name.
	 * @param array<string, mixed> $record Its record.
	 */
	private function succeed( string $host, array $record ): void {
		if ( 'open' === $record['state'] ) {
			$record['state']         = 'closed';
			$record['failures']      = array();
			$record['pause']         = 0;
			$record['opened_at']     = 0;
			$record['next_trial_at'] = 0;
			$this->save( $host, $record, 'closed' );
		} elseif ( ! empty( $record['failures'] ) ) {
			$record['failures'] = array();
			$this->save( $host, $record, null );
		}
	}

	/**
	 * A failure counts toward the trip, lengthens the pause or only updates the last error.
	 *
	 * @param string               $host     Host name.
	 * @param array<string, mixed> $record Its record.
	 * @param string               $error   Raw error text.
	 * @param bool                 $trial   Whether this was a trial call.
	 */
	private function fail( string $host, array $record, string $error, bool $trial ): void {
		$now = $this->time();
		$t   = $this->thresholds();

		$record['last_error']    = Normaliser::scrub( $error );
		$record['last_error_at'] = $now;
		$event                   = null;

		if ( 'open' !== $record['state'] ) {
			$cutoff   = $now - $t['window'];
			$recent   = array_values(
				array_filter( (array) $record['failures'], static fn( $at ) => (int) $at > $cutoff )
			);
			$recent[] = $now;

			$record['failures'] = $recent;
			if ( count( $recent ) >= $t['failures'] ) {
				$record['state']         = 'open';
				$record['failures']      = array();
				$record['pause']         = $t['pause'];
				$record['opened_at']     = $now;
				$record['next_trial_at'] = $now + $t['pause'];
				$event                   = 'tripped';
			}
		} elseif ( $trial ) {
			$record['pause']         = min( max( (int) $record['pause'], $t['pause'] ) * 2, $t['max_pause'] );
			$record['next_trial_at'] = $now + $record['pause'];
			$event                   = 'reopened';
		}

		$this->save( $host, $record, $event );
	}

	/**
	 * Stores the record and announces a change of state.
	 *
	 * @param string               $host     Host name.
	 * @param array<string, mixed> $record The new record.
	 * @param string|null          $event   tripped, reopened, closed or null.
	 */
	private function save( string $host, array $record, ?string $event ): void {
		$record['changed_at'] = $this->time();
		$this->store->put( $host, $record );

		if ( null !== $event ) {
			do_action( 'perfbreaker_transition', $host, $event, $record );
		}
	}

	/**
	 * Casts to int and clamps.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $min     Lowest allowed.
	 * @param int   $max     Highest allowed.
	 */
	private function clamp( $value, int $min, int $max ): int {
		return max( $min, min( $max, (int) $value ) );
	}

	/**
	 * Current Unix time.
	 */
	private function time(): int {
		return (int) ( $this->now )();
	}
}
