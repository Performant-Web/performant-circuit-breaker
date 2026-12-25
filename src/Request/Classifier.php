<?php
/**
 * Decides whether one finished outside call counts as a failure, a success or is ignored.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Request;

use WP_Error;

/**
 * A pure function: no WordPress state, no counting (SPEC §9 component 3, §6 rule 10).
 */
final class Classifier {

	const OUTCOME_FAILURE = 'failure';
	const OUTCOME_SUCCESS = 'success';
	const OUTCOME_IGNORE  = 'ignore';

	/**
	 * Statuses that mean the host did not answer properly. Every other 5xx and every 4xx means it did.
	 */
	const FAILING_STATUSES = array( 502, 503, 504 );

	/**
	 * Transport reason for each cURL error number. Any other number is plain "transport".
	 */
	const CURL_REASONS = array(
		28 => 'timeout',
		6  => 'dns',
		7  => 'connect',
		35 => 'tls',
		51 => 'tls',
		58 => 'tls',
		60 => 'tls',
		77 => 'tls',
		83 => 'tls',
	);

	/**
	 * Classifies one finished call.
	 *
	 * @param array<string, mixed>|WP_Error $response The result of the call: a response array or an error.
	 * @param float                         $elapsed  Seconds the call took.
	 * @param float                         $timeout  The call's own timeout in seconds; 0 disables the slow check.
	 * @return array{outcome: string, reason: string, error: string}
	 */
	public static function classify( $response, float $elapsed, float $timeout ): array {
		if ( $response instanceof WP_Error ) {
			return self::classify_error( $response );
		}

		return self::classify_answer( $response, $elapsed, $timeout );
	}

	/**
	 * A call that returned an error. Only transport errors mean the host was tried.
	 *
	 * @param WP_Error $error The error from the call.
	 * @return array{outcome: string, reason: string, error: string}
	 */
	private static function classify_error( WP_Error $error ): array {
		$message = $error->get_error_message();
		if ( 'http_request_failed' !== $error->get_error_code() ) {
			return self::result( self::OUTCOME_IGNORE, (string) $error->get_error_code(), $message );
		}

		return self::result( self::OUTCOME_FAILURE, self::transport_reason( $message ), $message );
	}

	/**
	 * A call that got an answer, so the status and the time decide.
	 *
	 * @param mixed $response The response array as wp_remote_request() returns it.
	 * @param float $elapsed  Seconds the call took.
	 * @param float $timeout  The call's own timeout; 0 disables the slow check.
	 * @return array{outcome: string, reason: string, error: string}
	 */
	private static function classify_answer( $response, float $elapsed, float $timeout ): array {
		$code = is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;

		if ( in_array( $code, self::FAILING_STATUSES, true ) ) {
			return self::result( self::OUTCOME_FAILURE, "http_$code", "HTTP $code" );
		}

		// SPEC §6 rule 10: a reachable host that answers 4xx or another 5xx is never counted as failed,
		// even when it was slow.
		if ( $code < 100 || $code >= 400 ) {
			return self::result( self::OUTCOME_IGNORE, $code > 0 ? "http_$code" : 'no_status', '' );
		}

		if ( $timeout > 0 && $elapsed > $timeout ) {
			return self::result( self::OUTCOME_FAILURE, 'slow', sprintf( 'Answered after %d seconds', (int) round( $elapsed ) ) );
		}

		return self::result( self::OUTCOME_SUCCESS, 'ok', '' );
	}

	/**
	 * Names the transport failure from the cURL error number in the message.
	 *
	 * @param string $message The error message, e.g. "cURL error 28: Operation timed out".
	 * @return string timeout, dns, connect, tls or transport.
	 */
	private static function transport_reason( string $message ): string {
		if ( preg_match( '/cURL error (\d+)/', $message, $matches ) ) {
			return self::CURL_REASONS[ (int) $matches[1] ] ?? 'transport';
		}

		return false !== stripos( $message, 'timed out' ) ? 'timeout' : 'transport';
	}

	/**
	 * Builds the array classify() returns.
	 *
	 * @param string $outcome One of the OUTCOME_ constants.
	 * @param string $reason  Why, in a short word.
	 * @param string $error   Raw error text; the Recorder scrubs it before storing.
	 * @return array{outcome: string, reason: string, error: string}
	 */
	private static function result( string $outcome, string $reason, string $error ): array {
		return array(
			'outcome' => $outcome,
			'reason'  => $reason,
			'error'   => $error,
		);
	}
}
