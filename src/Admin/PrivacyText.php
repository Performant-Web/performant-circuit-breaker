<?php
/**
 * The privacy policy suggestion text (SPEC §13, CORE C13).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

/**
 * Adds our paragraph to Settings → Privacy's policy guide. No exporter or eraser: no person is identified (SPEC §13).
 */
final class PrivacyText {

	/**
	 * Hooks the text onto admin_init, the only time core accepts it.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add' ) );
	}

	/**
	 * Adds the suggestion text.
	 */
	public static function add(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Performant Circuit Breaker', '<p>' . esc_html( self::text() ) . '</p>' );
	}

	/**
	 * The text, shared with readme.txt's Privacy section.
	 */
	public static function text(): string {
		return __( 'This site uses Performant Circuit Breaker to watch the calls it makes to outside services. It stores the names of those services, how often calls to them failed, the error text with any web address removed, and the name of the plugin that made the call. It stores nothing about visitors or users, sends nothing off this site, and keeps its log of failures for 30 days at most.', 'performant-circuit-breaker' );
	}
}
