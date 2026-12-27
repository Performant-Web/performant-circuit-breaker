<?php
/**
 * The one shape of a host row, shared by the screen, REST and WP-CLI.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\State\Recorder;

/**
 * SPEC F1, F2, F3, F6, F10. One `status` carries the four labels: never_blocked wins, since such a host is never blocked.
 */
final class HostRow {

	/**
	 * Builds the row for a host.
	 *
	 * @param string               $host   Normalised host.
	 * @param array<string, mixed> $record Its stored record.
	 * @param NeverBlock|null      $policy The never-block policy; a new one when null.
	 * @param Mode|null            $mode   The mode; a new one when null.
	 * @return array<string, mixed>
	 */
	public static function from_record( string $host, array $record, ?NeverBlock $policy = null, ?Mode $mode = null ): array {
		$policy    = $policy ?? new NeverBlock();
		$mode      = $mode ?? new Mode();
		$protected = $policy->reason( $host );
		$failing   = self::failing( $record );

		if ( null !== $protected ) {
			$status = 'never_blocked';
		} elseif ( 'open' !== ( $record['state'] ?? 'closed' ) ) {
			$status = 'watching';
			// Only mode chosen predicts a pause for a host not chosen; mode off changes nothing (SPEC §12).
			if ( $failing && 'chosen' === $mode->current() && ! $mode->blocks( $host ) && $mode->shorten_timeout() ) {
				$status = 'would_pause';
			}
		} else {
			$status = $mode->blocks( $host ) ? 'paused' : 'would_pause';
		}

		return array(
			'host'          => $host,
			'status'        => $status,
			'protected'     => $protected,
			'shortened'     => null === $protected && 'closed' === ( $record['state'] ?? 'closed' )
				&& $failing && $mode->shorten_timeout() && $mode->blocks( $host ),
			'failures'      => count( (array) ( $record['failures'] ?? array() ) ),
			'last_error'    => (string) ( $record['last_error'] ?? '' ),
			'last_error_at' => (int) ( $record['last_error_at'] ?? 0 ),
			'next_trial_at' => (int) ( $record['next_trial_at'] ?? 0 ),
			'plugin'        => (string) ( $record['plugin'] ?? '' ),
		);
	}

	/**
	 * Whether the record holds at least `lower_after` failures inside the window (the TimeoutLimiter's rule, read without a call).
	 *
	 * @param array<string, mixed> $record The stored record.
	 */
	private static function failing( array $record ): bool {
		if ( empty( $record['failures'] ) ) {
			return false;
		}
		$t      = ( new Recorder( Plugin::store() ) )->thresholds();
		$cutoff = time() - $t['window'];
		$recent = array_filter( (array) $record['failures'], static fn( $at ) => (int) $at > $cutoff );

		return count( $recent ) >= $t['lower_after'];
	}
}
