<?php
/**
 * Covers Request\Classifier: which finished calls count as failures, successes or are ignored (SPEC §6, §9, §12).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests;

use Performant\CircuitBreaker\Request\Classifier;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Classifier::classify().
 */
class ClassifierTest extends WP_UnitTestCase {

	/**
	 * Builds a response array as wp_remote_request() returns it, with the given status.
	 *
	 * @param int $code HTTP status.
	 * @return array<string, mixed>
	 */
	private function response( int $code ): array {
		return array(
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
		);
	}

	/**
	 * Statuses where the host answered, so they are ignored.
	 *
	 * @return array<string, array{int}>
	 */
	public function provider_ignored_statuses(): array {
		return array(
			'404 not found'    => array( 404 ),
			'401 unauthorised' => array( 401 ),
			'403 forbidden'    => array( 403 ),
			'429 rate limited' => array( 429 ),
			'500 server error' => array( 500 ),
		);
	}

	/**
	 * Each ignored status is neither a failure nor a success.
	 *
	 * @dataProvider provider_ignored_statuses
	 *
	 * @param int $code HTTP status.
	 */
	public function test_4xx_and_other_5xx_answers_are_ignored( int $code ) {
		$result = Classifier::classify( $this->response( $code ), 0.1, 5.0 );

		$this->assertSame( 'ignore', $result['outcome'] );
	}

	/**
	 * Statuses that mean the host did not answer properly.
	 *
	 * @return array<string, array{int}>
	 */
	public function provider_failing_statuses(): array {
		return array(
			'502 bad gateway'     => array( 502 ),
			'503 unavailable'     => array( 503 ),
			'504 gateway timeout' => array( 504 ),
		);
	}

	/**
	 * Each failing status counts as a failure with its own reason.
	 *
	 * @dataProvider provider_failing_statuses
	 *
	 * @param int $code HTTP status.
	 */
	public function test_502_503_and_504_answers_are_failures( int $code ) {
		$result = Classifier::classify( $this->response( $code ), 0.1, 5.0 );

		$this->assertSame( 'failure', $result['outcome'] );
		$this->assertSame( "http_$code", $result['reason'] );
		$this->assertSame( "HTTP $code", $result['error'] );
	}

	/**
	 * Statuses that are answers within the timeout.
	 *
	 * @return array<string, array{int}>
	 */
	public function provider_successful_statuses(): array {
		return array(
			'200 ok'    => array( 200 ),
			'301 moved' => array( 301 ),
		);
	}

	/**
	 * A quick answer with a success status is a success.
	 *
	 * @dataProvider provider_successful_statuses
	 *
	 * @param int $code HTTP status.
	 */
	public function test_answers_within_the_timeout_are_successes( int $code ) {
		$result = Classifier::classify( $this->response( $code ), 0.2, 5.0 );

		$this->assertSame( 'success', $result['outcome'] );
	}

	public function test_a_200_answer_after_the_timeout_is_a_slow_failure() {
		$result = Classifier::classify( $this->response( 200 ), 6.0, 5.0 );

		$this->assertSame( 'failure', $result['outcome'] );
		$this->assertSame( 'slow', $result['reason'] );
		$this->assertSame( 'Answered after 6 seconds', $result['error'] );
	}

	public function test_a_zero_timeout_disables_the_slow_check() {
		$result = Classifier::classify( $this->response( 200 ), 100.0, 0.0 );

		$this->assertSame( 'success', $result['outcome'] );
	}

	public function test_a_slow_4xx_answer_is_still_ignored() {
		// SPEC §6.10: a reachable host that answers 4xx is never counted as failed.
		$result = Classifier::classify( $this->response( 404 ), 6.0, 5.0 );

		$this->assertSame( 'ignore', $result['outcome'] );
	}

	/**
	 * Transport errors and the reason each one names.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provider_transport_errors(): array {
		return array(
			'cURL 28 timeout'            => array( 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received', 'timeout' ),
			'cURL 6 dns'                 => array( 'cURL error 6: Could not resolve host: api.example.test', 'dns' ),
			'cURL 7 connect'             => array( 'cURL error 7: Failed to connect to api.example.test port 443', 'connect' ),
			'cURL 60 tls'                => array( 'cURL error 60: SSL certificate problem', 'tls' ),
			'cURL 52 transport'          => array( 'cURL error 52: Empty reply from server', 'transport' ),
			'timed out without a number' => array( 'The request timed out', 'timeout' ),
			'no number at all'           => array( 'Something broke on the wire', 'transport' ),
		);
	}

	/**
	 * A transport error is a failure whose reason comes from the message.
	 *
	 * @dataProvider provider_transport_errors
	 *
	 * @param string $message The error message from the call.
	 * @param string $reason  The reason the classifier should give.
	 */
	public function test_transport_errors_are_failures_with_a_reason( string $message, string $reason ) {
		$result = Classifier::classify( new WP_Error( 'http_request_failed', $message ), 0.1, 5.0 );

		$this->assertSame( 'failure', $result['outcome'] );
		$this->assertSame( $reason, $result['reason'] );
		$this->assertSame( $message, $result['error'] );
	}

	/**
	 * Errors where the host was never tried.
	 *
	 * @return array<string, array{string}>
	 */
	public function provider_plugin_errors(): array {
		return array(
			'our own open block'    => array( 'perfbreaker_open' ),
			'core blocked external' => array( 'http_request_not_executed' ),
			'another plugin block'  => array( 'some_plugin_blocked' ),
			'no url'                => array( 'http_no_url' ),
		);
	}

	/**
	 * An error from a block or a missing URL is ignored, not counted against the host.
	 *
	 * @dataProvider provider_plugin_errors
	 *
	 * @param string $code The WP_Error code.
	 */
	public function test_errors_that_never_reached_the_host_are_ignored( string $code ) {
		$result = Classifier::classify( new WP_Error( $code, 'blocked' ), 0.0, 5.0 );

		$this->assertSame( 'ignore', $result['outcome'] );
	}
}
