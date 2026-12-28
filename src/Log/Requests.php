<?php
/**
 * The request log: one row per outside call (SPEC §9 component 14, F12).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Log;

use Performant\CircuitBreaker\Lifecycle;
use WP_Error;

/**
 * Buffers one row per call and writes them in one INSERT per table at shutdown, then prunes with the
 * trip log's limits. A row holds the host, caller, time and result, never a URL or a body (SPEC §6).
 */
final class Requests {

	/**
	 * Rows waiting for shutdown.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $buffer = array();

	/**
	 * Whether the shutdown callback is registered.
	 *
	 * @var bool
	 */
	private bool $scheduled = false;

	/**
	 * Clock.
	 *
	 * @var callable
	 */
	private $now;

	/**
	 * Constructor.
	 *
	 * @param callable|null $now Returns the current Unix time.
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = $now ?? 'time';
	}

	/**
	 * Buffer one call. Adds the shutdown hook on the first.
	 *
	 * @param string   $host        Normalised host.
	 * @param string   $plugin      Calling plugin's folder, or ''.
	 * @param int|null $duration_ms Whole milliseconds; null for a blocked call.
	 * @param string   $result      Status code, failure reason or 'blocked'.
	 */
	public function add( string $host, string $plugin, ?int $duration_ms, string $result ): void {
		global $wpdb;
		$this->buffer[] = array(
			'table'       => $wpdb->prefix . Lifecycle::REQUESTS_TABLE,
			'recorded_at' => gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) ),
			'host'        => mb_substr( $host, 0, 253 ),
			'plugin'      => mb_substr( $plugin, 0, 100 ),
			'duration_ms' => null === $duration_ms ? null : max( 0, $duration_ms ),
			'result'      => mb_substr( $result, 0, 20 ),
		);

		if ( ! $this->scheduled ) {
			$this->scheduled = true;
			add_action( 'shutdown', array( $this, 'flush' ) );
		}
	}

	/**
	 * Drop the buffer and the hook.
	 */
	public function reset(): void {
		remove_action( 'shutdown', array( $this, 'flush' ) );
		$this->scheduled = false;
		$this->buffer    = array();
	}

	/**
	 * Write the buffer, then prune each table written to. Hooked to shutdown.
	 */
	public function flush(): void {
		$rows            = $this->buffer;
		$this->buffer    = array();
		$this->scheduled = false;

		if ( ! $rows || (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < Lifecycle::DB_VERSION ) {
			return;
		}

		$by_table = array();
		foreach ( $rows as $row ) {
			$by_table[ $row['table'] ][] = $row;
		}

		global $wpdb;
		$limits   = Trips::read_limits();
		$cutoff   = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) - $limits['days'] * DAY_IN_SECONDS );
		$suppress = $wpdb->suppress_errors( true );
		foreach ( $by_table as $table => $table_rows ) {
			$first = $this->insert( $table, $table_rows );
			if ( null === $first ) {
				continue; // A failed INSERT skips only this table's prune; other sites' rows still get written.
			}
			// Ids from one multi-row INSERT may not be consecutive (innodb_autoinc_lock_mode 2 with concurrent inserts); a gap can only prune fewer rows, never more.
			$last = $first + count( $table_rows ) - 1;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE recorded_at < %s OR id <= %d', $table, $cutoff, $last - $limits['rows'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table; %i quotes the name.
		}
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * One multi-row INSERT.
	 *
	 * @param string                         $table Table name.
	 * @param array<int,array<string,mixed>> $rows  Buffered rows.
	 * @return int|null The first new id, null on failure.
	 */
	private function insert( string $table, array $rows ): ?int {
		global $wpdb;
		$values = array();
		foreach ( $rows as $row ) {
			$duration = null === $row['duration_ms'] ? 'NULL' : (string) (int) $row['duration_ms'];
			$values[] = $wpdb->prepare( "(%s, %s, %s, {$duration}, %s)", $row['recorded_at'], $row['host'], $row['plugin'], $row['result'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $duration is a cast integer or NULL.
		}
		$head = $wpdb->prepare( 'INSERT INTO %i (recorded_at, host, plugin, duration_ms, result) VALUES ', $table ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The rows are appended below, each already prepared.
		$done = $wpdb->query( $head . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Our own table; each row is prepared.
		return false === $done ? null : (int) $wpdb->insert_id;
	}

	/**
	 * One page of rows, newest first.
	 *
	 * @param int $page     1-based page.
	 * @param int $per_page Rows per page.
	 * @return array{rows:array<int,array<string,mixed>>,total:int}|WP_Error
	 */
	public function page( int $page, int $per_page = 50 ) {
		global $wpdb;
		$table    = Lifecycle::requests_table();
		$error    = new WP_Error( 'perfbreaker_requests_unreadable', __( 'The request log cannot be read.', 'performant-circuit-breaker' ), array( 'table' => $table ) );
		$per_page = max( 1, min( 500, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		if ( (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < Lifecycle::DB_VERSION ) {
			return $error;
		}

		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT id, recorded_at, host, plugin, duration_ms, result FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table; %i quotes the name.
		$total    = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table; %i quotes the name.
		$failed   = ! is_array( $rows ) || null === $total;
		$wpdb->suppress_errors( $suppress );
		if ( $failed ) {
			return $error;
		}

		foreach ( $rows as &$row ) {
			$row['id']          = (int) $row['id'];
			$row['duration_ms'] = null === $row['duration_ms'] ? null : (int) $row['duration_ms'];
		}
		unset( $row );
		return array(
			'rows'  => $rows,
			'total' => (int) $total,
		);
	}
}
