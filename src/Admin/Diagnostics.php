<?php
/**
 * The Copy diagnostics text, for Tools → Circuit Breaker and Site Health → Info (CORE C8).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Loader\MuInstaller;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\State\Recorder;

/**
 * SPEC §7, §10. Plain text, one "Label: value" per line, built only when asked for. It holds host names,
 * counts and scrubbed error text: no URL but the home scheme and host, no user data.
 */
final class Diagnostics {

	const MAX_HOSTS = 20;
	const MAX_TRIPS = 20;

	/**
	 * Replaces the WP_HTTP_BLOCK_EXTERNAL check in tests. Untyped: PHP does not allow callable as a property type.
	 *
	 * @var callable|null
	 */
	private $blocks_external;

	/**
	 * Constructor. Everything is read on demand.
	 *
	 * @param array<string, array<string, mixed>>|null $records Stored host records; read from the store when null.
	 * @param Mode|null                                $mode    The mode; a new one when null.
	 * @param NeverBlock|null                          $policy  The never-block policy; a new one when null.
	 * @param callable|null                            $blocks_external Says whether WP_HTTP_BLOCK_EXTERNAL is on; reads the constant when null. Lets a test drive it.
	 */
	public function __construct( private ?array $records = null, private ?Mode $mode = null, private ?NeverBlock $policy = null, ?callable $blocks_external = null ) {
		$this->blocks_external = $blocks_external;
	}

	/**
	 * Adds the Site Health → Info hook.
	 */
	public function register(): void {
		add_filter( 'debug_information', array( $this, 'site_health' ) );
	}

