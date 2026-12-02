<?php
/**
 * Admin_Rest: the admin-only REST routes the React admin app calls.
 *
 * Every route lives under `consentinel/v1/admin/` and requires `manage_options`.
 * The handlers are thin: the save rules live in Admin_Service, the sentences in
 * Admin_View and Admin_Notices, the Cloud calls in Bridge and Bridge_Admin. A
 * service error (a WP_Error) is returned as-is, so REST turns its `status` into
 * the HTTP code and the app sees the real reason.
 *
 * The namespace is Consent::REST_NAMESPACE, the same one the public routes use.
 * It is the bridge's wire contract and is never renamed.
 *
 * @package Consentinel
 */

namespace Consentinel;

defined( 'ABSPATH' ) || exit;

class Admin_Rest {

	public static function register_routes(): void {
		$ns   = Consent::REST_NAMESPACE;
		$auth = [ self::class, 'can_manage' ];

		register_rest_route(
			$ns,
			'/admin/state',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_state' ],
				'permission_callback' => $auth,
			]
		);

		register_rest_route(
			$ns,
			'/admin/settings',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'save_settings' ],
				'permission_callback' => $auth,
				'args'                => [
					'settings' => self::arg( 'object', true, [ 'validate_callback' => [ self::class, 'validate_settings' ] ] ),
				],
			]
		);

		register_rest_route(
			$ns,
			'/admin/preview',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'preview' ],
				'permission_callback' => $auth,
				'args'                => [
					'settings' => self::arg( 'object', true, [ 'validate_callback' => [ self::class, 'validate_settings' ] ] ),
				],
			]
		);

		register_rest_route(
			$ns,
			'/admin/scan',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'get_scan' ],
					'permission_callback' => $auth,
				],
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'run_scan_route' ],
					'permission_callback' => $auth,
					'args'                => [
						'mode'      => self::arg( 'string', true, [ 'enum' => [ 'full', 'live' ] ] ),
						'scan_urls' => self::arg( 'array', false, [ 'items' => [ 'type' => 'string' ] ] ),
					],
				],
			]
		);

		register_rest_route(
			$ns,
			'/admin/scan/pages',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'save_pages' ],
				'permission_callback' => $auth,
				'args'                => [
					'scan_urls' => self::arg( 'array', true, [ 'items' => [ 'type' => 'string' ] ] ),
				],
			]
		);

		register_rest_route(
			$ns,
			'/admin/trackers',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'save_trackers' ],
				'permission_callback' => $auth,
				'args'                => [
					'tracker_overrides' => self::arg( 'object', false, [ 'validate_callback' => [ self::class, 'validate_string_map' ] ] ),
					'tracker_modes'     => self::arg( 'object', false, [ 'validate_callback' => [ self::class, 'validate_string_map' ] ] ),
				],
			]
		);

		register_rest_route(
			$ns,
			'/admin/log',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ self::class, 'get_log' ],
					'permission_callback' => $auth,
					'args'                => [
						'page'     => self::arg( 'integer', false, [ 'default' => 1, 'minimum' => 1 ] ),
						'per_page' => self::arg( 'integer', false, [ 'default' => 50, 'minimum' => 1, 'maximum' => 100 ] ),
					],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ self::class, 'clear_log' ],
					'permission_callback' => $auth,
				],
			]
		);

		register_rest_route(
			$ns,
			'/admin/uninstall',
			[
				'methods'             => 'POST',
				'callback'            => [ self::class, 'save_uninstall' ],
				'permission_callback' => $auth,
				'args'                => [
					'delete_data' => self::arg( 'boolean', true ),
				],
			]
		);

		register_rest_route(
			$ns,
			'/admin/cloud',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_cloud' ],
				'permission_callback' => $auth,
			]
		);

		foreach ( [
			'sync'          => 'cloud_sync',
			'refresh'       => 'cloud_refresh',
			'disconnect'    => 'cloud_disconnect',
			'dismiss-stale' => 'cloud_dismiss_stale',
		] as $path => $method ) {
			register_rest_route(
				$ns,
				'/admin/cloud/' . $path,
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, $method ],
					'permission_callback' => $auth,
				]
			);
		}
	}

	/**
	 * One declared arg: its schema type plus core's validator and sanitizer.
	 *
	 * Core runs `validate_callback` against the schema (type, enum, minimum,
	 * maximum, items), so the bounds are enforced by the callback declared here
	 * and not by anything the handler does afterward.
	 *
	 * @param string $type     Schema type.
	 * @param bool   $required Whether the arg must be present.
	 * @param array  $extra    More schema keys (enum, minimum, maximum, items, default).
	 */
	protected static function arg( string $type, bool $required, array $extra = [] ): array {
		return array_merge(
			[
				'type'              => $type,
				'required'          => $required,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'rest_sanitize_request_arg',
			],
			$extra
		);
	}

	/**
	 * Validate a settings object: the object itself, then the TYPE of every known
	 * key. Unknown keys are ignored, never an error. Runs before anything is
	 * written (and for the preview), so a hostile or buggy client gets a 400
	 * naming the key instead of an array stored as text or a PHP 8 TypeError.
	 *
	 * Booleans accept what Admin_Service::to_bool() reads (true/false, 0/1, and
	 * their string forms), because stored settings from older installs may hold
	 * those; the shipped client sends real booleans. A null switch is REFUSED:
	 * It is not an answer to "on or off?", and the bridged save once read it as
	 * off. A null string or number is still tolerated (and kept as stored).
	 *
	 * @param mixed            $value   The `settings` param.
	 * @param \WP_REST_Request $request The request.
	 * @param string           $param   The param name.
	 * @return true|\WP_Error
	 */
	public static function validate_settings( $value, $request, $param ) {
		$base = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $base ) {
			return $base;
		}
		$bad = static function ( string $key, string $why ) use ( $param ) {
			return new \WP_Error( 'rest_invalid_param', sprintf( '%s[%s] %s', $param, $key, $why ), [ 'status' => 400 ] );
		};
		foreach ( (array) $value as $key => $v ) {
			if ( in_array( $key, Admin_Service::STRING_KEYS, true ) && ! is_string( $v ) && null !== $v ) {
				return $bad( $key, 'must be a string.' );
			}
			if ( in_array( $key, Admin_Service::INT_KEYS, true ) && null !== $v ) {
				$whole = is_int( $v ) || ( is_float( $v ) && floor( $v ) === $v ) || ( is_string( $v ) && 1 === preg_match( '/^-?\d+$/', trim( $v ) ) );
				if ( ! $whole ) {
					return $bad( $key, 'must be a whole number.' );
				}
			}
			if ( in_array( $key, Admin_Service::BOOL_KEYS, true ) ) {
				$flag = is_bool( $v ) || in_array( $v, [ 0, 1, '0', '1', 'true', 'false', 'on', 'off' ], true );
				if ( ! $flag ) {
					return $bad( $key, 'must be true or false.' );
				}
			}
			if ( 'category_state' === $key ) {
				if ( ! is_array( $v ) ) {
					return $bad( $key, 'must be an object.' );
				}
				foreach ( $v as $cat => $state ) {
					if ( ! ( is_bool( $state ) || in_array( $state, [ 'on', 'off' ], true ) ) ) {
						return $bad( $key . '.' . $cat, "must be 'on', 'off' or a boolean." );
					}
				}
			}
		}
		return true;
	}

	/**
	 * Validate a tracker id => value map (`tracker_overrides`, `tracker_modes`):
	 * The object itself, then that every value is a string. An array or a
	 * number there used to reach the service's allow-list lookup, where an
	 * array is an illegal offset (a PHP 8 TypeError, so a 500) instead of a
	 * 400 naming the key. Which strings are allowed stays the service's rule.
	 *
	 * @param mixed            $value   The map.
	 * @param \WP_REST_Request $request The request.
	 * @param string           $param   The param name.
	 * @return true|\WP_Error
	 */
	public static function validate_string_map( $value, $request, $param ) {
		$base = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $base ) {
			return $base;
		}
		foreach ( (array) $value as $key => $v ) {
			if ( ! is_string( $v ) ) {
				return new \WP_Error( 'rest_invalid_param', sprintf( '%s[%s] must be a string.', $param, $key ), [ 'status' => 400 ] );
			}
		}
		return true;
	}

	/** Same capability as every legacy admin screen. */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Everything the app needs on first paint.
	 *
	 * Makes no request to Cloud: The Cloud state is built from the cached
	 * status only (Admin_View::cloud()), because this runs on every
	 * Consentinel screen load. The Cloud screen asks for a live status itself
	 * (GET /admin/cloud).
	 *
	 * @return array
	 */
	public static function state_data(): array {
		return [
			'settings' => Settings::get(),
			'options'  => [
				'fontPresets'   => consentinel_font_presets(),
				'categories'    => Admin_View::category_titles(),
				'blockingModes' => consentinel_blocking_modes(),
				'modes'         => Admin_View::mode_labels(),
			],
			'bridge'   => [
				'bridged'  => Bridge::is_bridged(),
				'locked'   => Bridge::frontend_locked(),
				'editable' => Admin_Service::LOCKED_EDITABLE,
			],
			'notices'  => Admin_Notices::collect(),
			'overview' => Admin_View::overview(),
			'cloud'    => Admin_View::cloud(),
		];
	}

	public static function get_state() {
		return rest_ensure_response( self::state_data() );
	}

	public static function save_settings( $request ) {
		$saved = Admin_Service::save_settings( (array) $request->get_param( 'settings' ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return rest_ensure_response(
			[
				'settings' => $saved,
				'notices'  => Admin_Notices::collect(),
				'overview' => Admin_View::overview(),
			]
		);
	}

	/**
	 * The banner markup for an UNSAVED draft. Runs the draft through the same
	 * sanitizer a save uses, so what is previewed is what would be stored, and
	 * never writes anything.
	 */
	public static function preview( $request ) {
		$clean = Admin_Service::sanitize_settings( (array) $request->get_param( 'settings' ), Settings::get() );
		return rest_ensure_response( [ 'html' => Admin::preview_html( $clean ) ] );
	}

	public static function get_scan() {
		return rest_ensure_response( Admin_View::scan() );
	}

	/**
	 * Save the page selection (only when the request carries one), then scan.
	 *
	 * A request that omits `scan_urls` must not clear the stored selection: the
	 * app may scan without having touched the page list.
	 */
	public static function run_scan_route( $request ) {
		if ( $request->has_param( 'scan_urls' ) ) {
			Admin_Service::save_scan_urls( $request->get_param( 'scan_urls' ) );
		}
		static::run_scan( (string) $request->get_param( 'mode' ) );
		return rest_ensure_response( Admin_View::scan() );
	}

	/** The scan itself, apart from the route so a test can observe the call. */
	protected static function run_scan( string $mode ): void {
		if ( 'live' === $mode ) {
			Scanner::run_live_check();
			return;
		}
		Scanner::run();
	}

	/** Save the page selection alone; the response is what was kept (off-host URLs are dropped). */
	public static function save_pages( $request ) {
		return rest_ensure_response( [ 'selected' => Admin_Service::save_scan_urls( $request->get_param( 'scan_urls' ) ) ] );
	}

	public static function save_trackers( $request ) {
		// The service assigns both maps, so an ABSENT arg must fall back to the
		// stored value, never to []: sending only one must not erase the other.
		$stored = Settings::get();
		$saved  = Admin_Service::save_tracker_overrides(
			$request->has_param( 'tracker_overrides' ) ? (array) $request->get_param( 'tracker_overrides' ) : (array) ( $stored['tracker_overrides'] ?? [] ),
			$request->has_param( 'tracker_modes' ) ? (array) $request->get_param( 'tracker_modes' ) : (array) ( $stored['tracker_modes'] ?? [] )
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return rest_ensure_response( Admin_View::scan() );
	}

	public static function get_log( $request ) {
		$page = Admin_Service::log_page( (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ) );
		return rest_ensure_response( array_merge( $page, [ 'meta' => Admin_View::log_meta( $page['total'] ) ] ) );
	}

	public static function clear_log() {
		$result = Admin_Service::clear_log();
		if ( 'held' === $result ) {
			return new \WP_Error(
				'consentinel_legal_hold',
				__( 'A Legal Hold is on for this site in Consentinel Cloud, so its consent log cannot be cleared until the hold is lifted.', 'consentinel-cookie-consent' ),
				[ 'status' => 409 ]
			);
		}
		if ( 'unconfirmed' === $result ) {
			return new \WP_Error(
				'consentinel_legal_hold_unconfirmed',
				__( 'Consentinel Cloud could not confirm whether a Legal Hold is on for this site, so the consent log was not cleared. Check the Cloud screen, then try again.', 'consentinel-cookie-consent' ),
				[ 'status' => 503 ]
			);
		}
		return rest_ensure_response(
			[
				'total' => 0,
				'meta'  => Admin_View::log_meta( 0 ),
			]
		);
	}

	public static function save_uninstall( $request ) {
		Admin_Service::save_uninstall_preference( (bool) $request->get_param( 'delete_data' ) );
		return rest_ensure_response( [ 'meta' => Admin_View::log_meta( (int) Admin_Service::log_page( 1, 1 )['total'] ) ] );
	}

	/**
	 * The Cloud screen's own status check, made when that screen opens. The one
	 * read route that may ask Cloud (through Bridge::cached_status(), so at most
	 * once per 2-minute cache); every other read uses the cached status alone.
	 */
	public static function get_cloud() {
		return rest_ensure_response( [ 'cloud' => Admin_View::cloud( true ) ] );
	}

	public static function cloud_sync() {
		$result = Bridge_Admin::sync_now();
		$toast  = Admin_View::toast_for_flags( [ 'consentinel_sync' => $result ] );
		// toast_for_flags() gives a failed sync the default tone, as the removed
		// admin-post toast printed it; the app reports a failure as an error,
		// with the same sentence.
		if ( 'failed' === $result && is_array( $toast ) ) {
			$toast['tone'] = 'error';
		}
		return rest_ensure_response(
			[
				'result' => $result,
				'toast'  => $toast,
				'cloud'  => Admin_View::cloud( true ),
			]
		);
	}

	/** "Check again": Drop the cached status, then ask Cloud for a fresh one. */
	public static function cloud_refresh() {
		Bridge::clear_status_cache();
		return rest_ensure_response( [ 'cloud' => Admin_View::cloud( true ) ] );
	}

	public static function cloud_disconnect() {
		Bridge::unbridge();
		return rest_ensure_response(
			[
				'cloud' => Admin_View::cloud(),
				'toast' => Admin_View::toast_for_flags( [ 'consentinel_bridge' => 'disconnected' ] ),
			]
		);
	}

	public static function cloud_dismiss_stale() {
		Bridge_Admin::dismiss_stale();
		return rest_ensure_response( [ 'notices' => Admin_Notices::collect() ] );
	}
}
