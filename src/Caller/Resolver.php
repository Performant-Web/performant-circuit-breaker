<?php
/**
 * Names the plugin that made an outbound call, from the call stack.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Caller;

/**
 * Walks the stack from the call outwards and decides by the first file that is neither WordPress
 * core nor this plugin (SPEC F5, §9 component 9). Only the folder name leaves here (§13).
 */
final class Resolver {

	const MAX_LENGTH = 100;
	const LOADER     = 'performant-circuit-breaker-loader.php';

	/**
	 * The plugin that made the current call, or '' when it can't be told.
	 *
	 * @return string
	 */
	public static function current(): string {
		// The stack is the input here. It is read and never logged or stored (SPEC §13).
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		return self::from_trace( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) );
	}

	/**
	 * The plugin folder name for a stack, innermost frame first; '' for a theme, core only or WP-CLI.
	 *
	 * @param array<int, array<string, mixed>> $frames Frames as debug_backtrace() returns them.
	 * @return string
	 */
	public static function from_trace( array $frames ): string {
		foreach ( $frames as $frame ) {
			$file = isset( $frame['file'] ) ? wp_normalize_path( (string) $frame['file'] ) : '';
			if ( '' === $file || self::is_skipped( $file ) ) {
				continue;
			}
			return self::folder_of( $file );
		}

		return '';
	}

	/**
	 * Whether a frame is core, this plugin or the early loader, and so says nothing about the caller.
	 *
	 * @param string $file Normalised path.
	 * @return bool
	 */
	private static function is_skipped( string $file ): bool {
		if ( basename( $file ) === self::LOADER ) {
			return true;
		}

		foreach ( self::skipped_roots() as $root ) {
			if ( str_starts_with( $file, $root . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The folder name under a plugin directory, or '' when the file is outside them all.
	 *
	 * @param string $file Normalised path that is neither core nor this plugin.
	 * @return string
	 */
	private static function folder_of( string $file ): string {
		foreach ( self::plugin_roots() as $root ) {
			if ( ! str_starts_with( $file, $root . '/' ) ) {
				continue;
			}

			$parts = explode( '/', substr( $file, strlen( $root ) + 1 ), 2 );
			// A single-file plugin sits directly in the folder: its name is the file name without .php.
			$name = 1 === count( $parts ) ? preg_replace( '/\.php$/', '', $parts[0] ) : $parts[0];

			return substr( (string) $name, 0, self::MAX_LENGTH );
		}

		return '';
	}

	/**
	 * Core's folders and this plugin's own folder, which never name a caller.
	 *
	 * @return array<int, string>
	 */
	private static function skipped_roots(): array {
		return array(
			// Core's folder names are fixed; WPINC is not defined when the static analysis runs.
			self::trimmed( ABSPATH . 'wp-includes' ),
			self::trimmed( ABSPATH . 'wp-admin' ),
			self::trimmed( PERFBREAKER_DIR ),
		);
	}

	/**
	 * The directories plugins live in.
	 *
	 * @return array<int, string>
	 */
	private static function plugin_roots(): array {
		$roots = array();
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots[] = self::trimmed( WP_PLUGIN_DIR );
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$roots[] = self::trimmed( WPMU_PLUGIN_DIR );
		}

		return $roots;
	}

	/**
	 * A normalised path without its trailing slash.
	 *
	 * @param string $path Any path.
	 * @return string
	 */
	private static function trimmed( string $path ): string {
		return rtrim( wp_normalize_path( $path ), '/' );
	}
}
