<?php
/**
 * The hosts table on Tools → Circuit Breaker.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * SPEC F5. A native list table of HostRow rows: paused first, then would-be-paused, then the rest.
 */
final class HostsTable extends \WP_List_Table {

	const PER_PAGE = 50;
	const GUIDE    = 'https://performantweb.com/guides/performant-circuit-breaker/';
	const ORDER    = array(
		'paused'      => 0,
		'would_pause' => 1,
	);

	/**
	 * Plugin names keyed by folder.
	 *
	 * @var array<string, string>
	 */
	private array $plugin_names;

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $plugin_names Plugin names keyed by folder.
	 */
	public function __construct( array $plugin_names = array() ) {
		$this->plugin_names = $plugin_names;
		parent::__construct(
			array(
				'singular' => 'host',
				'plural'   => 'hosts',
				'ajax'     => false,
				'screen'   => 'tools_page_performant-circuit-breaker',
			)
		);
	}

	/**
	 * The columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'host'       => __( 'Host', 'performant-circuit-breaker' ),
			'status'     => __( 'Status', 'performant-circuit-breaker' ),
			'last_error' => __( 'Last error', 'performant-circuit-breaker' ),
			'plugin'     => __( 'Calling plugin', 'performant-circuit-breaker' ),
			'actions'    => __( 'Actions', 'performant-circuit-breaker' ),
		);
	}

	/**
	 * Builds and sorts the rows for the current page.
	 *
	 * @param array<string, array<string, mixed>> $records Stored records keyed by host.
	 * @param NeverBlock|null                     $policy  The never-block policy.
	 * @param Mode|null                           $mode    The mode.
	 */
	public function load( array $records, ?NeverBlock $policy = null, ?Mode $mode = null ): void {
		$policy = $policy ?? new NeverBlock();
		$mode   = $mode ?? new Mode();
		$rows   = array();
		foreach ( $records as $host => $record ) {
			$rows[] = HostRow::from_record( (string) $host, (array) $record, $policy, $mode );
		}
		usort( $rows, array( self::class, 'compare' ) );

		$total = count( $rows );
		$page  = $this->get_pagenum();
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
		$this->items           = array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'host' );
	}

	/**
	 * Sort order: status group, then latest error first, then host name.
	 *
	 * @param array<string, mixed> $a Row.
	 * @param array<string, mixed> $b Row.
	 */
	public static function compare( array $a, array $b ): int {
		return array( self::ORDER[ $a['status'] ] ?? 2, $b['last_error_at'], $a['host'] )
			<=> array( self::ORDER[ $b['status'] ] ?? 2, $a['last_error_at'], $b['host'] );
	}

	/**
	 * The empty state (F5 criterion 3).
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No outside calls recorded yet. Circuit Breaker watches every call made through the WordPress HTTP API and lists each host here after its first call.', 'performant-circuit-breaker' );
	}

	/**
	 * One row, with the host on it for the script.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return void
	 */
	public function single_row( $item ) {
		printf( '<tr data-host="%s">', esc_attr( $item['host'] ) );
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * Any other column.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'host':
				return '<strong>' . esc_html( $item['host'] ) . '</strong>';
			case 'status':
				return $this->status_cell( $item );
			case 'last_error':
				return $this->error_cell( $item );
			case 'plugin':
				return esc_html( $this->plugin_name( $item['plugin'] ) );
			case 'actions':
				return $this->actions_cell( $item );
		}
		return '';
	}

	/**
	 * The status label, with the cause and fix for a paused or would-be-paused host.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	private function status_cell( array $item ): string {
		$html = '<span class="perfbreaker-status">' . esc_html( self::status_label( $item ) ) . '</span>';
		if ( ! empty( $item['shortened'] ) ) {
			$html .= ' <span class="perfbreaker-shortened description">' . esc_html__( 'Timeout shortened', 'performant-circuit-breaker' ) . '</span>';
		}
		if ( isset( self::ORDER[ $item['status'] ] ) ) {
			$html .= '<p class="description perfbreaker-cause">' . esc_html( self::cause( $item ) )
				. ' <a href="' . esc_url( self::GUIDE ) . '">' . esc_html__( 'Learn more', 'performant-circuit-breaker' ) . '</a></p>';
		}
		return $html;
	}

	/**
	 * The status label for a row.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	public static function status_label( array $item ): string {
		switch ( $item['status'] ) {
			case 'paused':
				/* translators: %s: the time the next trial call is due. */
				return sprintf( __( 'Paused until %s', 'performant-circuit-breaker' ), wp_date( (string) get_option( 'time_format' ), (int) $item['next_trial_at'] ) );
			case 'would_pause':
				return __( 'Would be paused', 'performant-circuit-breaker' );
			case 'never_blocked':
				return __( 'Never blocked', 'performant-circuit-breaker' );
		}
		return __( 'Watching', 'performant-circuit-breaker' );
	}

	/**
	 * The cause and fix line.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	public static function cause( array $item ): string {
		$text = 'paused' === $item['status']
			/* translators: %d: how many calls failed in a row. */
			? __( 'This host failed %d times in a row. Calls to it are paused to keep pages fast. Fix: check the service\'s status page, or add it to the never-block list.', 'performant-circuit-breaker' )
			/* translators: %d: how many calls failed in a row. */
			: __( 'This host failed %d times in a row. Calls to it would be paused to keep pages fast. Fix: check the service\'s status page, or add it to the never-block list.', 'performant-circuit-breaker' );
		return sprintf( $text, (int) $item['failures'] );
	}

	/**
	 * The last error and how long ago.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	private function error_cell( array $item ): string {
		if ( '' === $item['last_error'] ) {
			return esc_html__( 'None', 'performant-circuit-breaker' );
		}
		/* translators: %s: a span of time, such as "5 mins". */
		$ago = sprintf( __( '%s ago', 'performant-circuit-breaker' ), human_time_diff( (int) $item['last_error_at'] ) );
		return esc_html( $item['last_error'] ) . '<br><span class="description">' . esc_html( $ago ) . '</span>';
	}

	/**
	 * Try now on every row; Reset on paused and would-be-paused rows.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	private function actions_cell( array $item ): string {
		$html = '<button type="button" class="button perfbreaker-action" data-action="try">' . esc_html__( 'Try now', 'performant-circuit-breaker' ) . '</button>';
		if ( isset( self::ORDER[ $item['status'] ] ) ) {
			$html .= ' <button type="button" class="button perfbreaker-action" data-action="reset">' . esc_html__( 'Reset', 'performant-circuit-breaker' ) . '</button>';
		}
		return $html;
	}

	/**
	 * The plugin's name, else its folder, else "unknown".
	 *
	 * @param string $folder Plugin folder.
	 */
	private function plugin_name( string $folder ): string {
		if ( '' === $folder ) {
			return __( 'unknown', 'performant-circuit-breaker' );
		}
		return $this->plugin_names[ $folder ] ?? $folder;
	}
}
