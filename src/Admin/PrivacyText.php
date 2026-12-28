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
		return __( 'This site uses Performant Circuit Breaker to watch the calls it makes to outside services. For each call it stores the host name, the name of the plugin that made the call, when it was made, how long it took and its result. For a failure it also stores the error text, with any web address removed. It stores nothing about visitors or users and sends nothing off this site. It keeps these records for 30 days and no more than 1,000 rows of each kind, unless a developer changes those limits.', 'performant-circuit-breaker' );
	}
}
