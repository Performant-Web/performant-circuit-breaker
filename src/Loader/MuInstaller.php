<?php
/**
 * The early loader: one file in mu-plugins that starts the plugin before other plugins (SPEC F7).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Loader;

use WP_Error;

/**
 * SPEC §9 component 12. Writes, checks and removes `mu-plugins/performant-circuit-breaker-loader.php`.
 *
 * The uninstall file loads this file on its own, possibly on an old PHP: no PHP 8 syntax here.
 */
final class MuInstaller {

	const FILE   = 'performant-circuit-breaker-loader.php';
	const MARKER = 'Performant Circuit Breaker early loader';

	/**
	 * The mu-plugins folder.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Constructor.
	 *
	 * @param string $dir The mu-plugins folder; WPMU_PLUGIN_DIR when empty.
	 */
	public function __construct( $dir = '' ) {
		$this->dir = untrailingslashit( '' !== $dir ? $dir : WPMU_PLUGIN_DIR );
	}

	/**
	 * The loader file's full path.
	 */
	public function path(): string {
		return $this->dir . '/' . self::FILE;
	}

	/**
	 * Who may install or remove it: a file in mu-plugins runs on every site of a network.
	 */
	public static function can_manage(): bool {
		return current_user_can( is_multisite() ? 'manage_network_plugins' : 'manage_options' );
	}

	/**
	 * One of `missing`, `installed`, `foreign` or `unwritable`.
	 */
	public function status(): string {
		$path = $this->path();
		if ( file_exists( $path ) ) {
			return $this->is_ours( $path ) ? 'installed' : 'foreign';
		}
		return $this->folder_writable() ? 'missing' : 'unwritable';
	}

	/**
	 * Writes the file. Never overwrites a file that isn't ours.
	 *
	 * @return true|WP_Error
	 */
	public function install() {
		$status = $this->status();
		if ( 'foreign' === $status || 'unwritable' === $status ) {
			return $this->error( $status );
		}
		if ( ! is_dir( $this->dir ) && ! wp_mkdir_p( $this->dir ) ) {
			return $this->error( 'unwritable' );
		}
		$filesystem = $this->filesystem();
		if ( null === $filesystem || ! $filesystem->put_contents( $this->path(), $this->contents(), FS_CHMOD_FILE ) ) {
			return $this->error( 'unwritable' );
		}
		return true;
	}

	/**
	 * Deletes the file when it is ours.
	 *
	 * @return true|WP_Error
	 */
	public function remove() {
		$status = $this->status();
		if ( 'foreign' === $status ) {
			return $this->error( $status );
		}
		if ( 'installed' === $status ) {
			wp_delete_file( $this->path() );
			if ( file_exists( $this->path() ) ) {
				return $this->error( 'unwritable' );
			}
		}
		return true;
	}

	/**
	 * The file's contents: it boots the plugin at once, only while the plugin is active.
	 */
	public function contents(): string {
		$basename = plugin_basename( PERFBREAKER_FILE );
		$lines    = array(
			'<?php',
			'/**',
			' * ' . self::MARKER,
			' *',
			' * Written by the Performant Circuit Breaker plugin. It does nothing while the plugin is inactive.',
			' * Remove it from Tools > Circuit Breaker, or delete this file.',
			' *',
			' * @package Performant\CircuitBreaker',
			' */',
			'',
			"if ( ! defined( 'ABSPATH' ) ) {",
			'	exit;',
			'}',
			'',
			'call_user_func(',
			'	function () {',
			'		$basename = ' . var_export( $basename, true ) . ';', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP string literal.
			'		$main     = ' . var_export( PERFBREAKER_FILE, true ) . ';', // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP string literal.
			"		\$active   = in_array( \$basename, (array) get_option( 'active_plugins', array() ), true );",
			'		if ( ! $active && is_multisite() ) {',
			"			\$network = (array) get_site_option( 'active_sitewide_plugins', array() );",
			'			$active  = isset( $network[ $basename ] );',
			'		}',
			'		if ( ! $active || ! file_exists( $main ) ) {',
			'			return;',
			'		}',
			'		include_once $main;',
			"		if ( class_exists( '\\\\Performant\\\\CircuitBreaker\\\\Plugin' ) ) {",
			'			\\Performant\\CircuitBreaker\\Plugin::boot();',
			'		}',
			'	}',
			');',
			'',
		);
		return implode( "\n", $lines );
	}

	/**
	 * Whether the file at a path carries our marker near its top.
	 *
	 * @param string $path The file.
	 */
	private function is_ours( $path ): bool {
		$head = is_file( $path ) && is_readable( $path ) ? file_get_contents( $path, false, null, 0, 512 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The top of a local file.
		return is_string( $head ) && false !== strpos( $head, ' * ' . self::MARKER );
	}

	/**
	 * Whether the folder, or the nearest folder above it that exists, can be written.
	 */
	private function folder_writable(): bool {
		$dir = $this->dir;
		while ( ! file_exists( $dir ) ) {
			$parent = dirname( $dir );
			if ( $parent === $dir ) {
				return false;
			}
			$dir = $parent;
		}
		return is_dir( $dir ) && wp_is_writable( $dir );
	}

	/**
	 * WP_Filesystem, when it can write directly; null otherwise (we never ask for FTP details).
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private function filesystem() {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( 'direct' !== get_filesystem_method( array(), $this->dir ) || ! WP_Filesystem( false, $this->dir ) ) {
			return null;
		}
		global $wp_filesystem;
		return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}

	/**
	 * The error for a status we can't act on.
	 *
	 * @param string $status `foreign` or `unwritable`.
	 */
	private function error( $status ): WP_Error {
		$message = 'foreign' === $status
			/* translators: %s: the loader file's path. */
			? __( 'Another file is at %s. Circuit Breaker won\'t change it.', 'performant-circuit-breaker' )
			/* translators: %s: the loader file's path. */
			: __( 'The mu-plugins folder is not writable, so %s could not be changed.', 'performant-circuit-breaker' );

		return new WP_Error(
			'perfbreaker_loader_' . $status,
			sprintf( $message, $this->path() ),
			array(
				'status' => 409,
				'path'   => $this->path(),
			)
		);
	}
}
