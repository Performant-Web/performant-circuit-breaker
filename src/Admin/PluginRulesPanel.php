<?php
/**
 * The Plugin rules panel of Tools → Circuit Breaker.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Policy\PluginRules;

/**
 * SPEC F14, §9 component 21. Lists the plugins seen making outside calls, plus any plugin with a rule.
 * Saved by the script through POST /settings (plugin_rules). No queries of its own: it gets the host records.
 */
final class PluginRulesPanel {

	/**
	 * The host records, by host.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $records;

	/**
	 * The rules.
	 *
	 * @var PluginRules
	 */
	private PluginRules $rules;

	/**
	 * Constructor.
	 *
	 * @param array<string, array<string, mixed>> $records The host records.
	 * @param PluginRules                         $rules   The rules.
	 */
	public function __construct( array $records, PluginRules $rules ) {
		$this->records = $records;
		$this->rules   = $rules;
	}

	/**
	 * The choices' labels.
	 *
	 * @return array<string, string>
	 */
	public static function choices(): array {
		return array(
			'none'  => __( 'No rule', 'performant-circuit-breaker' ),
			'never' => __( 'Never block its calls', 'performant-circuit-breaker' ),
			'pause' => __( 'Pause its calls to a failing host', 'performant-circuit-breaker' ),
		);
	}

	/**
	 * Renders the panel.
	 */
	public function render(): void {
		$stored = $this->rules->stored();
		$seen   = $this->seen();
		$names  = array_unique( array_merge( $seen, array_keys( $stored ) ) );
		sort( $names, SORT_STRING );

		echo '<h2>' . esc_html__( 'Plugin rules', 'performant-circuit-breaker' ) . '</h2>';
		echo '<p>' . esc_html__( 'WordPress.org, your own site, payment hosts and your never-block list are never blocked, whatever the rule.', 'performant-circuit-breaker' )
			. ' <a href="' . esc_url( HostsTable::GUIDE ) . '">' . esc_html__( 'Learn more', 'performant-circuit-breaker' ) . '</a></p>';
		echo '<div id="perfbreaker-rules-notice" aria-live="polite"></div>';
		if ( array() === $names ) {
			echo '<p>' . esc_html__( 'Plugins appear here after their first outside call.', 'performant-circuit-breaker' ) . '</p>';
			return;
		}

		echo '<form id="perfbreaker-plugin-rules"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Plugin', 'performant-circuit-breaker' )
			. '</th><th scope="col">' . esc_html__( 'Rule', 'performant-circuit-breaker' ) . '</th></tr></thead><tbody>';
		foreach ( $names as $name ) {
			$this->row( $name, $stored[ $name ] ?? 'none', ! in_array( $name, $seen, true ) );
		}
		echo '</tbody></table>';
		submit_button( __( 'Save plugin rules', 'performant-circuit-breaker' ), 'primary', 'perfbreaker-save-rules', true );
		echo '</form>';
	}

	/**
	 * One row.
	 *
	 * @param string $name   Plugin folder name.
	 * @param string $choice The current rule.
	 * @param bool   $absent True when no host record names the plugin.
	 */
	private function row( string $name, string $choice, bool $absent ): void {
		$id = 'perfbreaker-rule-' . $name;
		echo '<tr data-plugin="' . esc_attr( $name ) . '"><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $name ) . '</label>';
		if ( $absent ) {
			echo '<br><span class="description">' . esc_html__( 'Not seen lately', 'performant-circuit-breaker' ) . '</span>';
		}
		echo '</th><td><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( self::choices() as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $choice, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		if ( $absent ) {
			echo ' <button type="button" class="button-link perfbreaker-remove-rule">' . esc_html__( 'Remove rule', 'performant-circuit-breaker' ) . '</button>';
		}
		echo '</td></tr>';
	}

	/**
	 * The distinct plugin folders the host records name.
	 *
	 * @return string[]
	 */
	private function seen(): array {
		$seen = array();
		foreach ( $this->records as $record ) {
			$plugin = $record['plugin'] ?? '';
			if ( is_string( $plugin ) && '' !== $plugin ) {
				$seen[ $plugin ] = true;
			}
		}
		return array_map( 'strval', array_keys( $seen ) );
	}
}
