<?php
/**
 * The Early loader section of Tools → Circuit Breaker.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Loader\MuInstaller;

/**
 * SPEC F7. The buttons call POST /loader/install and /loader/remove through the screen's script.
 */
final class EarlyLoaderSection {

	/**
	 * The early-loader installer.
	 *
	 * @var MuInstaller
	 */
	private MuInstaller $loader;

	/**
	 * Constructor.
	 *
	 * @param MuInstaller $loader The early-loader installer.
	 */
	public function __construct( MuInstaller $loader ) {
		$this->loader = $loader;
	}

	/**
	 * The strings the script needs to redraw the section.
	 *
	 * @return array<string, string>
	 */
	public function script_strings(): array {
		return array(
			'path'      => $this->loader->path(),
			'install'   => __( 'Install early loader', 'performant-circuit-breaker' ),
			'remove'    => __( 'Remove', 'performant-circuit-breaker' ),
			/* translators: %s: the loader file's path. */
			'installed' => __( 'Installed at %s', 'performant-circuit-breaker' ),
		);
	}

	/**
	 * Renders the section.
	 */
	public function render(): void {
		$status = $this->loader->status();
		echo '<h2>' . esc_html__( 'Early loader', 'performant-circuit-breaker' ) . '</h2>';
		echo '<div id="perfbreaker-loader" data-status="' . esc_attr( $status ) . '">';
		echo '<p>' . esc_html__( 'Circuit Breaker starts with your other plugins, so calls made before then are not seen. The early loader starts it first.', 'performant-circuit-breaker' ) . '</p>';
		echo '<div id="perfbreaker-loader-notice" aria-live="polite"></div>';
		echo '<div id="perfbreaker-loader-body">';
		$this->body( $status );
		echo '</div></div>';
	}

	/**
	 * The part that depends on the status.
	 *
	 * @param string $status The loader's status.
	 */
	private function body( string $status ): void {
		$path    = '<code>' . esc_html( $this->loader->path() ) . '</code>';
		$buttons = MuInstaller::can_manage();
		if ( 'missing' === $status ) {
			if ( $buttons ) {
				echo '<p><button type="button" class="button perfbreaker-loader-action" data-action="install">' . esc_html__( 'Install early loader', 'performant-circuit-breaker' ) . '</button></p>';
			}
			return;
		}
		if ( 'installed' === $status ) {
			/* translators: %s: the loader file's path. */
			echo '<p>' . sprintf( esc_html__( 'Installed at %s', 'performant-circuit-breaker' ), $path ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $path is escaped above.
			if ( $buttons ) {
				echo '<p><button type="button" class="button perfbreaker-loader-action" data-action="remove">' . esc_html__( 'Remove', 'performant-circuit-breaker' ) . '</button></p>';
			}
			return;
		}
		if ( 'foreign' === $status ) {
			/* translators: %s: the loader file's path. */
			echo '<p>' . sprintf( esc_html__( 'Another file is at %s. Circuit Breaker won\'t change it.', 'performant-circuit-breaker' ), $path ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $path is escaped above.
			return;
		}
		echo '<div class="notice notice-warning inline"><p>';
		/* translators: %s: the loader file's path. */
		printf( esc_html__( 'The mu-plugins folder is not writable. To install the early loader by hand, create %s with this content:', 'performant-circuit-breaker' ), $path ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $path is escaped above.
		echo '</p></div>';
		echo '<textarea readonly rows="16" cols="80" class="large-text code" aria-label="' . esc_attr__( 'Early loader file contents', 'performant-circuit-breaker' ) . '">' . esc_textarea( $this->loader->contents() ) . '</textarea>';
	}
}
