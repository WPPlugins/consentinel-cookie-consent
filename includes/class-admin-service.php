<?php
/**
 * Admin_Service — every admin write and read, in one testable place.
 *
 * The admin screens used to carry their own save rules inside `Admin`'s POST
 * handlers, which could only be reached through a rendered page. The rules live
 * here instead, as static methods with no output and no redirects, so a REST
 * route and a unit test call exactly the code the screen relies on.
 *
 * The rule bodies were MOVED from class-admin.php, not rewritten. Where a rule
 * has a reason, its comment travels with it.
 *
 * @package Consentinel
 */

namespace Consentinel;

defined( 'ABSPATH' ) || exit;

class Admin_Service {

	/**
	 * Settings that are plain on/off switches. A key listed here that is ABSENT
	 * from a save keeps its stored value: a client that forgets to send one must
	 * never silently turn off blocking.
	 */
	const BOOL_KEYS = [ 'trust_proxy', 'banner_enabled', 'auto_block', 'output_buffer_gating', 'google_consent_mode', 'floating_button', 'show_branding', 'show_preferences' ];

	/** Settings whose value is a string. A non-string here is refused by the route and ignored by the sanitizer. */
	const STRING_KEYS = [
		'mode', 'banner_position', 'banner_layout', 'banner_box_align', 'banner_button_case',
		'accent_color', 'banner_bg_color', 'banner_border_color', 'banner_title_color', 'banner_text_color',
		'banner_font', 'banner_font_custom', 'privacy_url', 'terms_url', 'cookie_policy_url',
		'banner_title', 'banner_message', 'do_not_sell_text',
	];

	/** Settings whose value is a whole number. */
	const INT_KEYS = [ 'banner_font_size', 'banner_title_size', 'banner_radius', 'banner_button_radius', 'consent_lifetime', 'log_retention_months' ];

	/**
	 * Which settings remain editable while Cloud owns the frontend: Bridge's
	 * list of host-resource switches, not a copy of it (see
	 * Bridge::LOCAL_TOGGLES).
	 */
	const LOCKED_EDITABLE = Bridge::LOCAL_TOGGLES;

	/**
	 * Is the local config-authoring surface locked because Cloud drives the
	 * frontend? Guarded so a load order that has not reached Bridge fails open
	 * to "local", exactly as the old call sites did.
	 */
	protected static function locked(): bool {
		return class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked();
	}

	protected static function locked_error(): \WP_Error {
		return new \WP_Error(
			'consentinel_locked',
			__( 'Managed by Consentinel Cloud — change this in the Cloud dashboard.', 'consentinel-cookie-consent' ),
			[ 'status' => 403 ]
		);
	}

