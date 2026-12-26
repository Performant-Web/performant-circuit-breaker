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

	const DEFAULTS = array(
		'mode'   => 'off',
		'chosen' => array(),
	);

	/**
	 * The stored mode for this request, read on first need.
	 *
	 * @var array{mode: string, chosen: string[]}|null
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
	 * @return array{mode: string, chosen: string[]}
	 */
	private function state(): array {
		if ( null !== $this->state ) {
			return $this->state;
		}

		$raw = get_option( self::OPTION, self::DEFAULTS );
		if ( ! is_array( $raw ) || ! in_array( $raw['mode'] ?? null, self::MODES, true ) ) {
			$this->state = self::DEFAULTS;
			return $this->state;
		}

		$this->state = array(
			'mode'   => $raw['mode'],
			'chosen' => is_array( $raw['chosen'] ?? null ) ? array_values( array_filter( $raw['chosen'], 'is_string' ) ) : array(),
		);

		return $this->state;
	}
}
