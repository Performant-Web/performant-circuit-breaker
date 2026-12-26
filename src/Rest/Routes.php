<?php
/**
 * REST routes: Try now, Reset and settings (SPEC §9 REST).
 *
 * @package Performant\CircuitBreaker
 */

namespace Performant\CircuitBreaker\Rest;

use Performant\CircuitBreaker\Admin\HostRow;
use Performant\CircuitBreaker\Admin\RequestLogTable;
use Performant\CircuitBreaker\Host\Normaliser;
use Performant\CircuitBreaker\Lifecycle;
use Performant\CircuitBreaker\Loader\MuInstaller;
use Performant\CircuitBreaker\Plugin;
use Performant\CircuitBreaker\Policy\Mode;
use Performant\CircuitBreaker\Policy\NeverBlock;
use Performant\CircuitBreaker\Policy\PluginRules;
use Performant\CircuitBreaker\Request\Probe;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Every route needs manage_options (the loader routes: manage_network_plugins on a network);
 * core's cookie nonce (X-WP-Nonce) guards the rest.
 */
final class Routes {

	const NAMESPACE = 'performant-circuit-breaker/v1';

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
	 * Registers the routes.
	 */
	public function register(): void {
		$host_args = array(
			'host' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => static fn( $value ) => Normaliser::from_input( (string) $value ) ?? '',
			),
		);
		foreach ( array(
			'try'   => 'try_now',
			'reset' => 'reset',
		) as $action => $method ) {
			register_rest_route(
				self::NAMESPACE,
				'/hosts/(?P<host>[^/]+)/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $method ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $host_args,
				)
			);
		}

		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'settings' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'mode'              => array(
						'type' => 'string',
						'enum' => Mode::MODES,
					),
					'chosen'            => $this->list_arg( Mode::MAX_CHOSEN ),
					'never_block'       => $this->list_arg( NeverBlock::MAX_HOSTS ),
					'unprotected'       => $this->list_arg( NeverBlock::MAX_HOSTS ),
					'keep_data'         => array( 'type' => 'boolean' ),
					'shorten_timeout'   => array( 'type' => 'boolean' ),
					'shortened_timeout' => array( 'description' => 'Whole seconds, 1 to 10; checked in settings().' ),
					// The choices are checked by PluginRules, so a bad one answers perfbreaker_invalid_plugin_rules.
					'plugin_rules'      => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/requests',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'requests' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'page' => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		foreach ( array( 'install', 'remove' ) as $action ) {
			register_rest_route(
				self::NAMESPACE,
				'/loader/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'loader_' . $action ),
					'permission_callback' => array( MuInstaller::class, 'can_manage' ),
				)
			);
		}
	}

	/**
	 * GET /requests: one page of the request log, newest first.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function requests( WP_REST_Request $request ) {
		$per_page = RequestLogTable::PER_PAGE;
		$page     = Plugin::requests()->page( max( 1, (int) $request['page'] ), $per_page );
		if ( is_wp_error( $page ) ) {
			return new WP_Error( $page->get_error_code(), $page->get_error_message(), array( 'status' => 500 ) );
		}
		return new WP_REST_Response(
			array(
				'rows'  => $page['rows'],
				'total' => $page['total'],
				'pages' => (int) ceil( $page['total'] / $per_page ),
			)
		);
	}

	/**
	 * POST /loader/install.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function loader_install() {
		return $this->loader_answer( $this->loader->install() );
	}

	/**
	 * POST /loader/remove.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function loader_remove() {
		return $this->loader_answer( $this->loader->remove() );
	}

	/**
	 * The loader's status after an action, or the action's error.
	 *
	 * @param true|WP_Error $result The action's result.
	 * @return WP_REST_Response|WP_Error
	 */
	private function loader_answer( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( array( 'status' => $this->loader->status() ) );
	}

	/**
	 * Permission check for every route.
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * POST /hosts/<host>/try.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function try_now( WP_REST_Request $request ) {
		$host = $this->known_host( $request );
		if ( is_wp_error( $host ) ) {
			return $host;
		}
		$result = ( new Probe() )->try_now( $host );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'row'    => $this->row( $host ),
				'result' => $result,
			)
		);
	}

	/**
	 * POST /hosts/<host>/reset.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset( WP_REST_Request $request ) {
		$host = $this->known_host( $request );
		if ( is_wp_error( $host ) ) {
			return $host;
		}
		$row = self::reset_host( $host );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return new WP_REST_Response( array( 'row' => $row ) );
	}

	/**
	 * Closes a known host's circuit and fires perfbreaker_transition `reset`. Shared with WP-CLI.
	 * Takes the host's trial lock first, so a Reset never lands during a running trial.
	 *
	 * @param string $host Normalised host.
	 * @return array<string, mixed>|WP_Error The host's new row; 409 while a trial runs.
	 */
	public static function reset_host( string $host ) {
		$store = Plugin::store();
		if ( ! $store->acquire_lock( $host ) ) {
			return Probe::trial_running();
		}
		try {
			$record                  = $store->get( $host );
			$record['state']         = 'closed';
			$record['failures']      = array();
			$record['pause']         = 0;
			$record['opened_at']     = 0;
			$record['next_trial_at'] = 0;
			$record['changed_at']    = time();
			$store->put( $host, $record );

			do_action( 'perfbreaker_transition', $host, 'reset', $record );
		} finally {
			// Release on a throw too: a stuck lock blocks Reset and Try now for Store::LOCK_TTL.
			$store->release_lock( $host );
		}

		return HostRow::from_record( $host, $record );
	}

	/**
	 * POST /settings. All given fields are validated before any is saved.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function settings( WP_REST_Request $request ) {
		$mode   = new Mode();
		$policy = new NeverBlock();
		$lists  = $policy->lists();

		$input = array(
			'hosts'       => $request->has_param( 'never_block' ) ? $request['never_block'] : $lists['hosts'],
			'unprotected' => $request->has_param( 'unprotected' ) ? $request['unprotected'] : $lists['unprotected'],
		);
		$clean = $policy->sanitise( $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$rules = new PluginRules();
		if ( $request->has_param( 'plugin_rules' ) ) {
			$checked = $rules->validate( $request['plugin_rules'] );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		if ( $request->has_param( 'shortened_timeout' ) && ! Mode::valid_timeout( $request['shortened_timeout'] ) ) {
			return Mode::timeout_error();
		}

		// Mode::update() validates before it saves, and nothing has been saved yet.
		$saved = $mode->update(
			$request->has_param( 'mode' ) ? (string) $request['mode'] : $mode->current(),
			$request->has_param( 'chosen' ) ? (array) $request['chosen'] : null
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$mode->update_timeout(
			$request->has_param( 'shorten_timeout' ) ? (bool) $request['shorten_timeout'] : $mode->shorten_timeout(),
			$request->has_param( 'shortened_timeout' ) ? (int) $request['shortened_timeout'] : $mode->shortened_timeout()
		);
		$saved = $policy->save( $input );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( $request->has_param( 'plugin_rules' ) ) {
			$rules->save( $request['plugin_rules'] );
		}
		if ( $request->has_param( 'keep_data' ) ) {
			self::save_keep_data( (bool) $request['keep_data'] );
		}

		$mode   = new Mode();
		$policy = new NeverBlock();
		return new WP_REST_Response(
			array(
				'mode'              => $mode->current(),
				'chosen'            => $mode->chosen(),
				'shorten_timeout'   => $mode->shorten_timeout(),
				'shortened_timeout' => $mode->shortened_timeout(),
				'never_block'       => $policy->lists()['hosts'],
				'unprotected'       => $policy->lists()['unprotected'],
				'plugin_rules'      => (object) ( new PluginRules() )->stored(),
				'keep_data'         => '1' === get_option( Lifecycle::KEEP_OPTION ),
			)
		);
	}

	/**
	 * Saves "keep data": '1' when on, no option when off (SPEC §9 Data, §14).
	 *
	 * @param bool $keep Whether uninstall keeps the trip log.
	 */
	private static function save_keep_data( bool $keep ): void {
		if ( $keep ) {
			update_option( Lifecycle::KEEP_OPTION, '1', false );
			return;
		}
		delete_option( Lifecycle::KEEP_OPTION );
	}

	/**
	 * The request's host when valid and known; otherwise the error.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string|WP_Error
	 */
	private function known_host( WP_REST_Request $request ) {
		return self::known_host_name( (string) $request['host'] );
	}

	/**
	 * A typed host when valid and known; otherwise the error. Shared with WP-CLI.
	 *
	 * @param string $input Host as typed or already normalised.
	 * @return string|WP_Error
	 */
	public static function known_host_name( string $input ) {
		$host = Normaliser::from_input( $input ) ?? '';
		if ( '' === $host ) {
			return new WP_Error( 'perfbreaker_invalid_host', __( 'That is not a valid host name.', 'performant-circuit-breaker' ), array( 'status' => 400 ) );
		}
		if ( ! isset( Plugin::store()->all()[ $host ] ) ) {
			return new WP_Error( 'perfbreaker_unknown_host', __( 'This host has not been seen.', 'performant-circuit-breaker' ), array( 'status' => 404 ) );
		}

		return $host;
	}

	/**
	 * A host's row from its current record.
	 *
	 * @param string $host Normalised host.
	 * @return array<string, mixed>
	 */
	private function row( string $host ): array {
		return HostRow::from_record( $host, Plugin::store()->get( $host ) );
	}

	/**
	 * Schema for a list of host strings.
	 *
	 * @param int $max Most entries.
	 * @return array<string, mixed>
	 */
	private function list_arg( int $max ): array {
		return array(
			'type'     => 'array',
			'maxItems' => $max,
			'items'    => array( 'type' => 'string' ),
		);
	}
}
