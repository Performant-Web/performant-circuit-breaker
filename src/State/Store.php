<?php
/**
 * Per-host state in one autoloaded option, plus the trial lock.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\State;

/**
 * Read once per request, written at most once at shutdown (SPEC §9 component 7, §10).
 */
final class Store {

	const OPTION    = 'perfbreaker_hosts';
	const MAX_HOSTS = 200;
	const LOCK_TTL  = 30;

	/**
	 * Hosts keyed by normalised host; null until first needed.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private ?array $hosts = null;

	/**
	 * Whether the copy in memory differs from the stored option.
	 *
	 * @var bool
	 */
	private bool $dirty = false;

	/**
	 * The site the request started on, remembered when the hosts first load (SPEC §11).
	 *
	 * @var int
	 */
	private int $blog_id = 0;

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
	 * A fresh closed record.
	 *
	 * @return array<string,mixed>
	 */
	public static function fresh_record(): array {
		return array(
			'state'         => 'closed',
			'failures'      => array(),
			'pause'         => 0,
			'opened_at'     => 0,
			'next_trial_at' => 0,
			'last_error'    => '',
			'last_error_at' => 0,
			'plugin'        => '',
			'changed_at'    => 0,
		);
	}

	/**
	 * The record for a host, or a fresh closed one.
	 *
	 * @param string $host Normalised host.
	 * @return array<string,mixed>
	 */
	public function get( string $host ): array {
		$hosts = $this->load();
		return isset( $hosts[ $host ] )
			? array_merge( self::fresh_record(), $hosts[ $host ] )
			: self::fresh_record();
	}

	/**
	 * Every stored record.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function all(): array {
		return $this->load();
	}

	/**
	 * Replace a host's record in memory.
	 *
	 * @param string              $host   Normalised host.
	 * @param array<string,mixed> $record The record.
	 */
	public function put( string $host, array $record ): void {
		$this->load();
		$this->hosts[ $host ] = $record;
		$this->dirty          = true;
	}

	/**
	 * Remove a host in memory.
	 *
	 * @param string $host Normalised host.
	 */
	public function forget( string $host ): void {
		$this->load();
		if ( isset( $this->hosts[ $host ] ) ) {
			unset( $this->hosts[ $host ] );
			$this->dirty = true;
		}
	}

	/**
	 * Write the option once, only if it was loaded and changed. Runs on shutdown.
	 */
	public function persist(): void {
		if ( null === $this->hosts || ! $this->dirty ) {
			return;
		}
		$this->cap();
		$switched = is_multisite() && $this->blog_id && get_current_blog_id() !== $this->blog_id;
		if ( $switched ) {
			switch_to_blog( $this->blog_id );
		}
		update_option( self::OPTION, $this->hosts, true );
		if ( $switched ) {
			restore_current_blog();
		}
		$this->dirty = false;
	}

	/**
	 * Take the trial lock for a host. Atomic: only one caller gets true.
	 *
	 * @param string $host Normalised host.
	 * @return bool
	 */
	public function acquire_lock( string $host ): bool {
		$key = md5( $host );
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( 'lock_' . $key, 1, 'perfbreaker', self::LOCK_TTL );
		}

		$name   = 'perfbreaker_lock_' . $key;
		$now    = $this->time();
		$expiry = $now + self::LOCK_TTL;
		if ( add_option( $name, $expiry, '', false ) ) {
			return true;
		}
		$stale = get_option( $name, 0 );
		if ( (int) $stale > $now ) {
			return false;
		}
		return $this->take_over_expired( $name, (string) $stale, $expiry );
	}

	/**
	 * Replace the expired lock only if it still holds the value we read, so a
	 * second caller that read the same stale value cannot also take it.
	 *
	 * @param string $name  Option name.
	 * @param string $stale The expired value read a moment ago.
	 * @param int    $expiry New expiry timestamp.
	 * @return bool True when this caller now holds the lock.
	 */
	private function take_over_expired( string $name, string $stale, int $expiry ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- An atomic compare-and-set; the options API cannot express it.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $expiry, $name, $stale ) );
		wp_cache_delete( $name, 'options' );
		return 1 === $wpdb->rows_affected;
	}

	/**
	 * Release the trial lock for a host.
	 *
	 * @param string $host Normalised host.
	 */
	public function release_lock( string $host ): void {
		$key = md5( $host );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( 'lock_' . $key, 'perfbreaker' );
			return;
		}
		delete_option( 'perfbreaker_lock_' . $key );
	}

	/**
	 * Read the option the first time it is needed.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function load(): array {
		if ( null === $this->hosts ) {
			$this->blog_id = get_current_blog_id();
			$stored        = get_option( self::OPTION, array() );
			$this->hosts   = is_array( $stored ) ? array_filter( $stored, 'is_array' ) : array();
		}
		return $this->hosts;
	}

	/**
	 * Drop the oldest idle hosts while over the cap.
	 */
	private function cap(): void {
		$hosts = $this->load();
		$extra = count( $hosts ) - self::MAX_HOSTS;
		for ( ; $extra > 0; --$extra ) {
			$closed = array_filter(
				$this->hosts,
				static fn( $record ) => 'open' !== ( $record['state'] ?? 'closed' )
			);
			$pool   = $closed ? $closed : $this->hosts;
			$oldest = null;
			$when   = PHP_INT_MAX;
			foreach ( $pool as $host => $record ) {
				$changed = (int) ( $record['changed_at'] ?? 0 );
				if ( $changed < $when ) {
					$when   = $changed;
					$oldest = $host;
				}
			}
			unset( $this->hosts[ $oldest ] );
		}
	}

	/**
	 * Current time.
	 *
	 * @return int
	 */
	private function time(): int {
		return (int) ( $this->now )();
	}
}
