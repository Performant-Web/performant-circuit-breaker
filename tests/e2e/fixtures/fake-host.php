<?php
/**
 * Test-only fixture for tests/e2e/screen.spec.ts. tests/ never ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it afterwards.
 * It answers every call to a `*.example.test` host with a 200, last at pre_http_request, and fires
 * http_api_debug as core does after a real call (as tests/phpunit/Lab/HttpLab.php does), so the
 * plugin sees the answer. Anything an earlier callback answered passes through.
 *
 * @package Performant\CircuitBreaker
 */

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! str_ends_with( $host, '.example.test' ) ) {
			return $pre;
		}
		$answer = array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
		// Core's hook name, fired as WP_Http does after a real call.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'http_api_debug', $answer, 'response', 'WpOrg\\Requests\\Requests', $args, $url );

		return $answer;
	},
	PHP_INT_MAX,
	3
);