	/**
	 * Clean a settings payload against the stored settings.
	 *
	 * A key PRESENT in $input follows the rule the Settings form always used
	 * (a present but empty title still falls back to the default title, an
	 * invalid color to the default color). A key ABSENT from $input keeps
	 * $current, for every field: Each BOOL_KEYS entry, and each STRING_KEYS and
	 * INT_KEYS entry. Unknown keys are never copied from $input.
	 *
	 * @param array $input   Raw payload.
	 * @param array $current Stored settings (Settings::get()).
	 */
	public static function sanitize_settings( array $input, array $current ): array {
		$defaults = Settings::defaults();
		$clean    = $current;

		// DEFENSE IN DEPTH: A non-scalar value (an array, an object, null) for a
		// key that holds a scalar is treated as ABSENT, so the stored value stands
		// (see the absent-field loop below) and it never reaches esc_url_raw(),
		// sanitize_text_field() or wp_kses_post() (a TypeError on PHP 8, or an
		// array stored as text). The route refuses arrays and objects with a 400
		// first; this covers any other caller.
		foreach ( array_merge( self::STRING_KEYS, self::INT_KEYS, self::BOOL_KEYS ) as $key ) {
			if ( array_key_exists( $key, $input ) && ! is_scalar( $input[ $key ] ) ) {
				unset( $input[ $key ] );
			}
		}

		// Falls back to what is ALREADY STORED, never to a hardcoded value.
		// This line used to default to 'auto', which is how sites reached the
		// geolocated mode without anyone choosing it — it contradicted
		// Settings::defaults()['mode'] = 'optin'. Substituting 'optin' instead
		// would be safe-direction but would still silently retighten a site the
		// operator deliberately set to 'optout'. Preserving can only ever yield a
		// value that was already stored, or the documented default.
		$stored_mode                  = (string) ( $current['mode'] ?? '' ) ?: 'optin';
		$clean['mode']                = in_array( $input['mode'] ?? '', [ 'auto', 'optin', 'optout' ], true ) ? $input['mode'] : $stored_mode;
		$clean['banner_position']     = in_array( $input['banner_position'] ?? '', [ 'top', 'bottom' ], true ) ? $input['banner_position'] : 'bottom';
		$clean['banner_layout']       = in_array( $input['banner_layout'] ?? '', [ 'bar', 'box' ], true ) ? $input['banner_layout'] : 'bar';
		$clean['banner_box_align']    = in_array( $input['banner_box_align'] ?? '', [ 'left', 'center', 'right' ], true ) ? $input['banner_box_align'] : 'right';
		$clean['accent_color']        = sanitize_hex_color( $input['accent_color'] ?? '' ) ?: $defaults['accent_color'];
		$clean['banner_bg_color']     = sanitize_hex_color( $input['banner_bg_color'] ?? '' ) ?: $defaults['banner_bg_color'];
		$clean['banner_border_color'] = sanitize_hex_color( $input['banner_border_color'] ?? '' ) ?: $defaults['banner_border_color'];
		$clean['banner_title_color']  = sanitize_hex_color( $input['banner_title_color'] ?? '' ) ?: $defaults['banner_title_color'];
		$clean['banner_text_color']   = sanitize_hex_color( $input['banner_text_color'] ?? '' ) ?: $defaults['banner_text_color'];
		// Typography & shape.
		$clean['banner_font']          = array_key_exists( (string) ( $input['banner_font'] ?? '' ), consentinel_font_presets() ) ? $input['banner_font'] : 'system';
		$custom_font                   = preg_replace( '/[^A-Za-z0-9 ,\-\'"]/', '', (string) ( $input['banner_font_custom'] ?? '' ) );
		$clean['banner_font_custom']   = mb_substr( trim( (string) $custom_font ), 0, 200 );
		$clean['banner_font_size']     = min( 24, max( 11, (int) ( $input['banner_font_size'] ?? 14 ) ) );
		$clean['banner_title_size']    = min( 40, max( 14, (int) ( $input['banner_title_size'] ?? 19 ) ) );
		$clean['banner_radius']        = min( 40, max( 0, (int) ( $input['banner_radius'] ?? 12 ) ) );
		$clean['banner_button_radius'] = min( 40, max( 0, (int) ( $input['banner_button_radius'] ?? 8 ) ) );
		$clean['banner_button_case']   = ( ( $input['banner_button_case'] ?? 'none' ) === 'uppercase' ) ? 'uppercase' : 'none';
		// show_decline is no longer rendered as a control (A8) and is no longer
		// honored by the frontend. It is carried through from the STORED value
		// rather than read from $input: with the checkbox gone, an unchecked-box
		// read would silently rewrite every site's stored value to false on the
		// next save. Inert today either way, but a false stored under a field
		// that once meant "hide the reject button" is a trap for whoever reads
		// this row next.
		$clean['show_decline']         = ! empty( $current['show_decline'] );
		$clean['privacy_url']          = esc_url_raw( $input['privacy_url'] ?? '' );
		$clean['terms_url']            = esc_url_raw( $input['terms_url'] ?? '' );
		$clean['cookie_policy_url']    = esc_url_raw( $input['cookie_policy_url'] ?? '' );
		$clean['banner_title']         = sanitize_text_field( $input['banner_title'] ?? '' ) ?: $defaults['banner_title'];
		$clean['banner_message']       = wp_kses_post( $input['banner_message'] ?? '' ) ?: $defaults['banner_message'];
		$clean['do_not_sell_text']     = sanitize_text_field( $input['do_not_sell_text'] ?? '' ) ?: $defaults['do_not_sell_text'];
		$clean['consent_lifetime']     = max( 1, (int) ( $input['consent_lifetime'] ?? 180 ) );
		$clean['log_retention_months'] = min( 24, max( 1, (int) ( $input['log_retention_months'] ?? 24 ) ) );

		// An ABSENT field keeps what is stored, exactly as an absent switch does
		// below. Each rule above falls back to a default when its key is missing,
		// which was harmless while the only caller was a form that always sent
		// every field. A partial payload is not hypothetical: The Cloud-managed
		// Settings view sends only the two host switches, and when it is saved
		// on a site that is no longer bridged (disconnected in another tab, a
		// soft revert, an unpublish), that payload reaches this function. It
		// used to reset the banner copy, colors, layout, policy links, retention
		// and consent lifetime to their defaults and answer "Saved."
		// A PRESENT field still follows its rule above, unchanged. A non-scalar
		// value was made absent at the top of this function, so it keeps the
		// stored value too. `mode` is left to its own rule, which already falls
		// back to the stored mode.
		foreach ( array_merge( self::STRING_KEYS, self::INT_KEYS ) as $key ) {
			if ( 'mode' !== $key && ! array_key_exists( $key, $input ) && array_key_exists( $key, $current ) ) {
				$clean[ $key ] = $current[ $key ];
			}
		}

		// Switches: present means the operator chose it; absent means they did
		// not say, so the stored value stands.
		foreach ( self::BOOL_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$clean[ $key ] = self::to_bool( $input[ $key ] );
			}
		}

