<?php
/**
 * A scripted stand-in for the network: answers outbound HTTP calls from a script, per host.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Tests\Lab;

use WP_Error;

/**
 * Scripted HTTP host for tests. It sits at the end of the pre_http_request chain, so an answer
 * from the lab means the call reached the network.
 */
class HttpLab {

	/**
	 * Answers per host, used in order; the last one repeats.
	 *
	 * @var array<string, array<int, WP_Error|int>>
	 */
	private $scripts = array();

	/**
	 * Calls that reached the lab, per host.
	 *
	 * @var array<string, int>
	 */
	private $counts = array();

	/**
	 * Request args of the last call that reached the lab, per host.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $last_args = array();

	/**
	 * Adds the lab at the end of the pre_http_request chain.
	 */
	public function install() {
		add_filter( 'pre_http_request', array( $this, 'answer' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Removes the lab and forgets every script and count.
	 */
	public function reset() {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), PHP_INT_MAX );
		$this->scripts   = array();
		$this->counts    = array();
		$this->last_args = array();
	}

	/**
	 * Sets the answers for a host. Each is a WP_Error or a status code.
	 *
	 * @param string $host    Host name.
	 * @param array  $answers Answers (a WP_Error or a status code), one per call, in order.
	 */
	public function script( string $host, array $answers ) {
		$this->scripts[ strtolower( $host ) ] = array_values( $answers );
	}

	/**
	 * Number of calls that reached the lab for a host.
	 *
	 * @param string $host Host name.
	 * @return int
	 */
	public function calls( string $host ): int {
		return $this->counts[ strtolower( $host ) ] ?? 0;
	}

	/**
	 * Args of the last call that reached the lab for a host.
	 *
	 * @param string $host Host name.
	 * @return array<string, mixed>|null
	 */
	public function last_args( string $host ): ?array {
		return $this->last_args[ strtolower( $host ) ] ?? null;
	}

	/**
	 * The pre_http_request callback. Anything already answered by an earlier callback passes through.
	 *
	 * @param mixed  $pre  Answer so far; false when no earlier callback answered.
	 * @param array  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public function answer( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$n    = $this->counts[ $host ] ?? 0;

		$this->counts[ $host ]    = $n + 1;
		$this->last_args[ $host ] = $args;

		$answer = $this->next_answer( $host, $n );
		// Core's hook name, fired as WP_Http does after a real call.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'http_api_debug', $answer, 'response', 'WpOrg\\Requests\\Requests', $args, $url );

		return $answer;
	}

	/**
	 * The answer for the nth call to a host, as core returns it.
	 *
	 * @param string $host Lower-cased host.
	 * @param int    $n    Zero-based call number.
	 * @return WP_Error|array<string, mixed>
	 */
	private function next_answer( string $host, int $n ) {
		$script = $this->scripts[ $host ] ?? array( 200 );
		$answer = $script[ min( $n, count( $script ) - 1 ) ];

		if ( $answer instanceof WP_Error ) {
			return $answer;
		}
		return array(
			'headers'       => array(),
			'body'          => '',
			'response'      => array(
				'code'    => (int) $answer,
				'message' => get_status_header_desc( (int) $answer ),
			),
			'cookies'       => array(),
			'http_response' => null,
		);
	}
}
