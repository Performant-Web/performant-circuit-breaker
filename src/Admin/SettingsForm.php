<?php
/**
 * The Settings section of Tools → Circuit Breaker.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;

/**
 * SPEC F2, F6. Saved by the script through POST /settings; WordPress's own controls (design-guidance 4, 12).
 */
final class SettingsForm {

	/**
	 * The mode.
	 *
	 * @var Mode
	 */
	private Mode $mode;

	/**
	 * The never-block policy.
	 *
	 * @var NeverBlock
	 */
	private NeverBlock $policy;

	/**
	 * Constructor.
	 *
	 * @param Mode       $mode   The mode.
	 * @param NeverBlock $policy The never-block policy.
	 */
	public function __construct( Mode $mode, NeverBlock $policy ) {
		$this->mode   = $mode;
		$this->policy = $policy;
	}

	/**
	 * Renders the section.
	 */
	public function render(): void {
		$lists = $this->policy->lists();
		echo '<h2>' . esc_html__( 'Settings', 'performant-circuit-breaker' ) . '</h2>';
		echo '<div id="perfbreaker-settings-notice" aria-live="polite"></div>';
		echo '<form id="perfbreaker-settings"><table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Blocking', 'performant-circuit-breaker' ) . '</th><td><fieldset>';
		$this->modes();
		echo '<p class="perfbreaker-chosen"><label for="perfbreaker-chosen">' . esc_html__( 'Chosen hosts, one per line', 'performant-circuit-breaker' ) . '</label><br>';
		echo '<textarea id="perfbreaker-chosen" name="chosen" rows="5" cols="50" class="code">' . esc_textarea( implode( "\n", $this->mode->chosen() ) ) . '</textarea></p>';
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="perfbreaker-never-block">' . esc_html__( 'Never block these hosts, one per line', 'performant-circuit-breaker' ) . '</label></th><td>';
		echo '<textarea id="perfbreaker-never-block" name="never_block" rows="5" cols="50" class="code">' . esc_textarea( implode( "\n", $lists['hosts'] ) ) . '</textarea></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Protected payment hosts', 'performant-circuit-breaker' ) . '</th><td>';
		$this->payment_hosts( $lists['unprotected'] );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Data', 'performant-circuit-breaker' ) . '</th><td>';
		printf(
			'<label><input type="checkbox" id="perfbreaker-keep-data" name="keep_data" value="1" aria-describedby="perfbreaker-keep-data-help"%s> %s</label>',
			checked( get_option( Lifecycle::KEEP_OPTION ), '1', false ),
			esc_html__( 'Keep the trip log when the plugin is deleted', 'performant-circuit-breaker' )
		);
		echo '<p class="description" id="perfbreaker-keep-data-help">' . esc_html__( 'Settings and host states are always removed.', 'performant-circuit-breaker' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'performant-circuit-breaker' ), 'primary', 'perfbreaker-save', true );
		echo '</form>';
	}

	/**
	 * The three mode radios.
	 */
	private function modes(): void {
		$labels = array(
			'off'    => __( 'Off: only watch (default)', 'performant-circuit-breaker' ),
			'all'    => __( 'Block failing hosts: all', 'performant-circuit-breaker' ),
			'chosen' => __( 'Block failing hosts: chosen hosts', 'performant-circuit-breaker' ),
		);
		foreach ( $labels as $value => $label ) {
			printf(
				'<label><input type="radio" name="mode" value="%s"%s> %s</label><br>',
				esc_attr( $value ),
				checked( $this->mode->current(), $value, false ),
				esc_html( $label )
			);
		}
	}

	/**
	 * One checkbox per payment host, ticked unless the owner unprotected it.
	 *
	 * @param string[] $unprotected Hosts the owner unprotected.
	 */
	private function payment_hosts( array $unprotected ): void {
		$hosts = $this->policy->payment_hosts();
		if ( array() === $hosts ) {
			echo '<p>' . esc_html__( 'No payment hosts are listed yet.', 'performant-circuit-breaker' ) . '</p>';
			return;
		}
		echo '<fieldset>';
		foreach ( $hosts as $host ) {
			printf(
				'<label><input type="checkbox" name="protected" value="%1$s"%2$s> %1$s</label><br>',
				esc_attr( $host ),
				checked( ! in_array( $host, $unprotected, true ), true, false )
			);
		}
		echo '</fieldset>';
	}
}
