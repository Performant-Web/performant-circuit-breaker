<?php
/**
 * The trip log: every state change of a host (SPEC §9 component 13, F11).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Log;

use Performant\CircuitBreaker\Lifecycle;

/**
 * Buffers one row per perfbreaker_transition and writes them at shutdown, then prunes by age and
 * count in the same request. No cron: a log nobody writes to does not grow (SPEC §10).
 */
final class Trips {

	const EVENTS = array( 'tripped', 'reopened', 'closed', 'trial', 'released', 'reset' );

	/**
	 * Rows waiting for shutdown.
	 *
	 * @var array<int,array<string,string>>
	 */
	private array $buffer = array();

	/**
	 * Whether the shutdown callback is registered.
	 *
	 * @var bool
	 */
	private bool $scheduled = false;

	/**
	 * Limits, read once per request.
	 *
	 * @var array{days:int,rows:int}|null
	 */
	private ?array $limits = null;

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
	 * Listen for transitions.
	 */
	public function register(): void {
		add_action( 'perfbreaker_transition', array( $this, 'record' ), 10, 3 );
	}

	/**
	 * Stop listening and add no more work.
	 */
	public function unregister(): void {
		remove_action( 'perfbreaker_transition', array( $this, 'record' ), 10 );
		remove_action( 'shutdown', array( $this, 'flush' ) );
		$this->scheduled = false;
		$this->buffer    = array();
	}

	/**
	 * Buffer one row for a transition. Hooked to perfbreaker_transition.
	 *
	 * @param string $host   Normalised host.
	 * @param string $event  Event name.
	 * @param mixed  $record The host's record; anything that is not an array counts as empty.
	 */
	public function record( $host, $event, $record = array() ): void {
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return;
		}
		$record = is_array( $record ) ? $record : array();
		$detail = in_array( $event, array( 'tripped', 'reopened' ), true ) ? (string) ( $record['last_error'] ?? '' ) : '';

		global $wpdb;
		$this->buffer[] = array(
			'table'       => $wpdb->prefix . Lifecycle::TABLE,
			'recorded_at' => gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) ),
			'host'        => (string) $host,
			'event'       => (string) $event,
			'detail'      => mb_substr( $detail, 0, 255 ),
			'plugin'      => mb_substr( (string) ( $record['plugin'] ?? '' ), 0, 100 ),
		);

		if ( ! $this->scheduled ) {
			$this->scheduled = true;
			add_action( 'shutdown', array( $this, 'flush' ) );
		}
	}

	/**
	 * Write the buffered rows, then prune each table written to. Hooked to shutdown.
	 */
	public function flush(): void {
		$rows            = $this->buffer;
		$this->buffer    = array();
		$this->scheduled = false;

		if ( ! $rows || (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < Lifecycle::DB_VERSION ) {
			return;
		}

		global $wpdb;
		$limits   = $this->limits();
		$last_id  = array();
		$failed   = false;
		$suppress = $wpdb->suppress_errors( true );
		foreach ( $rows as $row ) {
			$table = $row['table'];
			unset( $row['table'] );
			if ( false === $wpdb->insert( $table, $row ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table.
				// A failed insert ends this request's writes and pruning; rows already written stay. Pruning after a partial write would delete history the request cannot replace.
				$failed = true;
				break;
			}
			$last_id[ $table ] = (int) $wpdb->insert_id;
		}
		if ( $last_id && ! $failed ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->now ) - $limits['days'] * DAY_IN_SECONDS );
			foreach ( $last_id as $table => $id ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE recorded_at < %s OR id <= %d', $table, $cutoff, $id - $limits['rows'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table; %i quotes the name.
			}
		}
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * The latest rows, newest first.
	 *
	 * @param int    $limit 1 to 1,000.
	 * @param string $host  Only this host, when given.
	 * @return array<int,array<string,mixed>> Each { id, recorded_at, host, event, detail, plugin }.
	 */
	public function recent( int $limit = 20, string $host = '' ): array {
		if ( (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < Lifecycle::DB_VERSION ) {
			return array();
		}
		global $wpdb;
		$table = Lifecycle::table();
		$limit = max( 1, min( 1000, $limit ) );

		$suppress = $wpdb->suppress_errors( true );
		if ( '' === $host ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, recorded_at, host, event, detail, plugin FROM %i ORDER BY id DESC LIMIT %d', $table, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table; %i quotes the name.
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, recorded_at, host, event, detail, plugin FROM %i WHERE host = %s ORDER BY id DESC LIMIT %d', $table, $host, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table; %i quotes the name.
		}
		$wpdb->suppress_errors( $suppress );

		return is_array( $rows ) ? array_map( array( $this, 'typed' ), $rows ) : array();
	}

	/**
	 * Cast the id of a row.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @return array<string,mixed>
	 */
	private function typed( array $row ): array {
		$row['id'] = (int) $row['id'];
		return $row;
	}

	/**
	 * The limits, filtered and clamped, once per request.
	 *
	 * @return array{days:int,rows:int}
	 */
	private function limits(): array {
		if ( null === $this->limits ) {
			$this->limits = self::read_limits();
		}
		return $this->limits;
	}

	/**
	 * The limits, filtered and clamped. Shared with the request log, which reads them once per request.
	 *
	 * @return array{days:int,rows:int}
	 */
	public static function read_limits(): array {
		/**
		 * Filters how long and how many trip log rows are kept.
		 *
		 * @param array $limits { days: 30, rows: 1000 }.
		 */
		$limits = (array) apply_filters(
			'perfbreaker_log_limits',
			array(
				'days' => 30,
				'rows' => 1000,
			)
		);
		return array(
			'days' => max( 1, min( 365, (int) ( $limits['days'] ?? 30 ) ) ),
			'rows' => max( 100, min( 10000, (int) ( $limits['rows'] ?? 1000 ) ) ),
		);
	}
}
