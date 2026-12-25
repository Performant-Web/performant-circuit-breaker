<?php
/**
 * Turns URLs and owner input into the host name the plugin stores, and scrubs URLs out of error text.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Host;

/**
 * Host names only: never a port, path, query, fragment, user info or key (SPEC §6, §13).
 */
final class Normaliser {

	const MAX_HOST_LENGTH  = 253;
	const MAX_LABEL_LENGTH = 63;

	/**
	 * Host name of a URL the site calls. Null when the URL has no host.
	 *
	 * @param string $url Any URL.
	 * @return string|null Lower-case host without brackets or trailing dot.
	 */
	public static function from_url( string $url ): ?string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			return null;
		}

		// IPv6 literals come back bracketed; the trailing dot is the DNS root and is not part of the name.
		$host = rtrim( trim( $host, '[]' ), '.' );

		return '' === $host ? null : self::lower_case( $host );
	}

	/**
	 * ASCII hosts use strtolower(), which needs no extension. mbstring is optional here, so an IDN host
	 * without it is kept as received rather than failing.
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	private static function lower_case( string $host ): string {
		if ( ! preg_match( '/[^\x00-\x7F]/', $host ) ) {
			return strtolower( $host );
		}

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $host ) : $host;
	}

	/**
	 * Host name of something the owner typed: a bare host or a URL. Null when it is not a valid host.
	 *
	 * @param string $input Typed host or URL.
	 * @return string|null
	 */
	public static function from_input( string $input ): ?string {
		$input = trim( $input );
		if ( '' === $input ) {
			return null;
		}
		if ( false === strpos( $input, '://' ) ) {
			$input = 'https://' . $input;
		}

		$host = self::from_url( $input );

		return ( null !== $host && self::is_valid( $host ) ) ? $host : null;
	}

	/**
	 * Replaces every URL in error text with its host name, strips tags and cuts to $max characters.
	 *
	 * @param string $text Error text from a failed call.
	 * @param int    $max  Longest text to keep, in characters.
	 * @return string
	 */
	public static function scrub( string $text, int $max = 200 ): string {
		$scrubbed = preg_replace_callback( '#[a-z][a-z0-9+.\-]*://[^\s\'"]*#i', array( __CLASS__, 'url_to_host' ), $text );
		$stripped = wp_strip_all_tags( (string) $scrubbed );

		return mb_substr( $stripped, 0, $max );
	}

	/**
	 * Replacement for one URL found by scrub().
	 *
	 * @param array<int, string> $found The matched URL, as preg_replace_callback() passes it.
	 * @return string
	 */
	private static function url_to_host( array $found ): string {
		return self::from_url( $found[0] ) ?? '[url removed]';
	}

	/**
	 * Whether a host name fits DNS limits and uses only letters, digits and hyphens (Unicode letters for IDN).
	 *
	 * @param string $host Host from from_url().
	 * @return bool
	 */
	private static function is_valid( string $host ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		// strlen() counts bytes, so an IDN host is measured in UTF-8 bytes against the limit: the stricter reading.
		if ( strlen( $host ) > self::MAX_HOST_LENGTH ) {
			return false;
		}
		foreach ( explode( '.', $host ) as $label ) {
			if ( ! preg_match( '/^[\p{L}\p{N}-]{1,' . self::MAX_LABEL_LENGTH . '}$/u', $label ) ) {
				return false;
			}
		}

		return true;
	}
}
