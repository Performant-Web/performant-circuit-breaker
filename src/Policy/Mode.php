<?php
/**
 * Stores the blocking mode and the chosen hosts, and answers "would this open host be blocked?".
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Policy;

use Performant\CircuitBreaker\Host\Normaliser;
use WP_Error;

/**
 * Off until the owner switches blocking on. Never-block is checked by the Gate, not here.
 */
final class Mode {

	const OPTION     = 'perfbreaker_mode';
	const MODES      = array( 'off', 'all', 'chosen' );
	const MAX_CHOSEN = 200;

	const TIMEOUT_MIN     = 1;
	const TIMEOUT_MAX     = 10;
	const TIMEOUT_DEFAULT = 2;

	const DEFAULTS = array(
		'mode'              => 'off',
		'chosen'            => array(),
		'shorten_timeout'   => false,
		'shortened_timeout' => self::TIMEOUT_DEFAULT,
	);

	/**
	 * The stored mode for this request, read on first need.
	 *
	 * @var array{mode: string, chosen: string[], shorten_timeout: bool, shortened_timeout: int}|null
	 */
	private $state = null;

	/**
	 * The current mode: off, all or chosen.
	 *
	 * @return string
	 */
	public function current(): string {
		return $this->state()['mode'];
	}

	/**
	 * The hosts the owner chose.
	 *
	 * @return string[]
	 */
	public function chosen(): array {
		return $this->state()['chosen'];
	}

	/**
	 * Whether a host that starts failing gets a shorter timeout (F13).
	 *
	 * @return bool
	 */
	public function shorten_timeout(): bool {
		return $this->state()['shorten_timeout'];
	}

	/**
	 * The shortened timeout in seconds, TIMEOUT_MIN to TIMEOUT_MAX.
	 *
	 * @return int
	 */
	public function shortened_timeout(): int {
		return $this->state()['shortened_timeout'];
	}

	/**
	 * Whether a typed timeout is a whole number of seconds in range. Strings count only when all digits,
	 * so "2.5" is refused.
	 *
	 * @param mixed $value The value as received.
	 * @return bool
	 */
	public static function valid_timeout( $value ): bool {
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && $value >= self::TIMEOUT_MIN && $value <= self::TIMEOUT_MAX;
	}

	/**
	 * The answer for a timeout outside the allowed range.
	 *
	 * @return WP_Error
	 */
	public static function timeout_error(): WP_Error {
		return new WP_Error(
			'perfbreaker_invalid_timeout',
			__( 'The shortened timeout must be between 1 and 10 seconds.', 'performant-circuit-breaker' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Saves the shortened-timeout keys and keeps every other key. Call only after valid_timeout() accepted $seconds.
	 *
	 * @param bool $shorten Whether shortening is on.
	 * @param int  $seconds The shortened timeout.
	 */
	public function update_timeout( bool $shorten, int $seconds ): void {
		$stored = get_option( self::OPTION, array() );
		update_option(
			self::OPTION,
			array_merge(
				is_array( $stored ) ? $stored : array(),
				array(
					'shorten_timeout'   => $shorten,
					'shortened_timeout' => $seconds,
				)
			),
			false
		);
		$this->state = null;
	}

	/**
	 * Would blocking apply to this host under the current mode? Exact host match only.
	 *
	 * @param string $host Normalised host.
	 * @return bool
	 */
	public function blocks( string $host ): bool {
		$state = $this->state();

		if ( 'all' === $state['mode'] ) {
			return true;
		}

		return 'chosen' === $state['mode'] && in_array( $host, $state['chosen'], true );
	}

	/**
	 * Saves the mode and, when given, the chosen hosts. Nothing is saved when the input is invalid.
	 *
	 * @param string                 $mode   One of Mode::MODES.
	 * @param array<int, mixed>|null $chosen Typed hosts or URLs; null keeps the stored list.
	 * @return true|WP_Error
	 */
	public function update( string $mode, ?array $chosen = null ) {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return new WP_Error(
				'perfbreaker_invalid_mode',
				/* translators: %s: the mode the caller asked for. */
				sprintf( __( '"%s" is not a blocking mode.', 'performant-circuit-breaker' ), sanitize_key( $mode ) ),
				array( 'status' => 400 )
			);
		}

		$hosts = null === $chosen ? $this->chosen() : $this->clean_hosts( $chosen );
		if ( $hosts instanceof WP_Error ) {
			return $hosts;
		}

		// Keep every other key (plugin rules, later settings): only ours change.
		$stored = get_option( self::OPTION, array() );
		update_option(
			self::OPTION,
			array_merge(
				is_array( $stored ) ? $stored : array(),
				array(
					'mode'   => $mode,
					'chosen' => $hosts,
				)
			),
			false
		);
		$this->state = null;

		return true;
	}

	/**
	 * Normalises typed hosts, drops duplicates and keeps at most MAX_CHOSEN.
	 *
	 * @param array<int, mixed> $items Typed hosts or URLs.
	 * @return string[]|WP_Error
	 */
	private function clean_hosts( array $items ) {
		$clean = array();
		foreach ( $items as $entry ) {
			$host = is_string( $entry ) ? Normaliser::from_input( $entry ) : null;
			if ( null === $host ) {
				return new WP_Error(
					'perfbreaker_invalid_host',
					sprintf(
						/* translators: %s: what the owner typed. */
						__( '"%s" is not a valid host name.', 'performant-circuit-breaker' ),
						is_string( $entry ) ? Normaliser::scrub( $entry, 100 ) : ''
					),
					array(
						'status' => 400,
						'host'   => $entry,
					)
				);
			}
			$clean[ $host ] = $host;
		}

		return array_slice( array_values( $clean ), 0, self::MAX_CHOSEN );
	}

	/**
	 * The stored option, read once. A missing or corrupt value reads as the default, so it never turns blocking on.
	 *
	 * @return array{mode: string, chosen: string[], shorten_timeout: bool, shortened_timeout: int}
	 */
	private function state(): array {
		if ( null !== $this->state ) {
			return $this->state;
		}

		$raw = get_option( self::OPTION, self::DEFAULTS );
		if ( ! is_array( $raw ) ) {
			$this->state = self::DEFAULTS;
			return $this->state;
		}
		// A missing or unknown mode reads as off, but the timeout keys saved beside it still count.
		$mode = in_array( $raw['mode'] ?? null, self::MODES, true ) ? $raw['mode'] : 'off';

		$this->state = array(
			'mode'              => $mode,
			'chosen'            => is_array( $raw['chosen'] ?? null ) ? array_values( array_filter( $raw['chosen'], 'is_string' ) ) : array(),
			'shorten_timeout'   => true === ( $raw['shorten_timeout'] ?? false ),
			'shortened_timeout' => self::valid_timeout( $raw['shortened_timeout'] ?? null ) ? (int) $raw['shortened_timeout'] : self::TIMEOUT_DEFAULT,
		);

		return $this->state;
	}
}
