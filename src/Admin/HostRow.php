<?php
/**
 * The one shape of a host row, shared by the screen, REST and WP-CLI.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;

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

		if ( null !== $protected ) {
			$status = 'never_blocked';
		} elseif ( 'open' !== ( $record['state'] ?? 'closed' ) ) {
			$status = 'watching';
		} else {
			$status = $mode->blocks( $host ) ? 'paused' : 'would_pause';
		}

		return array(
			'host'          => $host,
			'status'        => $status,
			'protected'     => $protected,
			'failures'      => count( (array) ( $record['failures'] ?? array() ) ),
			'last_error'    => (string) ( $record['last_error'] ?? '' ),
			'last_error_at' => (int) ( $record['last_error_at'] ?? 0 ),
			'next_trial_at' => (int) ( $record['next_trial_at'] ?? 0 ),
			'plugin'        => (string) ( $record['plugin'] ?? '' ),
		);
	}
}
