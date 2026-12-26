<?php
/**
 * The owner's per-plugin choices: never block a plugin's calls, or pause them (SPEC §8 F14).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Policy;

use Performant\CircuitBreaker\Caller\Resolver;
use Performant\CircuitBreaker\Host\Normaliser;
use WP_Error;

/**
 * Stored as plugin_rules inside the perfbreaker_mode option: folder name => 'never'|'pause'.
 * "No rule" is never stored. The Gate's use of the rules is a separate component.
 */
final class PluginRules {

	const KEY         = 'plugin_rules';
	const CHOICES     = array( 'none', 'never', 'pause' );
	const MAX_ENTRIES = Mode::MAX_CHOSEN;

	/**
	 * The rules in force for this request, read on first need.
	 *
	 * @var array<string, string>|null
	 */
	private $rules = null;

	/**
	 * The rule for a calling plugin: none, never or pause. An unknown caller ('') always has none.
	 *
	 * @param string $plugin Plugin folder name.
	 * @return string
	 */
	public function rule_for( string $plugin ): string {
		if ( '' === $plugin ) {
			return 'none';
		}
		return $this->rules()[ $plugin ] ?? 'none';
	}

	/**
	 * Is any rule set? Lets the Gate skip the stack walk when not.
	 *
	 * @return bool
	 */
	public function has_any(): bool {
		return array() !== $this->rules();
	}

	/**
	 * The stored rules after the perfbreaker_plugin_rules filter; invalid entries are dropped.
	 *
	 * @return array<string, string>
	 */
	public function rules(): array {
		if ( null === $this->rules ) {
			$filtered    = apply_filters( 'perfbreaker_plugin_rules', $this->stored() );
			$this->rules = self::drop_invalid( is_array( $filtered ) ? $filtered : array() );
		}
		return $this->rules;
	}

	/**
	 * The rules as saved, without the filter.
	 *
	 * @return array<string, string>
	 */
	public function stored(): array {
		$raw = get_option( Mode::OPTION, array() );
		return is_array( $raw ) && is_array( $raw[ self::KEY ] ?? null ) ? self::drop_invalid( $raw[ self::KEY ] ) : array();
	}

	/**
	 * Checks a whole list. One bad entry refuses it all.
	 *
	 * @param mixed $input Folder name => none|never|pause.
	 * @return array<string, string>|WP_Error The list to store (no `none` entries).
	 */
	public function validate( $input ) {
		if ( ! is_array( $input ) || count( $input ) > self::MAX_ENTRIES ) {
			return self::invalid( __( 'Plugin rules must be a list of at most 200 plugins.', 'performant-circuit-breaker' ) );
		}

		$clean = array();
		foreach ( $input as $folder => $choice ) {
			$folder = (string) $folder;
			if ( ! self::is_folder( $folder ) || ! is_string( $choice ) || ! in_array( $choice, self::CHOICES, true ) ) {
				return self::invalid(
					sprintf(
						/* translators: %s: the plugin folder name that was sent. */
						__( '"%s" is not a valid plugin rule.', 'performant-circuit-breaker' ),
						Normaliser::scrub( $folder, Resolver::MAX_LENGTH )
					)
				);
			}
			if ( 'none' !== $choice ) {
				$clean[ $folder ] = $choice;
			}
		}

		return $clean;
	}

	/**
	 * Replaces the stored rules, keeping every other key of the option.
	 *
	 * @param mixed $input Folder name => none|never|pause.
	 * @return true|WP_Error
	 */
	public function save( $input ) {
		$clean = $this->validate( $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$raw = get_option( Mode::OPTION, Mode::DEFAULTS );
		$raw = is_array( $raw ) ? $raw : Mode::DEFAULTS;
		if ( array() === $clean ) {
			unset( $raw[ self::KEY ] );
		} else {
			$raw[ self::KEY ] = $clean;
		}
		update_option( Mode::OPTION, $raw, false );
		$this->rules = null;

		return true;
	}

	/**
	 * A folder name the Resolver could have produced.
	 *
	 * @param string $folder Plugin folder name.
	 * @return bool
	 */
	private static function is_folder( string $folder ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._-]{1,' . Resolver::MAX_LENGTH . '}$/D', $folder ) && '.' !== $folder && '..' !== $folder;
	}

	/**
	 * Keeps the valid never/pause entries.
	 *
	 * @param array<mixed, mixed> $rules Candidate map.
	 * @return array<string, string>
	 */
	private static function drop_invalid( array $rules ): array {
		$kept = array();
		foreach ( $rules as $folder => $choice ) {
			$folder = (string) $folder;
			if ( self::is_folder( $folder ) && in_array( $choice, array( 'never', 'pause' ), true ) ) {
				$kept[ $folder ] = $choice;
			}
		}
		return array_slice( $kept, 0, self::MAX_ENTRIES, true );
	}

	/**
	 * The error for a bad list.
	 *
	 * @param string $message What is wrong.
	 * @return WP_Error
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'perfbreaker_invalid_plugin_rules', $message, array( 'status' => 400 ) );
	}
}
