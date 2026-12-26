<?php
/**
 * The request log's list table.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * SPEC F12. A native list table of Requests::page() rows, newest first.
 */
final class RequestLogTable extends \WP_List_Table {

	const PER_PAGE = 50;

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
				'singular' => 'request',
				'plural'   => 'requests',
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
			'host'     => __( 'Host', 'performant-circuit-breaker' ),
			'plugin'   => __( 'Calling plugin', 'performant-circuit-breaker' ),
			'time'     => __( 'Time', 'performant-circuit-breaker' ),
			'duration' => __( 'Duration', 'performant-circuit-breaker' ),
			'result'   => __( 'Result', 'performant-circuit-breaker' ),
		);
	}

	/**
	 * The page number being shown.
	 */
	public function current_page(): int {
		return $this->get_pagenum();
	}

	/**
	 * Sets the rows of the current page.
	 *
	 * @param array<int, array<string, mixed>> $rows  Rows from Requests::page().
	 * @param int                              $total All rows in the log.
	 */
	public function load( array $rows, int $total ): void {
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
		$this->items           = $rows;
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'host' );
	}

	/**
	 * The empty state (F12 criterion 6).
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No outside calls recorded yet. Calls made through the WordPress HTTP API are listed here from now on.', 'performant-circuit-breaker' );
	}

	/**
	 * A cell.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'host':
				return '<strong>' . esc_html( (string) $item['host'] ) . '</strong>';
			case 'plugin':
				return esc_html( $this->plugin_name( (string) $item['plugin'] ) );
			case 'time':
				$stamp = (int) strtotime( $item['recorded_at'] . ' UTC' );
				return esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stamp ) );
			case 'duration':
				/* translators: %d: milliseconds. */
				return null === $item['duration_ms'] ? '–' : esc_html( sprintf( __( '%d ms', 'performant-circuit-breaker' ), (int) $item['duration_ms'] ) );
			case 'result':
				return esc_html( self::result_label( (string) $item['result'] ) );
		}
		return '';
	}

	/**
	 * What a stored result means.
	 *
	 * @param string $result Status code, failure reason or 'blocked'.
	 */
	public static function result_label( string $result ): string {
		if ( ctype_digit( $result ) ) {
			/* translators: %s: HTTP status code. */
			return sprintf( __( 'HTTP %s', 'performant-circuit-breaker' ), $result );
		}
		switch ( $result ) {
			case 'blocked':
				return __( 'Blocked, no network call', 'performant-circuit-breaker' );
			case 'timeout':
				return __( 'Timed out', 'performant-circuit-breaker' );
			case 'timeout_shortened':
				return __( 'Timeout, shortened', 'performant-circuit-breaker' );
			case 'connect':
				return __( 'Connection failed', 'performant-circuit-breaker' );
			case 'dns':
				return __( 'DNS lookup failed', 'performant-circuit-breaker' );
			case 'tls':
				return __( 'TLS error', 'performant-circuit-breaker' );
		}
		return __( 'Transport error', 'performant-circuit-breaker' );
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
