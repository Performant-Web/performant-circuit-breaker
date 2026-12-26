<?php
/**
 * The "Request log" tab on Tools → Circuit Breaker.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Plugin;

/**
 * SPEC F12, §9 component 15. Reads one page of the log and shows it, or says why it can't.
 */
final class RequestLogTab {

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
	public function __construct( array $plugin_names ) {
		$this->plugin_names = $plugin_names;
	}

	/**
	 * Prints the tab's body.
	 */
	public function render(): void {
		$table = new RequestLogTable( $this->plugin_names );
		$page  = Plugin::requests()->page( $table->current_page(), RequestLogTable::PER_PAGE );
		if ( is_wp_error( $page ) ) {
			$data = (array) $page->get_error_data();
			echo '<div class="notice notice-error inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: the database table's name. */
					__( 'The request log table %s could not be read. Deactivate and activate the plugin to try again.', 'performant-circuit-breaker' ),
					(string) ( $data['table'] ?? '' )
				)
			) . '</p></div>';
			return;
		}
		$table->load( $page['rows'], $page['total'] );
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( HostsScreen::SLUG ) . '"><input type="hidden" name="tab" value="requests">';
		$table->display();
		echo '</form>';
	}
}