		// Categories: only known keys, and strictly-necessary can never be off.
		$state = (array) ( $current['category_state'] ?? [] );
		if ( isset( $input['category_state'] ) && is_array( $input['category_state'] ) ) {
			foreach ( consentinel_category_labels() as $cat => $label ) {
				if ( array_key_exists( $cat, $input['category_state'] ) && is_scalar( $input['category_state'][ $cat ] ) ) {
					$state[ $cat ] = self::to_bool( $input['category_state'][ $cat ] ) ? 'on' : 'off';
				}
			}
		}
		$state['necessary']      = 'on'; // always on
		$clean['category_state'] = $state;

		return $clean;
	}

	/** Boolean semantics of a settings switch: '1' | 'true' | 'on' | true. */
	protected static function to_bool( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		$raw = strtolower( trim( (string) $v ) );
		return in_array( $raw, [ '1', 'true', 'on' ], true );
	}

	/**
	 * Save settings from a payload.
	 *
	 * @param array $input Raw payload.
	 * @return array|\WP_Error The stored settings, or a 403 when a bridged site is asked to change a Cloud-owned key.
	 */
	public static function save_settings( array $input ) {
		if ( self::locked() ) {
			// A stale tab or hand-built request must not write a Cloud-owned key.
			// Refused WHOLE: a partial write would leave the caller believing the
			// rest was saved.
			if ( array_diff( array_keys( $input ), self::LOCKED_EDITABLE ) ) {
				return self::locked_error();
			}
			$current = Settings::get();
			foreach ( self::LOCKED_EDITABLE as $key ) {
				// A null or non-scalar value is NOT a choice, so the stored value
				// stands, the same rule sanitize_settings() applies. Without this,
				// `{"auto_block": null}` reached to_bool() as false and switched
				// off server-side gating on a bridged site.
				if ( array_key_exists( $key, $input ) && is_scalar( $input[ $key ] ) ) {
					$current[ $key ] = self::to_bool( $input[ $key ] );
				}
			}
			Settings::save( $current );
			return Settings::get();
		}

		Settings::save( self::sanitize_settings( $input, Settings::get() ) );
		return Settings::get();
	}

	/**
	 * Save per-tracker categories and blocking modes.
	 *
	 * Bridged + published: Cloud owns these (same predicate as the Settings
	 * lock, spec §4). Without the refusal a hand-crafted or stale request could
	 * overwrite tracker_overrides/tracker_modes even though
	 * Frontend::block_rules() never reads them while bridged — the exact
	 * silent-no-op the lock exists to prevent.
	 *
	 * @param array $overrides tracker id => category.
	 * @param array $modes     tracker id => blocking mode.
	 * @return array|\WP_Error The stored settings, or the locked error.
	 */
	public static function save_tracker_overrides( array $overrides, array $modes ) {
		if ( self::locked() ) {
			return self::locked_error();
		}
		$current = Settings::get();
		$cats    = consentinel_category_labels();

		// A value that is not a string is skipped, like an unknown category or
		// mode: An array is an illegal array offset below (a TypeError on PHP 8).
		// The route refuses it with a 400 first; this covers any other caller.
		$clean_overrides = [];
		foreach ( $overrides as $tracker_id => $cat ) {
			if ( ! is_string( $cat ) ) {
				continue;
			}
			$tracker_id = sanitize_key( $tracker_id );
			if ( isset( $cats[ $cat ] ) ) {
				$clean_overrides[ $tracker_id ] = $cat;
			}
		}
		$clean_modes = [];
		$valid_modes = consentinel_blocking_modes();
		foreach ( $modes as $tracker_id => $mode ) {
			if ( ! is_string( $mode ) ) {
				continue;
			}
			$tracker_id = sanitize_key( $tracker_id );
			if ( isset( $valid_modes[ $mode ] ) ) {
				$clean_modes[ $tracker_id ] = $mode;
			}
		}

		$current['tracker_overrides'] = $clean_overrides;
		$current['tracker_modes']     = $clean_modes;
		Settings::save( $current );
		return Settings::get();
	}

	/**
	 * Keep only well-formed, same-site URLs. The same-host restriction both
	 * matches intent (we only scan this site) and prevents the live check
	 * being pointed at internal/cloud-metadata endpoints (SSRF).
	 *
	 * The host check itself is Scanner::is_same_host() — the single
	 * implementation shared with Scanner's own target-list assembly, so
	 * this admin-facing sanitizer and the live check it feeds can't
	 * silently diverge on what counts as "same site".
	 */
	public static function sanitize_scan_urls( $raw ): array {
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$out       = [];
		foreach ( (array) $raw as $u ) {
			$u = esc_url_raw( (string) $u );
			if ( ! $u || ! Scanner::is_same_host( $u, $home_host ) ) {
				continue;
			}
			$out[ $u ] = $u; // dedupe by URL
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return array_values( $out );
	}

	/**
	 * Save just the page selection (used by the scan/live-check actions so
	 * "pick pages, then Scan" works in one click without touching overrides).
	 * Not Cloud-owned, so it is never locked.
	 *
	 * @return array The stored list.
	 */
	public static function save_scan_urls( $raw ): array {
		$current              = Settings::get();
		$current['scan_urls'] = self::sanitize_scan_urls( $raw );
		Settings::save( $current );
		return $current['scan_urls'];
	}

	/**
	 * Published pages/posts offered as live-check targets. Capped for the UI.
	 */
	public static function discover_pages(): array {
		// `suppress_filters` is deliberately NOT passed. get_posts() already
		// defaults it to true, so stating it explicitly changed nothing except
		// trip WordPressVIPMinimum's prohibition on an explicit `true`;
		// behavior is identical to before (2026-08-12). Passing `false` would
		// be a real change — it would let multilingual plugins filter this list
		// to the current language — and is an open question, not an oversight.
		$posts = get_posts(
			[
				'post_type'      => [ 'page', 'post' ],
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			]
		);
		$out   = [];
		foreach ( $posts as $p ) {
			$url = get_permalink( $p );
			if ( $url ) {
				$out[] = [
					'url'   => $url,
					'title' => get_the_title( $p ) ?: $url,
					'type'  => $p->post_type,
				];
			}
		}
		return $out;
	}

	/**
	 * Persist the "destroy consent data on uninstall" opt-in.
	 *
	 * Stored as its own option rather than inside `consentinel_settings` — see
	 * the reasoning in includes/uninstall-runner.php. Written as the exact
	 * string '1' because that is the only value
	 * consentinel_uninstall_should_delete_data() accepts as an affirmative;
	 * unchecked deletes the option entirely rather than storing a falsy value,
	 * so the absent state and the "no" state are the same state.
	 */
	public static function save_uninstall_preference( bool $delete ): bool {
		require_once CONSENTINEL_DIR . 'includes/uninstall-runner.php';

		if ( $delete ) {
			update_option( CONSENTINEL_DELETE_DATA_OPTION, '1', false );
		} else {
			delete_option( CONSENTINEL_DELETE_DATA_OPTION );
		}
		return consentinel_uninstall_should_delete_data();
	}

	/**
	 * Empty the consent log, unless a Legal Hold says to keep it.
	 *
	 * Same rule as uninstall, through the same function
	 * (consentinel_legal_hold_state()): While Consentinel Cloud reports a hold,
	 * or a connected site cannot get an answer from Cloud, nothing is deleted.
	 *
	 * @return string 'cleared', or the hold state that stopped it: 'held' or
	 *                'unconfirmed'.
	 */
	public static function clear_log(): string {
		require_once CONSENTINEL_DIR . 'includes/uninstall-runner.php';
		$hold = consentinel_legal_hold_state();
		if ( 'none' !== $hold ) {
			return $hold;
		}
		global $wpdb;
		$table = $wpdb->prefix . Consent::LOG_TABLE;
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		return 'cleared';
	}

	/**
	 * One page of the consent log, newest first. A page past the end is a normal
	 * answer (no rows, the true total), not an error.
	 *
	 * @return array{total:int, page:int, per_page:int, rows:array}
	 */
	public static function log_page( int $page, int $per_page ): array {
		global $wpdb;
		$table    = $wpdb->prefix . Consent::LOG_TABLE;
		$per_page = min( 100, max( 1, $per_page ) );
		$page     = max( 1, $page );
		$offset   = ( $page - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$found = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at, ip_hash, method, choices, jurisdiction, gpc, gpc_signal FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
				$table,
				$per_page,
				$offset
			),
			ARRAY_A
		);

		$rows = [];
		foreach ( (array) $found as $r ) {
			$rows[] = [
				'id'           => (int) $r['id'],
				'created_at'   => (string) $r['created_at'],
				'jurisdiction' => (string) $r['jurisdiction'],
				'method'       => (string) $r['method'],
				'choices'      => json_decode( (string) $r['choices'], true ) ?: [],
				// NULL stays null: not reported, never "no".
				'gpc'          => null === $r['gpc'] ? null : (bool) (int) $r['gpc'],
				'gpc_signal'   => null === $r['gpc_signal'] ? null : (bool) (int) $r['gpc_signal'],
				'ip_hash'      => (string) $r['ip_hash'],
			];
		}

		return [
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'rows'     => $rows,
		];
	}

	/** Consent records written in the last $days days. */
	public static function consent_count_since( int $days ): int {
		global $wpdb;
		$table  = $wpdb->prefix . Consent::LOG_TABLE;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 0, $days ) * 86400 );
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own consent-log table has no WordPress API; a cached count would report a stale figure on the screen that shows when consent last arrived.
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at >= %s', $table, $cutoff )
		);
	}
}
