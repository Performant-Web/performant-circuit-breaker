<?php
/**
 * WP-CLI: list, try, reset and mode (SPEC F10).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Cli;

use Performant\CircuitBreaker\Admin\HostRow;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Request\Probe;
use Performant\CircuitBreaker\Rest\Routes;
use WP_Error;

/**
 * Bodies return `array{ok: bool, lines: string[]}` or rows, so PHPUnit tests them without WP-CLI.
 * No capability check: WP-CLI runs with the shell user's access. Multisite: use --url per site.
 */
final class Command {

	const FIELDS = array( 'host', 'status', 'failures', 'last_error', 'last_error_at', 'next_trial_at', 'plugin' );

	/**
	 * Lists the outside hosts seen, with their state. Same rows as the screen.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function list( $args = array(), $assoc_args = array() ): void {
		$rows   = self::list_rows();
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$empty  = self::empty_message( $format );
		if ( array() === $rows && null !== $empty ) {
			\WP_CLI::log( $empty );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, self::FIELDS );
	}

	/**
	 * What `list` prints when there are no rows, or null to let the formatter print them.
	 * Only the table gets a sentence: machine formats stay parseable when empty.
	 *
	 * @param string $format The --format value.
	 */
	public static function empty_message( string $format ): ?string {
		if ( 'table' === $format ) {
			return __( 'No outside calls recorded yet.', 'performant-circuit-breaker' );
		}
		return null;
	}

	/**
	 * Makes one trial call to a host now.
	 *
	 * ## OPTIONS
	 *
	 * <host>
	 * : A host name or URL that has been seen.
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function try( $args = array() ): void {
		self::finish( self::try_host( (string) ( $args[0] ?? '' ) ) );
	}

	/**
	 * Closes a host's circuit and forgets its failures.
	 *
	 * ## OPTIONS
	 *
	 * <host>
	 * : A host name or URL that has been seen.
	 *
	 * @param array<int, string> $args Positional arguments.
	 */
	public function reset( $args = array() ): void {
		self::finish( self::reset_host( (string) ( $args[0] ?? '' ) ) );
	}

	/**
	 * Shows or sets the blocking mode.
	 *
	 * ## OPTIONS
	 *
	 * [<mode>]
	 * : off, all or chosen. Omit to show the current mode.
	 *
	 * [--hosts=<hosts>]
	 * : Comma-separated hosts, with the chosen mode only. Omit to keep the stored list.
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function mode( $args = array(), $assoc_args = array() ): void {
		$hosts  = isset( $assoc_args['hosts'] ) ? (string) $assoc_args['hosts'] : null;
		$result = self::mode_command( $args[0] ?? null, $hosts );
		if ( ! isset( $args[0] ) ) {
			\WP_CLI::log( implode( "\n", $result['lines'] ) );
			return;
		}
		self::finish( $result );
	}

	/**
	 * Rows for `list`, in the screen's order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_rows(): array {
		$rows = array();
		foreach ( Plugin::store()->all() as $host => $record ) {
			$row    = HostRow::from_record( (string) $host, (array) $record );
			$rows[] = array_intersect_key( $row, array_flip( self::FIELDS ) );
		}
		$rank = array(
			'paused'      => 0,
			'would_pause' => 1,
		);
		usort(
			$rows,
			static function ( $a, $b ) use ( $rank ) {
				return array( $rank[ $a['status'] ] ?? 2, $b['last_error_at'], $a['host'] )
					<=> array( $rank[ $b['status'] ] ?? 2, $a['last_error_at'], $b['host'] );
			}
		);
		return $rows;
	}

	/**
	 * Body of `try`.
	 *
	 * @param string $input Host as typed.
	 * @return array{ok: bool, lines: string[]}
	 */
	public static function try_host( string $input ): array {
		$host = Routes::known_host_name( $input );
		if ( is_wp_error( $host ) ) {
			return self::failure( $host );
		}
		$result = ( new Probe() )->try_now( $host );
		if ( is_wp_error( $result ) ) {
			return self::failure( $result );
		}
		$status = self::status( $host );
		if ( 'success' === $result['outcome'] ) {
			/* translators: 1: host, 2: status code. */
			return self::result( true, sprintf( __( '%1$s answered. Status: %2$s.', 'performant-circuit-breaker' ), $host, $status ) );
		}
		/* translators: 1: host, 2: reason, 3: status code. */
		return self::result( false, sprintf( __( '%1$s did not answer: %2$s. Status: %3$s.', 'performant-circuit-breaker' ), $host, $result['reason'], $status ) );
	}

	/**
	 * Body of `reset`.
	 *
	 * @param string $input Host as typed.
	 * @return array{ok: bool, lines: string[]}
	 */
	public static function reset_host( string $input ): array {
		$host = Routes::known_host_name( $input );
		if ( is_wp_error( $host ) ) {
			return self::failure( $host );
		}
		$row = Routes::reset_host( $host );
		if ( is_wp_error( $row ) ) {
			return self::failure( $row );
		}
		/* translators: 1: host, 2: status code. */
		return self::result( true, sprintf( __( '%1$s reset. Status: %2$s.', 'performant-circuit-breaker' ), $host, $row['status'] ) );
	}

	/**
	 * Body of `mode`.
	 *
	 * @param string|null $mode  Requested mode; null to show.
	 * @param string|null $hosts Comma-separated hosts; null to keep the list.
	 * @return array{ok: bool, lines: string[]}
	 */
	public static function mode_command( ?string $mode, ?string $hosts ): array {
		$current = new Mode();
		if ( null === $mode ) {
			$lines = array( $current->current() );
			if ( 'chosen' === $current->current() ) {
				$lines[] = implode( ',', $current->chosen() );
			}
			return array(
				'ok'    => true,
				'lines' => $lines,
			);
		}
		if ( null !== $hosts && 'chosen' !== $mode ) {
			return self::result( false, __( '--hosts only works with the chosen mode.', 'performant-circuit-breaker' ) );
		}
		$list  = null === $hosts ? null : array_filter( array_map( 'trim', explode( ',', $hosts ) ), static fn( $h ) => '' !== $h );
		$saved = $current->update( $mode, null === $list ? null : array_values( $list ) );
		if ( is_wp_error( $saved ) ) {
			return self::failure( $saved );
		}
		/* translators: %s: the mode. */
		return self::result( true, sprintf( __( 'Blocking mode is now %s.', 'performant-circuit-breaker' ), $mode ) );
	}

	/**
	 * A host's status code now.
	 *
	 * @param string $host Normalised host.
	 */
	private static function status( string $host ): string {
		return (string) HostRow::from_record( $host, Plugin::store()->get( $host ) )['status'];
	}

	/**
	 * Prints a body's lines and exits 1 when it failed.
	 *
	 * @param array{ok: bool, lines: string[]} $result A body's result.
	 */
	private static function finish( array $result ): void {
		$text = implode( "\n", $result['lines'] );
		if ( ! $result['ok'] ) {
			\WP_CLI::error( $text );
		}
		\WP_CLI::success( $text );
	}

	/**
	 * Builds a result.
	 *
	 * @param bool   $ok   Whether it worked.
	 * @param string $line The message.
	 * @return array{ok: bool, lines: string[]}
	 */
	private static function result( bool $ok, string $line ): array {
		return array(
			'ok'    => $ok,
			'lines' => array( $line ),
		);
	}

	/**
	 * A failed result from a WP_Error.
	 *
	 * @param WP_Error $error The error.
	 * @return array{ok: bool, lines: string[]}
	 */
	private static function failure( WP_Error $error ): array {
		return self::result( false, $error->get_error_message() );
	}
}