	/**
	 * Adds the section to Site Health → Info.
	 *
	 * @param mixed $info Core's sections.
	 * @return array<string, mixed>
	 */
	public function site_health( $info ): array {
		$info     = (array) $info;
		$fields   = array();
		$sections = $this->sections();
		foreach ( $sections as $key => $lines ) {
			if ( in_array( $key, array( 'settings', 'hosts_summary', 'problems' ), true ) ) {
				foreach ( $lines as $i => $line ) {
					$fields[ "{$key}_{$i}" ] = $this->field( $line );
				}
			}
		}
		$fields['diagnostics']              = array(
			'label'   => __( 'Diagnostics', 'performant-circuit-breaker' ),
			'value'   => $this->text( $sections ),
			'private' => false,
		);
		$info['performant-circuit-breaker'] = array(
			'label'  => __( 'Performant Circuit Breaker', 'performant-circuit-breaker' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The whole text. Pass sections already built to avoid reading the store and the log twice.
	 *
	 * @param array<string, string[]>|null $sections Sections from sections(); built when null.
	 */
	public function text( ?array $sections = null ): string {
		return implode( "\n", array_merge( ...array_values( $sections ?? $this->sections() ) ) );
	}

	/**
	 * A "Label: value" line as a Site Health field.
	 *
	 * @param string $line The line.
	 * @return array<string, mixed>
	 */
	private function field( string $line ): array {
		$parts = explode( ': ', $line, 2 );
		return array(
			'label'   => $parts[0],
			'value'   => $parts[1] ?? '',
			'private' => false,
		);
	}

	/**
	 * The lines of each section, in the order of the text. The hosts summary is the counts only.
	 *
	 * @return array<string, string[]>
	 */
	private function sections(): array {
		$mode    = $this->mode ?? new Mode();
		$policy  = $this->policy ?? new NeverBlock();
		$rows    = $this->rows( $policy, $mode );
		$trips   = Plugin::trips()->recent( self::MAX_TRIPS );
		$missing = (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < Lifecycle::DB_VERSION;

		$summary = $this->host_counts( $rows );
		return array(
			'environment'   => $this->environment(),
			'settings'      => $this->settings( $mode, $policy ),
			'software'      => $this->software(),
			'hosts_summary' => $summary,
			'hosts'         => $this->host_lines( $rows ),
			'trips'         => $this->trip_lines( $trips, $missing ),
			'problems'      => $this->problems( $rows, $mode, $missing ),
		);
	}

	/**
	 * Host rows, in the shape of HostRow.
	 *
	 * @param NeverBlock $policy The policy.
	 * @param Mode       $mode   The mode.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( NeverBlock $policy, Mode $mode ): array {
		$records = $this->records ?? Plugin::store()->all();
		$rows    = array();
		foreach ( $records as $host => $record ) {
			$rows[] = HostRow::from_record( (string) $host, (array) $record, $policy, $mode );
		}
		return $rows;
	}

	/**
	 * Section 1.
	 *
	 * @return string[]
	 */
	private function environment(): array {
		global $wpdb, $wp_version;
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
		$home   = wp_parse_url( home_url() );
		$hosts  = defined( 'WP_ACCESSIBLE_HOSTS' ) ? count( array_filter( array_map( 'trim', explode( ',', (string) WP_ACCESSIBLE_HOSTS ) ) ) ) : 0;

		return array(
			'Plugin version: ' . PERFBREAKER_VERSION,
			'WordPress: ' . $wp_version . ( is_multisite() ? ' (multisite)' : '' ),
			'PHP: ' . PHP_VERSION,
			'Database: ' . $wpdb->db_server_info(),
			'Web server: ' . $server,
			'Home URL: ' . ( $home['scheme'] ?? '' ) . '://' . ( $home['host'] ?? '' ),
			'WP_HTTP_BLOCK_EXTERNAL: ' . ( $this->blocks_external() ? 'on' : 'off' ),
			'WP_ACCESSIBLE_HOSTS: ' . ( defined( 'WP_ACCESSIBLE_HOSTS' ) ? "set ({$hosts} hosts)" : 'not set' ),
		);
	}

	/**
	 * Is WP_HTTP_BLOCK_EXTERNAL on?
	 */
	private function blocks_external(): bool {
		if ( null !== $this->blocks_external ) {
			return (bool) ( $this->blocks_external )();
		}
		return defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL;
	}

	/**
	 * Section 2.
	 *
	 * @param Mode       $mode   The mode.
	 * @param NeverBlock $policy The policy.
	 * @return string[]
	 */
	private function settings( Mode $mode, NeverBlock $policy ): array {
		$lists      = $policy->lists();
		$unprotect  = $lists['unprotected'];
		$thresholds = ( new Recorder( Plugin::store() ) )->thresholds();
		$limits     = (array) apply_filters(
			'perfbreaker_log_limits',
			array(
				'days' => 30,
				'rows' => 1000,
			)
		);
		$pairs      = array();
		foreach ( $thresholds as $name => $value ) {
			$pairs[] = "{$name}={$value}";
		}
		return array(
			'Mode: ' . $mode->current() . ' (' . count( $mode->chosen() ) . ' chosen hosts)',
			'Never-block list: ' . count( $lists['hosts'] ) . ' hosts',
			'Unprotected payment hosts: ' . ( $unprotect ? implode( ', ', $unprotect ) : 'none' ),
			'Thresholds: ' . implode( ', ', $pairs ),
			'Log limits: days=' . (int) ( $limits['days'] ?? 30 ) . ', rows=' . (int) ( $limits['rows'] ?? 1000 ),
			'Early loader: ' . ( file_exists( WPMU_PLUGIN_DIR . '/' . MuInstaller::FILE ) ? 'installed' : 'not installed' ),
		);
	}

	/**
	 * Section 3: active plugins and the theme, name and version.
	 *
	 * @return string[]
	 */
	private function software(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$names = array();
		foreach ( array_unique( $active ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$names[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		natcasesort( $names );
		$theme = wp_get_theme();
		return array(
			'Active plugins: ' . ( $names ? implode( '; ', $names ) : 'none' ),
			'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
		);
	}

	/**
	 * The totals line and the count per status.
	 *
	 * @param array<int, array<string, mixed>> $rows Host rows.
	 * @return string[]
	 */
	private function host_counts( array $rows ): array {
		if ( ! $rows ) {
			return array( 'Hosts: none recorded yet' );
		}
		$counts = array_count_values( array_column( $rows, 'status' ) );
		ksort( $counts );
		$parts = array();
		foreach ( $counts as $status => $n ) {
			$parts[] = "{$status}={$n}";
		}
		return array( 'Hosts: ' . count( $rows ) . ' tracked (' . implode( ', ', $parts ) . ')' );
	}

	/**
	 * Up to 20 paused or would-be-paused hosts.
	 *
	 * @param array<int, array<string, mixed>> $rows Host rows.
	 * @return string[]
	 */
	private function host_lines( array $rows ): array {
		$rows = array_filter( $rows, static fn( $row ) => in_array( $row['status'], array( 'paused', 'would_pause' ), true ) );
		usort( $rows, static fn( $a, $b ) => array( $b['last_error_at'], $a['host'] ) <=> array( $a['last_error_at'], $b['host'] ) );
		$lines = array();
		foreach ( array_slice( $rows, 0, self::MAX_HOSTS ) as $r ) {
			$last    = $r['last_error_at'] ? gmdate( 'Y-m-d H:i:s', $r['last_error_at'] ) . ' UTC' : 'never';
			$lines[] = "{$r['host']} | {$r['status']} | {$r['failures']} | {$last} | {$r['plugin']}";
		}
		return $lines;
	}

	/**
	 * Section 5.
	 *
	 * @param array<int, array<string, mixed>> $trips   Rows of Trips::recent().
	 * @param bool                             $missing Whether the table is missing.
	 * @return string[]
	 */
	private function trip_lines( array $trips, bool $missing ): array {
		if ( $missing ) {
			return array( 'Trip log: table missing' );
		}
		if ( ! $trips ) {
			return array( 'Trip log: empty' );
		}
		$lines = array( 'Trip log:' );
		foreach ( $trips as $t ) {
			$detail  = Normaliser::scrub( (string) $t['detail'] );
			$lines[] = "{$t['recorded_at']} UTC | {$t['host']} | {$t['event']} | {$detail} | {$t['plugin']}";
		}
		return $lines;
	}

	/**
	 * Section 6.
	 *
	 * @param array<int, array<string, mixed>> $rows    Host rows.
	 * @param Mode                             $mode    The mode.
	 * @param bool                             $missing Whether the log table failed verification.
	 * @return string[]
	 */
	private function problems( array $rows, Mode $mode, bool $missing ): array {
		$found = array();
		if ( $missing ) {
			$found[] = 'The trip log table failed verification. Fix: deactivate and activate the plugin.';
		}
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$folder = (string) strtok( (string) $file, '/' );
			if ( in_array( $folder, HostsScreen::OTHER_BLOCKERS, true ) ) {
				$found[] = "Another blocker is active: {$folder}. Two blockers can hide each other's results. Fix: use one.";
			}
		}
		if ( $this->blocks_external() ) {
			$found[] = 'WP_HTTP_BLOCK_EXTERNAL is on, so WordPress blocks outside calls itself. Fix: remove it from wp-config.php.';
		}
		$would = count( array_filter( $rows, static fn( $row ) => 'would_pause' === $row['status'] ) );
		if ( 'off' === $mode->current() && $would > 0 ) {
			$found[] = "Mode is off and {$would} hosts would be paused. Fix: choose a blocking mode under Settings.";
		}
		if ( ! $found ) {
			return array( 'Problems: none' );
		}
		return array_merge( array( 'Problems:' ), $found );
	}
}
