<?php
/**
 * Tools → Circuit Breaker: the hosts, the blocking mode and the never-block lists.
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Admin;

use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Loader\MuInstaller;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\Policy\PluginRules;
use Performant\CircuitBreaker\Rest\Routes;

/**
 * SPEC F5, F7, F9, §9 component 10, §11. Order: the F9 notice, warnings, the table, Settings, then Early loader.
 */
final class HostsScreen {

	const SLUG = 'performant-circuit-breaker';
	const TAB  = 'requests';

	/**
	 * Other plugins that block outside calls (SPEC §11), by folder.
	 */
	const OTHER_BLOCKERS = array( 'http-requests-manager', 'reqlock', 'netshield-blocker', 'blackswan-block-external-request' );

	/**
	 * The screen's hook suffix, once added.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * The early-loader installer.
	 *
	 * @var MuInstaller
	 */
	private MuInstaller $loader;

	/**
	 * Constructor.
	 *
	 * @param MuInstaller|null $loader The early-loader installer; the one for WPMU_PLUGIN_DIR when null.
	 */
	public function __construct( ?MuInstaller $loader = null ) {
		$this->loader = $loader ?? new MuInstaller();
	}

	/**
	 * Hooks the menu entry.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
	}

	/**
	 * Adds the one submenu under Tools, and its script on this screen only.
	 */
	public function add_menu(): void {
		$hook = add_management_page(
			__( 'Circuit Breaker', 'performant-circuit-breaker' ),
			__( 'Circuit Breaker', 'performant-circuit-breaker' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
		if ( is_string( $hook ) ) {
			$this->hook = $hook;
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		}
	}

	/**
	 * Loads the script on this screen only (design-guidance 8).
	 *
	 * @param string $hook_suffix The current screen's hook.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( $hook_suffix !== $this->hook ) {
			return;
		}
		wp_enqueue_script( 'perfbreaker-hosts-screen', plugins_url( 'assets/hosts-screen.js', PERFBREAKER_FILE ), array( 'wp-api-fetch', 'wp-a11y' ), PERFBREAKER_VERSION, true );
		wp_localize_script(
			'perfbreaker-hosts-screen',
			'perfbreakerScreen',
			array(
				'path'             => '/' . Routes::NAMESPACE,
				'trying'           => __( 'Trying…', 'performant-circuit-breaker' ),
				'saved'            => __( 'Settings saved.', 'performant-circuit-breaker' ),
				'rulesSaved'       => __( 'Plugin rules saved.', 'performant-circuit-breaker' ),
				'none'             => __( 'None', 'performant-circuit-breaker' ),
				'labels'           => array(
					'watching'      => __( 'Watching', 'performant-circuit-breaker' ),
					'would_pause'   => __( 'Would be paused', 'performant-circuit-breaker' ),
					'never_blocked' => __( 'Never blocked', 'performant-circuit-breaker' ),
					/* translators: %s: the time the next trial call is due. */
					'paused'        => __( 'Paused until %s', 'performant-circuit-breaker' ),
				),
				'copied'           => __( 'Diagnostics copied.', 'performant-circuit-breaker' ),
				'timeoutSaved'     => __( 'Timeout settings saved.', 'performant-circuit-breaker' ),
				'timeoutShortened' => __( 'Timeout shortened', 'performant-circuit-breaker' ),
				'justNow'          => __( 'just now', 'performant-circuit-breaker' ),
				'loader'           => ( new EarlyLoaderSection( $this->loader ) )->script_strings(),
			)
		);
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-circuit-breaker' ), 403 );
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		// The screen's own options, not autoloaded, in one query (SPEC §10: at most 6).
		wp_prime_option_caches( array( Mode::OPTION, NeverBlock::OPTION, Lifecycle::KEEP_OPTION ) );
		$plugins = get_plugins();
		$policy  = new NeverBlock();
		$mode    = new Mode();
		$names   = self::names_by_folder( $plugins );
		$tab     = $this->current_tab();

		echo '<div class="wrap"><h1>' . esc_html__( 'Circuit Breaker', 'performant-circuit-breaker' ) . '</h1>';
		$this->tabs( $tab );
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Calls made with raw cURL, SDKs with their own client, or from the browser are not seen.', 'performant-circuit-breaker' ) . '</p></div>';
		if ( self::TAB === $tab ) {
			( new RequestLogTab( $names ) )->render();
			echo '</div>';
			return;
		}
		$table   = new HostsTable( $names );
		$records = Plugin::store()->all();
		$table->load( $records, $policy, $mode );
		foreach ( $this->warnings( $plugins ) as $warning ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $warning ) . '</p></div>';
		}
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		$table->display();
		echo '</form>';
		( new SettingsForm( $mode, $policy ) )->render();
		( new PluginRulesPanel( $records, new PluginRules(), $mode ) )->render();
		( new EarlyLoaderSection( $this->loader ) )->render();
		$this->diagnostics( new Diagnostics( $records, $mode, $policy ) );
		echo '</div>';
	}

	/**
	 * The tab asked for: the request log, or the hosts by default.
	 */
	private function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only view switch, sanitised below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return self::TAB === $tab ? self::TAB : 'hosts';
	}

	/**
	 * Core's tab strip (design-guidance 12).
	 *
	 * @param string $current The current tab.
	 */
	private function tabs( string $current ): void {
		$tabs = array(
			'hosts'   => __( 'Hosts', 'performant-circuit-breaker' ),
			self::TAB => __( 'Request log', 'performant-circuit-breaker' ),
		);
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Circuit Breaker sections', 'performant-circuit-breaker' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				array_filter(
					array(
						'page' => self::SLUG,
						'tab'  => 'hosts' === $key ? '' : $key,
					)
				),
				admin_url( 'tools.php' )
			);
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( $url ),
				$key === $current ? ' nav-tab-active' : '',
				$key === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * The Diagnostics section: the text in a read-only box and a Copy button (CORE C8).
	 *
	 * @param Diagnostics $diagnostics The text builder.
	 */
	private function diagnostics( Diagnostics $diagnostics ): void {
		echo '<h2>' . esc_html__( 'Diagnostics', 'performant-circuit-breaker' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this when you ask for help. It holds no personal data and no full addresses.', 'performant-circuit-breaker' ) . '</p>';
		echo '<p><label class="screen-reader-text" for="perfbreaker-diagnostics">' . esc_html__( 'Diagnostics', 'performant-circuit-breaker' ) . '</label>';
		echo '<textarea id="perfbreaker-diagnostics" class="large-text code" rows="12" readonly>' . esc_textarea( $diagnostics->text() ) . '</textarea></p>';
		echo '<p><button type="button" class="button" id="perfbreaker-copy">' . esc_html__( 'Copy diagnostics', 'performant-circuit-breaker' ) . '</button></p>';
	}

	/**
	 * The warnings that apply now.
	 *
	 * @param array<string, array<string, string>> $plugins Installed plugins, from get_plugins().
	 * @return string[]
	 */
	private function warnings( array $plugins ): array {
		$warnings = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$folder = strtok( (string) $file, '/' );
			if ( in_array( $folder, self::OTHER_BLOCKERS, true ) ) {
				$name       = $plugins[ $file ]['Name'] ?? $folder;
				$warnings[] = sprintf(
					/* translators: %s: the other plugin's name. */
					__( '%s also blocks outside calls. Two blockers can hide each other\'s results.', 'performant-circuit-breaker' ),
					$name
				);
			}
		}
		if ( (int) get_option( Lifecycle::VERSION_OPTION, 0 ) < Lifecycle::DB_VERSION ) {
			$warnings[] = __( 'The trip log table could not be created. Deactivate and activate the plugin to try again.', 'performant-circuit-breaker' );
		}
		return $warnings;
	}

	/**
	 * Plugin names keyed by folder.
	 *
	 * @param array<string, array<string, string>> $plugins Installed plugins, from get_plugins().
	 * @return array<string, string>
	 */
	private static function names_by_folder( array $plugins ): array {
		$names = array();
		foreach ( $plugins as $file => $data ) {
			if ( str_contains( $file, '/' ) ) {
				$names[ (string) strtok( $file, '/' ) ] = (string) ( $data['Name'] ?? '' );
			}
		}
		return array_filter( $names );
	}
}
