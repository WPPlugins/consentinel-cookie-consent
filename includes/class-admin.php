<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin {

	const PAGE_SLUG = 'consentinel';

	/**
	 * Inline-only style handle carrying the top-level menu icon CSS.
	 *
	 * Registered with a `false` $src — core's documented shape for a handle
	 * that exists solely to carry inline CSS and prints no <link>. It cannot
	 * ride the `consentinel-admin` handle instead: that one is enqueued only on
	 * Consentinel's own screen, and the menu icon has to paint on every admin
	 * screen the menu appears on, which is all of them.
	 */
	const MENU_ICON_HANDLE = 'consentinel-menu-icon';

	/**
	 * Top-level menu placement. String keys (not floats) are deliberate: PHP
	 * truncates a float array key to an int, which would collide with a core
	 * menu slot — WordPress itself stores add_menu_page() positions as string
	 * keys for the same reason. '80.842' drops Consentinel just below Settings
	 * (position 80); the separator sits one increment above so it always renders
	 * immediately over the item, opening the plugin's own section.
	 */
	const MENU_POSITION      = '80.842';
	const SEPARATOR_POSITION = '80.841';

	const TABS = [
		'settings' => 'Consent mode & Banner',
		'scan'     => 'Tracker scan results',
		'log'      => 'Consent log',
		'cloud'    => 'Cloud',
	];

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'menu_icon_css' ] );
		add_action( 'admin_init', [ $this, 'redirect_legacy_url' ] );
		add_action( 'admin_init', [ $this, 'maybe_handle_post' ] );
		add_action( 'current_screen', [ $this, 'suppress_unrelated_admin_notices' ], 100 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'wp_ajax_consentinel_toggle', [ $this, 'ajax_toggle' ] );
	}

	/**
	 * Keep the Consentinel workspace free of unrelated plugin marketing and
	 * licence nags. This applies only to our own top-level page: urgent
	 * Consentinel bridge notices are immediately registered again below, and
	 * every other wp-admin screen keeps WordPress's normal notice behaviour.
	 *
	 * @param \WP_Screen $screen Current wp-admin screen.
	 * @return void
	 */
	public function suppress_unrelated_admin_notices( $screen ): void {
		if ( ! $screen || 'toplevel_page_' . self::PAGE_SLUG !== $screen->id ) {
			return;
		}

		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );

		// These are Consentinel's own safety and bridge-lifecycle notices. The
		// page renders ordinary save feedback itself as a compact toast.
		add_action( 'admin_notices', [ Bridge_Admin::class, 'render_notices' ] );
		add_action( 'admin_notices', [ Bridge_Admin::class, 'render_severance_notice' ] );
		add_action( 'admin_notices', [ Bridge_Admin::class, 'render_stale_notice' ] );
		// Asset staleness belongs on this list for the same reason as the bridge
		// notices: it reports that visitors may be running a banner script whose
		// controls silently do nothing. Registered in Asset_Version::hooks(),
		// which runs before this screen-level suppression, so without this line
		// the notice would appear on every OTHER admin screen and vanish on
		// Consentinel's own — the one place an operator would look for it.
		add_action( 'admin_notices', [ Asset_Version::class, 'render_notice' ] );
		// Same reason again, and the reason it is spelled out twice: a notice
		// saying consent records are NOT BEING SAVED must appear on the screen
		// where someone investigating an empty consent log is standing. Without
		// this line it renders on every other admin screen and vanishes here.
		add_action( 'admin_notices', [ Consent_Health::class, 'render_notice' ] );
		// And a third time, for the loudest one of all: a second copy of this
		// plugin is installed and loaded inert. It is registered by the BAILING
		// copy in consentinel.php, before any class exists, so it is a plain
		// named function rather than a class callable — and function_exists is
		// the whole condition, since the function is only ever defined when
		// there IS a duplicate.
		if ( function_exists( 'consentinel_duplicate_install_notice' ) ) {
			add_action( 'admin_notices', 'consentinel_duplicate_install_notice' );
		}
	}

	public function menu(): void {
		add_menu_page(
			__( 'Consentinel', 'consentinel-cookie-consent' ),
			__( 'Consentinel', 'consentinel-cookie-consent' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render' ],
			'none',                 // icon is painted on ::before by menu_icon_css()
			self::MENU_POSITION
		);

		// Divider that opens Consentinel's section. WordPress renders any $menu
		// row whose class list contains 'wp-menu-separator' as a divider; the
		// extra 'separator-sli' class tags this vendor's section. Its capability
		// matches the page's so the divider is hidden from users who can't reach
		// Consentinel — no orphaned line.
		global $menu;
		$menu[ self::SEPARATOR_POSITION ] = [ '', 'manage_options', 'consentinel-separator', '', 'wp-menu-separator separator-sli' ];
	}

	/**
	 * Paint the top-level menu icon.
	 *
	 * WordPress only recolors dashicon and base64-SVG menu icons to the admin
	 * color scheme; a plain SVG (or the mark's default black fill) would sit
	 * near-invisible on the dark menu. So the item registers with icon 'none'
	 * and the shield is masked onto .wp-menu-image::before here, painted with
	 * background-color:currentColor. WordPress already sets that pseudo-element's
	 * color per state, so the icon tracks resting / hover / current exactly like
	 * a native menu icon. Reuses the same SVG banner.css masks for the modal
	 * heading. Enqueued on every admin screen, because that is every screen the
	 * menu shows on — not only Consentinel's own page.
	 *
	 * Delivered through wp_add_inline_style() rather than an echoed <style>
	 * block: WordPress.org's automated review flagged the printed tag under the
	 * "use wp_enqueue commands" guideline (2026-08-24), and it was right to.
	 * The bytes are unchanged; only the emission mechanism is.
	 */
	public function menu_icon_css(): void {
		wp_register_style( self::MENU_ICON_HANDLE, false, [], CONSENTINEL_VERSION );
		wp_enqueue_style( self::MENU_ICON_HANDLE );
		wp_add_inline_style( self::MENU_ICON_HANDLE, self::menu_icon_inline_css() );
	}

	/**
	 * The menu icon CSS itself, as a string.
	 *
	 * Separated from the enqueue so a test can assert on the declarations
	 * directly instead of capturing output — the mask URL and the selector are
	 * the two things that silently stop painting if either drifts, and neither
	 * raises an error when it does.
	 */
	public static function menu_icon_inline_css(): string {
		$icon = esc_url( CONSENTINEL_URL . 'assets/img/consentinel-icon-black.svg' );
		$mask = 'url("' . $icon . '") no-repeat center / 20px auto';

		// Fill the .wp-menu-image box (36x34, or 30 tall when folded) exactly and
		// zero WordPress's default 7px vertical padding on this pseudo-element —
		// that padding is what pushed the masked icon below center. mask-position
		// then centers the mark in the box at every menu width.
		return '#adminmenu #toplevel_page_' . esc_attr( self::PAGE_SLUG ) . ' .wp-menu-image::before {'
			. 'content:"";'
			. 'display:block;'
			. 'box-sizing:border-box;'
			. 'width:100%;'
			. 'height:100%;'
			. 'margin:0;'
			. 'padding:0;'
			. 'background-color:currentColor;'
			. '-webkit-mask:' . $mask . ';'
			. 'mask:' . $mask . ';'
			. '}'
			// Core renders a separator as an empty 11px gap (5px row + 6px margin)
			// with no rule, so the section break above Consentinel is easy to
			// miss. Draw a hairline on our own separator only — currentColor is
			// the menu's text color, so it follows every admin color scheme
			// (white-on-dark by default, dark-on-light for "Light"), and the
			// opacity keeps it a divider rather than a menu item.
			. '#adminmenu li.wp-menu-separator.separator-sli div.separator{'
			. 'border-top:1px solid currentColor;'
			. 'opacity:.2;'
			. '}';
	}

	/**
	 * Keep old bookmarks working. Until 0.2.55 the screen lived under Settings at
	 * options-general.php?page=consentinel; it is now a top-level admin.php page.
	 * WordPress does not forward the old URL on its own (it would just render
	 * General Settings, or a permission error), so a saved link or emailed deep
	 * link would break. Forward it, preserving the tab and any other query args.
	 */
	public function redirect_legacy_url(): void {
		global $pagenow;
		if ( 'options-general.php' !== $pagenow
			|| sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) !== self::PAGE_SLUG // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check; this method only decides which screen to render.
			|| ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$args = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing redirect.
		unset( $args['page'] );
		wp_safe_redirect( admin_url( 'admin.php?' . http_build_query( array_merge( [ 'page' => self::PAGE_SLUG ], $args ) ) ) );
		exit;
	}

	public function enqueue( $hook ): void {
		if ( $hook !== 'toplevel_page_' . self::PAGE_SLUG ) {
			return;
		}
		// Note: the live banner preview is styled by a self-contained block in
		// admin.css (mirroring banner.css), NOT by enqueuing banner.css here —
		// banner.css carries a global `button { border: inherit }` reset that
		// would leak onto real wp-admin buttons on this screen.
		wp_enqueue_style(
			'consentinel-admin',
			CONSENTINEL_URL . 'assets/css/admin.css',
			[],
			CONSENTINEL_VERSION
		);
		wp_enqueue_script(
			'consentinel-admin',
			CONSENTINEL_URL . 'assets/js/admin.js',
			[],
			CONSENTINEL_VERSION,
			true
		);
		wp_localize_script(
			'consentinel-admin',
			'ConsentinelAdmin',
			[
				'nonce' => wp_create_nonce( 'consentinel_ajax' ),
				'i18n'  => [
					'saving' => __( 'Saving…', 'consentinel-cookie-consent' ),
					'saved'  => __( 'Saved', 'consentinel-cookie-consent' ),
					'error'  => __( 'Save failed', 'consentinel-cookie-consent' ),
				],
			]
		);
		wp_enqueue_script(
			'consentinel-admin-preview',
			CONSENTINEL_URL . 'assets/js/admin-preview.js',
			[],
			CONSENTINEL_VERSION,
			true
		);
		wp_localize_script(
			'consentinel-admin-preview',
			'ConsentinelPreview',
			[
				'labels' => [
					'privacy' => __( 'Privacy policy', 'consentinel-cookie-consent' ),
					'cookie'  => __( 'Cookie policy', 'consentinel-cookie-consent' ),
					'terms'   => __( 'Terms of Use', 'consentinel-cookie-consent' ),
				],
			]
		);
	}

	/**
	 * AJAX endpoint for the instant-save toggle switches. Whitelisted boolean
	 * settings only; nonce + capability checked.
	 */
	public function ajax_toggle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( 'consentinel_ajax', 'nonce' );

		$key = sanitize_key( $_POST['key'] ?? '' );

		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::toggle_locked( $key ) ) {
			wp_send_json_error( [ 'message' => __( 'Managed by Consentinel Cloud — change this in the Cloud dashboard.', 'consentinel-cookie-consent' ) ], 403 );
		}

		$raw   = sanitize_text_field( (string) wp_unslash( $_POST['value'] ?? '' ) );
		$value = ( $raw === '1' || $raw === 'true' || $raw === 'on' );
		$opts  = Settings::get();

		$bool_keys = [ 'trust_proxy', 'banner_enabled', 'auto_block', 'output_buffer_gating', 'google_consent_mode', 'floating_button', 'show_branding' ];
		$cats      = consentinel_category_labels();

		if ( in_array( $key, $bool_keys, true ) ) {
			$opts[ $key ] = $value;
		} elseif ( strpos( $key, 'cat_' ) === 0 && isset( $cats[ substr( $key, 4 ) ] ) ) {
			$cat = substr( $key, 4 );
			if ( $cat === 'necessary' ) {
				wp_send_json_error( [ 'message' => 'locked' ], 400 ); // always on
			}
			$opts['category_state'][ $cat ] = $value ? 'on' : 'off';
		} else {
			wp_send_json_error( [ 'message' => 'invalid key' ], 400 );
		}

		Settings::save( $opts );
		wp_send_json_success(
			[
				'key'   => $key,
				'value' => $value,
			]
		);
	}

	public function maybe_handle_post(): void {
		if ( ! isset( $_POST['consentinel_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'consentinel-cookie-consent' ), 403 );
		}
		check_admin_referer( 'consentinel_save' );

		$action = sanitize_key( $_POST['consentinel_action'] );
		$tab    = sanitize_key( $_POST['tab'] ?? 'settings' );

		if ( $action === 'scan' ) {
			$this->persist_scan_urls( $this->cg_input() ); // honor the current page selection
			Scanner::run();
			wp_safe_redirect( $this->page_url( 'scan', [ 'scanned' => '1' ] ) );
			exit;
		}

		if ( $action === 'live-check' ) {
			$this->persist_scan_urls( $this->cg_input() );
			Scanner::run_live_check();
			wp_safe_redirect( $this->page_url( 'scan', [ 'verified' => '1' ] ) );
			exit;
		}

		if ( $action === 'save-settings' ) {
			$this->save_settings_tab( $this->cg_input() );
			wp_safe_redirect( $this->page_url( 'settings', [ 'saved' => '1' ] ) );
			exit;
		}

		if ( $action === 'save-overrides' ) {
			$this->save_scan_tab( $this->cg_input() );
			wp_safe_redirect( $this->page_url( 'scan', [ 'saved' => '1' ] ) );
			exit;
		}

		if ( $action === 'save-uninstall' ) {
			$this->save_uninstall_preference();
			wp_safe_redirect( $this->page_url( 'log', [ 'saved' => '1' ] ) );
			exit;
		}

		if ( $action === 'clear-log' ) {
			global $wpdb;
			$table = $wpdb->prefix . Consent::LOG_TABLE;
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
			wp_safe_redirect( $this->page_url( 'log', [ 'cleared' => '1' ] ) );
			exit;
		}

		if ( $action === 'download-log' ) {
			$this->stream_log_csv();
			exit;
		}

		if ( $action === 'export-config' ) {
			$this->stream_config_snapshot();
			exit;
		}
	}

	/**
	 * Stream the configuration snapshot as a JSON download (litigation-hold /
	 * preservation artifact). Pretty-printed so it is readable by counsel without
	 * tooling; the integrity hash inside it is computed over the compact canonical
	 * encoding, not these bytes — see Export::integrity().
	 */
	protected function stream_config_snapshot(): void {
		$payload = Export::build();

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . Export::filename() . '"' );

		echo wp_json_encode(
			$payload,
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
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
	protected function save_uninstall_preference(): void {
		require_once CONSENTINEL_DIR . 'includes/uninstall-runner.php';

		$input = $this->cg_input();
		if ( ! empty( $input['delete_data_on_uninstall'] ) ) {
			update_option( CONSENTINEL_DELETE_DATA_OPTION, '1', false );
		} else {
			delete_option( CONSENTINEL_DELETE_DATA_OPTION );
		}
	}

	protected function stream_log_csv(): void {
		global $wpdb;
		$table = $wpdb->prefix . Consent::LOG_TABLE;
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT created_at, jurisdiction, method, choices, gpc, gpc_signal, ip_hash, ua_hash FROM %i ORDER BY id DESC', $table ),
			ARRAY_A
		);

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="consentinel-log-' . gmdate( 'Y-m-d_His' ) . '.csv"' );

		$out  = fopen( 'php://output', 'w' );
		$cats = array_keys( consentinel_category_labels() );

		// gpc = the Sec-GPC request header; gpc_signal = the browser's own
		// navigator.globalPrivacyControl as the client reported it. Kept as two
		// columns because they disagree in the field, and a blank (NULL) means
		// the row predates 0.2.81 or the client did not report — never "no".
		$header = array_merge( [ 'created_at_utc', 'jurisdiction', 'method' ], $cats, [ 'gpc', 'gpc_signal', 'ip_hash', 'ua_hash' ] );
		fputcsv( $out, $header );

		foreach ( $rows as $r ) {
			$choices = json_decode( $r['choices'], true ) ?: [];
			$line    = [ $r['created_at'], $r['jurisdiction'], $r['method'] ];
			foreach ( $cats as $cat ) {
				$line[] = isset( $choices[ $cat ] ) ? (int) $choices[ $cat ] : '';
			}
			$line[] = null === $r['gpc'] ? '' : (int) $r['gpc'];
			$line[] = null === $r['gpc_signal'] ? '' : (int) $r['gpc_signal'];
			$line[] = $r['ip_hash'];
			$line[] = $r['ua_hash'];
			fputcsv( $out, $line );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- $out is `php://output`, the HTTP response body, not a file on disk. This is a CSV download stream: nothing is read from or written to the filesystem, so WP_Filesystem has no applicable method. Opened at the fopen() above.
		fclose( $out );
	}

	protected function save_settings_tab( array $input ): void {
		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked() ) {
			return; // belt-and-braces: the locked tab renders no form, but a stale tab or hand-crafted POST must not write.
		}
		$current  = Settings::get();
		$defaults = Settings::defaults();
		$clean    = $current;

		// banner_enabled, auto_block, and category_state are managed by the
		// instant-save toggles (ajax_toggle), not this form — leave whatever
		// they're currently set to ($clean starts from $current).
		// Falls back to what is ALREADY STORED, never to a hardcoded value.
		// This line used to default to 'auto', which is how sites reached the
		// geolocated mode without anyone choosing it — it contradicted
		// Settings::defaults()['mode'] = 'optin'. Substituting 'optin' instead
		// would be safe-direction but would still silently retighten a site the
		// operator deliberately set to 'optout'. Preserving can only ever yield a
		// value that was already stored, or the documented default.
		$stored_mode                  = (string) ( Settings::get( 'mode' ) ?: 'optin' );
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
		$clean['show_preferences']     = ! empty( $input['show_preferences'] );
		$clean['privacy_url']          = esc_url_raw( $input['privacy_url'] ?? '' );
		$clean['terms_url']            = esc_url_raw( $input['terms_url'] ?? '' );
		$clean['cookie_policy_url']    = esc_url_raw( $input['cookie_policy_url'] ?? '' );
		$clean['banner_title']         = sanitize_text_field( $input['banner_title'] ?? '' ) ?: $defaults['banner_title'];
		$clean['banner_message']       = wp_kses_post( $input['banner_message'] ?? '' ) ?: $defaults['banner_message'];
		$clean['do_not_sell_text']     = sanitize_text_field( $input['do_not_sell_text'] ?? '' ) ?: $defaults['do_not_sell_text'];
		$clean['consent_lifetime']     = max( 1, (int) ( $input['consent_lifetime'] ?? 180 ) );
		$clean['log_retention_months'] = min( 24, max( 1, (int) ( $input['log_retention_months'] ?? 24 ) ) );

		Settings::save( $clean );
	}

	protected function save_scan_tab( array $input ): void {
		$current = Settings::get();
		$cats    = consentinel_category_labels();

		/**
		 * Bridged + published: Cloud owns per-tracker categories/modes (same
		 * predicate as the Settings tab lock, spec §4). This form shares a
		 * single POST action ("save-overrides") with the page-selection save,
		 * so scan_urls — which is NOT Cloud-owned — must keep saving from
		 * input below regardless. Without this branch, the Scan tab's selects
		 * render disabled (see render_tab_scan()) but a hand-crafted or stale
		 * POST could still overwrite tracker_overrides/tracker_modes even
		 * though Frontend::block_rules() never reads them while bridged — the
		 * exact silent-no-op the lock exists to prevent.
		 */
		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked() ) {
			$overrides = (array) ( $current['tracker_overrides'] ?? [] );
			$modes     = (array) ( $current['tracker_modes'] ?? [] );
		} else {
			$overrides = [];
			foreach ( (array) ( $input['tracker_overrides'] ?? [] ) as $tracker_id => $cat ) {
				$tracker_id = sanitize_key( $tracker_id );
				if ( isset( $cats[ $cat ] ) ) {
					$overrides[ $tracker_id ] = $cat;
				}
			}
			$modes       = [];
			$valid_modes = consentinel_blocking_modes();
			foreach ( (array) ( $input['tracker_modes'] ?? [] ) as $tracker_id => $mode ) {
				$tracker_id = sanitize_key( $tracker_id );
				if ( isset( $valid_modes[ $mode ] ) ) {
					$modes[ $tracker_id ] = $mode;
				}
			}
		}

		$current['tracker_overrides'] = $overrides;
		$current['tracker_modes']     = $modes;
		$current['scan_urls']         = $this->sanitize_scan_urls( $input['scan_urls'] ?? [] );
		Settings::save( $current );
	}

	/**
	 * Save just the page selection (used by the scan/live-check actions so
	 * "pick pages, then Scan" works in one click without touching overrides).
	 */
	protected function persist_scan_urls( array $input ): void {
		$current              = Settings::get();
		$current['scan_urls'] = $this->sanitize_scan_urls( $input['scan_urls'] ?? [] );
		Settings::save( $current );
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
	protected function sanitize_scan_urls( $raw ): array {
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
	 * Published pages/posts offered as live-check targets. Capped for the UI.
	 */
	protected function discover_pages(): array {
		// `suppress_filters` is deliberately NOT passed. get_posts() already
		// defaults it to true, so stating it explicitly changed nothing except
		// trip WordPressVIPMinimum's prohibition on an explicit `true`;
		// behaviour is identical to before (2026-08-12). Passing `false` would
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

	public function render(): void {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection for rendering.
		if ( ! isset( self::TABS[ $tab ] ) ) {
			$tab = 'settings';
		}
		?>
		<div class="wrap cg-admin">
			<div class="sli-header">
				<h1 class="cg-logo"><img src="<?php echo esc_url( CONSENTINEL_URL . 'assets/img/consentinel-logo-01-gold-solid.svg' ); ?>" alt="<?php esc_attr_e( 'Consentinel', 'consentinel-cookie-consent' ); ?>"><span class="cg-version">v<?php echo esc_html( CONSENTINEL_VERSION ); ?></span></h1>
				<?php
				// Author attribution. The logo is BUNDLED, not hot-linked: it used to
				// load from slistudios-com.s3.amazonaws.com, which is a WordPress.org
				// violation twice over — plugins must ship their assets locally, and
				// pulling a remote image sent every admin's IP and referrer to AWS on
				// each page load, an outbound connection the readme's "External
				// services" section never disclosed. It was also this plugin's ONLY
				// remote asset; the Consentinel mark on the line above was already
				// local. Note the S3 copy is served gzip-encoded, so it must be
				// fetched with `curl --compressed` if it is ever re-synced — storing
				// the raw response yields a gzip blob with an .svg name that WordPress
				// serves without Content-Encoding, and the browser renders nothing.
				// The marketing `title` tooltip is gone too; a vendor logo with ad
				// copy in the admin reads as advertising to reviewers, a plain
				// author credit does not.
				?>
				<a href="https://slistudios.com" target="_blank" rel="noopener noreferrer"><img src="<?php echo esc_url( CONSENTINEL_URL . 'assets/img/slistudios-logo-dark.svg' ); ?>" style="width:100px" alt="<?php esc_attr_e( 'sliStudios Web Development', 'consentinel-cookie-consent' ); ?>" /></a>
			</div>
				
			<?php
			// WordPress relocates all admin notices (ours and other plugins')
			// to just after this marker. Without it, core drops them right
			// after the first <h1> — i.e. inside the branded header row.
			?>
			<hr class="wp-header-end">

			<?php $this->render_notices(); ?>

			<h2 class="nav-tab-wrapper">
				<?php
				foreach ( self::TABS as $slug => $label ) :
					$active = $tab === $slug ? ' nav-tab-active' : '';
					?>
				<a href="<?php echo esc_url( $this->page_url( $slug ) ); ?>" class="nav-tab<?php echo esc_attr( $active ); ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</h2>

			<div class="cg-admin__tab">
				<?php
				if ( $tab === 'scan' ) {
					$this->render_tab_scan();
				} elseif ( $tab === 'log' ) {
					$this->render_tab_log();
				} elseif ( $tab === 'cloud' ) {
					\Consentinel\Bridge_Admin::render_tab();
				} else {
					$this->render_tab_settings();
				}
				?>
			</div>
		</div>
		<?php
	}

	protected function render_notices(): void {
		$notices = [];
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag; presence only, no state change.
			$notices[] = __( 'Saved.', 'consentinel-cookie-consent' );
		}
		if ( isset( $_GET['scanned'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag; presence only, no state change.
			$notices[] = __( 'Source scan + live check complete.', 'consentinel-cookie-consent' );
		}
		if ( isset( $_GET['verified'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag; presence only, no state change.
			$notices[] = __( 'Live check complete.', 'consentinel-cookie-consent' );
		}
		if ( isset( $_GET['cleared'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag; presence only, no state change.
			$notices[] = __( 'Consent log cleared.', 'consentinel-cookie-consent' );
		}

		if ( ! $notices ) {
			return;
		}
		// One fixed bottom-right stack (admin.css .cg-toast-stack). It used to
		// echo straight into page flow under the header, which the card styling
		// made look like a misplaced notice bar. Stays in DOM order here so
		// role="status" announces it; admin.js auto-dismisses after a few
		// seconds and keeps the × for anyone who wants it gone sooner.
		echo '<div class="cg-toast-stack" aria-label="' . esc_attr__( 'Notifications', 'consentinel-cookie-consent' ) . '">';
		foreach ( $notices as $notice ) {
			echo '<div class="cg-toast cg-toast--success" role="status" aria-live="polite"><p>' . esc_html( $notice ) . '</p><button type="button" class="cg-toast__close" aria-label="' . esc_attr__( 'Dismiss notice', 'consentinel-cookie-consent' ) . '"><span aria-hidden="true">&times;</span></button></div>';
		}
		echo '</div>';
	}

	/**
	 * Blocking is the whole product. When `auto_block` is off,
	 * Frontend::inject_blocker() returns early: no ConsentinelBlockRules payload
	 * is emitted and nothing is intercepted, so the per-tracker Blocking modes
	 * (including "Always block") silently do nothing.
	 *
	 * That is the most dangerous state the plugin can be in — and it is worse
	 * still when the compliance mode advertises "Block until consent — everyone",
	 * because the banner and the consent log keep working and manufacture a
	 * false sense of protection while trackers transmit before consent.
	 */
	protected function render_autoblock_warning( bool $with_link = false ): void {
		$opts = Settings::get();
		if ( ! empty( $opts['auto_block'] ) ) {
			return;
		}
		$cipa_safe = ( 'optin' === Settings::compliance_mode( $opts ) );
		?>
		<div class="notice <?php echo esc_attr( $cipa_safe ? 'notice-error' : 'notice-warning' ); ?> inline" style="margin:12px 0">
			<p style="margin:8px 0"><strong><?php esc_html_e( 'Tracker blocking is OFF — no tracker is being blocked.', 'consentinel-cookie-consent' ); ?></strong></p>
			<p style="margin:0 0 8px">
				<?php esc_html_e( 'With “Block trackers” disabled, Consentinel intercepts nothing: third-party scripts, pixels, and beacons all fire freely, and the per-tracker Blocking modes on the Tracker scan tab — including “Always block” — are not enforced.', 'consentinel-cookie-consent' ); ?>
			</p>
			<?php if ( $cipa_safe ) : ?>
				<p style="margin:0 0 8px">
					<strong><?php esc_html_e( 'Your compliance mode is “Block until consent — everyone”, but nothing is being blocked.', 'consentinel-cookie-consent' ); ?></strong>
					<?php esc_html_e( 'The banner still appears and the consent log still records choices, which creates a false sense of protection: trackers transmit before consent regardless. This is precisely the posture CIPA claims target.', 'consentinel-cookie-consent' ); ?>
				</p>
			<?php endif; ?>
			<p style="margin:0">
				<?php if ( $with_link ) : ?>
					<?php
					printf(
						/* translators: %s: link to the settings tab */
						esc_html__( 'Turn on “Block trackers” under %s.', 'consentinel-cookie-consent' ),
						'<a href="' . esc_url( $this->page_url( 'settings' ) ) . '">' . esc_html__( 'Compliance &amp; consent', 'consentinel-cookie-consent' ) . '</a>'
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'Turn on “Block trackers” below to enforce blocking.', 'consentinel-cookie-consent' ); ?>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Bridged + published: Cloud owns banner, categories, tracker modes and
	 * appearance (2026-07-24 decision record). Rendering editable controls
	 * that silently do nothing is the failure class this product exists to
	 * prevent — so the locked tab shows an honest notice and ONLY the two
	 * host-resource toggles that remain effective (auto_block,
	 * output_buffer_gating). Their ajax handler is additionally guarded
	 * server-side via Bridge::toggle_locked().
	 */
	protected function render_tab_settings_locked(): void {
		$opts = Settings::get();
		?>
		<div class="notice notice-info inline" style="margin:12px 0">
			<p><strong><?php esc_html_e( 'Managed by Consentinel Cloud.', 'consentinel-cookie-consent' ); ?></strong>
			<?php esc_html_e( 'This site\'s banner, categories, and tracker blocking are controlled from the Cloud dashboard. Ask your administrator to change them. The two switches below stay local because they control how THIS server enforces blocking.', 'consentinel-cookie-consent' ); ?></p>
		</div>

		<?php $this->render_autoblock_warning(); ?>

		<div class="cg-card">
			<h2 class="cg-card__title"><?php esc_html_e( 'Compliance & consent', 'consentinel-cookie-consent' ); ?></h2>
			<div class="cg-card__body">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Block trackers', 'consentinel-cookie-consent' ); ?></th>
						<td>
							<label class="cg-toggle">
								<input type="checkbox" class="cg-toggle__input" data-cg-toggle="auto_block" <?php checked( $opts['auto_block'] ); ?>>
								<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
								<span class="cg-toggle__text"><?php esc_html_e( 'Block third-party trackers before the visitor consents.', 'consentinel-cookie-consent' ); ?></span>
							</label>
							<span class="cg-toggle__status" aria-live="polite"></span>
							<details class="cg-help">
								<summary><?php esc_html_e( 'About this setting', 'consentinel-cookie-consent' ); ?></summary>
							<p class="description">
								<?php
								echo wp_kses(
									__( '<strong>This powers the entire blocking engine.</strong> Consentinel intercepts each tracker&#8217;s network calls before they leave the browser — dynamically inserted <code>&lt;script&gt;</code> tags, <code>fetch</code> / <code>XMLHttpRequest</code> / <code>sendBeacon</code>, and tracking pixels — and enforces the per-tracker Blocking modes on the Tracker scan tab. It also activates scripts you tag with <code>type="text/plain"</code> and <code>data-consent="analytics"</code> (or marketing, functional, social).<br><strong>If this is OFF, nothing is blocked</strong> — every tracker fires before consent, and &#8220;Always block&#8221; is ignored. Saved instantly.', 'consentinel-cookie-consent' ),
									[
										'strong' => [],
										'br'     => [],
										'code'   => [],
									]
								);
								?>
							</p>
							</details>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Gate printed tags (advanced)', 'consentinel-cookie-consent' ); ?></th>
						<td>
							<label class="cg-toggle">
								<input type="checkbox" class="cg-toggle__input" data-cg-toggle="output_buffer_gating" <?php checked( $opts['output_buffer_gating'] ); ?>>
								<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
								<span class="cg-toggle__text"><?php esc_html_e( 'Also stop tracker scripts that plugins print directly into the page.', 'consentinel-cookie-consent' ); ?></span>
							</label>
							<span class="cg-toggle__status" aria-live="polite"></span>
							<details class="cg-help">
								<summary><?php esc_html_e( 'About this setting', 'consentinel-cookie-consent' ); ?></summary>
							<p class="description">
								<?php
								echo wp_kses(
									__( 'Consentinel already neutralizes tracker scripts that plugins register the normal way, <strong>before the browser requests them</strong>. Some plugins &#8212; Beehive Analytics is a common one &#8212; print their Google tag straight into the page instead, which that method cannot see. This option scans the finished page and neutralizes those too. Requires <strong>Block trackers</strong> to be on.', 'consentinel-cookie-consent' ),
									[ 'strong' => [] ]
								);
								?>
							</p>
							<p class="description">
								<?php
								echo wp_kses(
									__( '<strong>Leave this off unless you need it.</strong> It inspects every page your site sends, rather than individual scripts, so try it on a staging copy first. <strong>If you run a page-caching plugin, clear the cache after enabling it</strong> and then confirm a cached page still shows those tags blocked &#8212; a cache can serve a copy saved before this ran.', 'consentinel-cookie-consent' ),
									[ 'strong' => [] ]
								);
								?>
							</p>
							</details>
						</td>
					</tr>
				</table>
			</div>
		</div>
		<?php
	}

	/* ---------- Tab: Settings (consent mode + banner) ---------- */

	protected function render_tab_settings(): void {
		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked() ) {
			$this->render_tab_settings_locked();
			return;
		}
		$opts = Settings::get();
		$cats = consentinel_category_labels();
		?>
		<form method="post" action="">
			<?php wp_nonce_field( 'consentinel_save' ); ?>
			<input type="hidden" name="tab" value="settings">

			<?php if ( Settings::compliance_mode( $opts ) !== 'optin' ) : ?>
				<div class="notice notice-warning inline" style="margin:12px 0">
					<p style="margin:8px 0"><strong><?php esc_html_e( 'CIPA exposure: US visitors are not fully protected in this mode.', 'consentinel-cookie-consent' ); ?></strong></p>
					<p style="margin:0 0 8px">
						<?php esc_html_e( 'California\'s Invasion of Privacy Act (CIPA) is driving a wave of lawsuits against US companies whose sites load trackers (pixels, session replay, analytics) before the visitor consents. The strongest defense is prior consent, enforced before any data is transmitted.', 'consentinel-cookie-consent' ); ?>
					</p>
					<p style="margin:0">
						<?php esc_html_e( 'Set Compliance mode to “Block until consent — everyone” below for the CIPA-safe posture. Your current setting only meets the CCPA opt-out model for US visitors.', 'consentinel-cookie-consent' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php $this->render_autoblock_warning(); ?>

			<div class="cg-card">
				<h2 class="cg-card__title"><?php esc_html_e( 'Compliance & consent', 'consentinel-cookie-consent' ); ?></h2>
				<div class="cg-card__body">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="cg-mode"><?php esc_html_e( 'Compliance mode', 'consentinel-cookie-consent' ); ?></label></th>
							<td>
								<select id="cg-mode" name="cg[mode]">
									<option value="optin"  <?php selected( $opts['mode'], 'optin' ); ?>><?php esc_html_e( '⛨ Block until consent — everyone (CIPA-safe + CCPA + GDPR) — Recommended', 'consentinel-cookie-consent' ); ?></option>
									<?php if ( 'auto' === ( $opts['mode'] ?? '' ) ) : ?>
										<?php
										/*
										 * Rendered ONLY for a site that already stores it, and
										 * deliberately not removed outright: with the option gone,
										 * selected() would match nothing, the browser would
										 * pre-select the first entry, and the next unrelated save
										 * would silently rewrite the operator's stored mode.
										 * Showing it deprecated makes the change visible to the
										 * one person who needs to see it.
										 */
										?>
										<option value="auto" selected><?php esc_html_e( 'Auto (geolocate) — DEPRECATED, now behaves as Block until consent', 'consentinel-cookie-consent' ); ?></option>
									<?php endif; ?>
									<option value="optout" <?php selected( $opts['mode'], 'optout' ); ?>><?php esc_html_e( 'Opt-out — everyone (CCPA only, NOT CIPA-safe)', 'consentinel-cookie-consent' ); ?></option>
								</select>
								<div id="cg-mode-description" class="cg-description">
									<p class="description">
										<strong><?php esc_html_e( 'Block until consent (recommended):', 'consentinel-cookie-consent' ); ?></strong>
										<br>
										<?php esc_html_e( 'No non-essential tracker fires for any visitor until they consent — the enforced-before-transmission posture that defends against California CIPA wiretapping / pen-register claims. US visitors also get the Do-Not-Sell link and GPC (CCPA/CPRA); EU visitors get GDPR opt-in.', 'consentinel-cookie-consent' ); ?>
									</p>
									<?php if ( 'auto' === ( $opts['mode'] ?? '' ) ) : ?>
									<p class="description">
										<strong><?php esc_html_e( 'Auto (deprecated):', 'consentinel-cookie-consent' ); ?></strong>
										<br>
										<?php esc_html_e( 'This site still stores the old Auto mode, which chose the consent regime from the visitor\'s country. It now behaves exactly as "Block until consent" — your setting has not been rewritten, only how it is applied. Auto was withdrawn because it could not be honored on a cached site: a full-page cache or CDN stores ONE copy of a page and serves it to everyone, so the first visitor after a cache purge decided the regime for every visitor after them. On a site with any page caching that meant EEA visitors could be served the US opt-out experience, with trackers firing before consent. Choose "Block until consent" or "Opt-out" explicitly to clear this notice.', 'consentinel-cookie-consent' ); ?>
									</p>
									<?php endif; ?>
								</div>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Block trackers', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<label class="cg-toggle">
									<input type="checkbox" class="cg-toggle__input" data-cg-toggle="auto_block" <?php checked( $opts['auto_block'] ); ?>>
									<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
									<span class="cg-toggle__text"><?php esc_html_e( 'Block third-party trackers before the visitor consents.', 'consentinel-cookie-consent' ); ?></span>
								</label>
								<span class="cg-toggle__status" aria-live="polite"></span>
								<details class="cg-help">
									<summary><?php esc_html_e( 'About this setting', 'consentinel-cookie-consent' ); ?></summary>
								<p class="description">
									<?php
									echo wp_kses(
										__( '<strong>This powers the entire blocking engine.</strong> Consentinel intercepts each tracker&#8217;s network calls before they leave the browser — dynamically inserted <code>&lt;script&gt;</code> tags, <code>fetch</code> / <code>XMLHttpRequest</code> / <code>sendBeacon</code>, and tracking pixels — and enforces the per-tracker Blocking modes on the Tracker scan tab. It also activates scripts you tag with <code>type="text/plain"</code> and <code>data-consent="analytics"</code> (or marketing, functional, social).<br><strong>If this is OFF, nothing is blocked</strong> — every tracker fires before consent, and &#8220;Always block&#8221; is ignored. Saved instantly.', 'consentinel-cookie-consent' ),
										[
											'strong' => [],
											'br'     => [],
											'code'   => [],
										]
									);
									?>
								</p>
								</details>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Gate printed tags (advanced)', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<label class="cg-toggle">
									<input type="checkbox" class="cg-toggle__input" data-cg-toggle="output_buffer_gating" <?php checked( $opts['output_buffer_gating'] ); ?>>
									<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
									<span class="cg-toggle__text"><?php esc_html_e( 'Also stop tracker scripts that plugins print directly into the page.', 'consentinel-cookie-consent' ); ?></span>
								</label>
								<span class="cg-toggle__status" aria-live="polite"></span>
								<details class="cg-help">
									<summary><?php esc_html_e( 'About this setting', 'consentinel-cookie-consent' ); ?></summary>
								<p class="description">
									<?php
									echo wp_kses(
										__( 'Consentinel already neutralizes tracker scripts that plugins register the normal way, <strong>before the browser requests them</strong>. Some plugins &#8212; Beehive Analytics is a common one &#8212; print their Google tag straight into the page instead, which that method cannot see. This option scans the finished page and neutralizes those too. Requires <strong>Block trackers</strong> to be on.', 'consentinel-cookie-consent' ),
										[ 'strong' => [] ]
									);
									?>
								</p>
								<p class="description">
									<?php
									echo wp_kses(
										__( '<strong>Leave this off unless you need it.</strong> It inspects every page your site sends, rather than individual scripts, so try it on a staging copy first. <strong>If you run a page-caching plugin, clear the cache after enabling it</strong> and then confirm a cached page still shows those tags blocked &#8212; a cache can serve a copy saved before this ran.', 'consentinel-cookie-consent' ),
										[ 'strong' => [] ]
									);
									?>
								</p>
								</details>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Default category state', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<div class="cg-toggle-row">
									<?php
									foreach ( $cats as $key => $label ) :
										$locked = $key === 'necessary';
										?>
										<label class="cg-toggle cg-toggle--sm">
											<input type="checkbox" class="cg-toggle__input" data-cg-toggle="cat_<?php echo esc_attr( $key ); ?>" <?php checked( $opts['category_state'][ $key ] ?? 'off', 'on' ); ?> <?php disabled( $locked ); ?>>
											<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
											<span class="cg-toggle__text"><?php echo esc_html( $label ); ?><?php echo $locked ? ' <em>(' . esc_html__( 'locked', 'consentinel-cookie-consent' ) . ')</em>' : ''; ?></span>
										</label>
									<?php endforeach; ?>
									<span class="cg-toggle__status" aria-live="polite"></span>
								</div>
								<p class="description"><?php esc_html_e( 'For opt-out (CCPA) mode, you may want analytics on by default. Strictly-necessary is always on.', 'consentinel-cookie-consent' ); ?></p>
							</td>
						</tr>
					</table>
				</div>
			</div>

			<div class="cg-card">
				<h2 class="cg-card__title"><?php esc_html_e( 'Integrations & infrastructure', 'consentinel-cookie-consent' ); ?></h2>
				<div class="cg-card__body">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Reverse proxy / CDN', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<label class="cg-toggle">
									<input type="checkbox" class="cg-toggle__input" data-cg-toggle="trust_proxy" <?php checked( $opts['trust_proxy'] ); ?>>
									<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
									<span class="cg-toggle__text"><?php esc_html_e( 'Trust forwarded IP headers (X-Forwarded-For / X-Azure-ClientIP)', 'consentinel-cookie-consent' ); ?></span>
								</label>
								<span class="cg-toggle__status" aria-live="polite"></span>
								<p class="description"><?php esc_html_e( '(Advanced Users) Turn ON only if this site sits behind a reverse proxy or CDN (Cloudflare, Azure Front Door, CloudFront, Akamai, etc.). It lets the rate limiter and consent log identify the real visitor IP instead of the edge node. Leave OFF on directly-hosted sites — forwarded headers are spoofable there. If your origin server is also reachable directly, bypassing the CDN, restrict it to your CDN\'s IP ranges: these headers can be set by anyone who can reach the origin.', 'consentinel-cookie-consent' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Google Consent Mode v2', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<label class="cg-toggle">
									<input type="checkbox" class="cg-toggle__input" data-cg-toggle="google_consent_mode" <?php checked( $opts['google_consent_mode'] ); ?>>
									<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
									<span class="cg-toggle__text"><?php esc_html_e( 'Send Google Consent Mode v2 signals (gtag consent + dataLayer)', 'consentinel-cookie-consent' ); ?></span>
								</label>
								<span class="cg-toggle__status" aria-live="polite"></span>
								<details class="cg-help">
									<summary><?php esc_html_e( 'About this setting', 'consentinel-cookie-consent' ); ?></summary>
								<p class="description">
									<?php
									echo wp_kses(
										__( '<strong>[ON by Default] – (CIPA Posture):</strong> Tells Google’s tags (Analytics, Ads, Tag Manager) not to store cookies or collect ad and analytics data until the visitor consents — then signals them the moment consent is given. <strong>(EU Posture):</strong> Google requires this to keep your measurement and remarketing working for EU visitors.<br><strong>(Advanced Users)</strong> Also fires a <code>consentinel_update</code> dataLayer event for GTM triggers. Leave this on unless another plugin (Site Kit, GTM4WP) already manages Consent Mode.', 'consentinel-cookie-consent' ),
										[
											'strong' => [],
											'br'     => [],
											'code'   => [],
										]
									);
									?>
								</p>
								</details>
							</td>
						</tr>
					</table>
				</div>
			</div>

			<div class="cg-card">
				<h2 class="cg-card__title"><?php esc_html_e( 'Data & retention', 'consentinel-cookie-consent' ); ?></h2>
				<div class="cg-card__body">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="cg-lifetime"><?php esc_html_e( 'Consent lifetime (days)', 'consentinel-cookie-consent' ); ?></label></th>
							<td><input type="number" id="cg-lifetime" name="cg[consent_lifetime]" value="<?php echo esc_attr( $opts['consent_lifetime'] ); ?>" min="1" max="395"></td>
						</tr>
						<tr>
							<th scope="row"><label for="cg-retention"><?php esc_html_e( 'Log retention (months)', 'consentinel-cookie-consent' ); ?></label></th>
							<td>
								<input type="number" id="cg-retention" name="cg[log_retention_months]" value="<?php echo esc_attr( $opts['log_retention_months'] ); ?>" min="1" max="24">
								<p class="description"><?php esc_html_e( 'Server-side consent records older than this are deleted daily. Keep them long enough to defend a CIPA/CCPA claim (proof the visitor consented), but no longer than needed — hard-capped at 24 months (also the GDPR storage-limitation principle).', 'consentinel-cookie-consent' ); ?></p>
							</td>
						</tr>
					</table>
				</div>
			</div>
			<div class="cg-card cg-card--banner">
				<h2 class="cg-card__title"><?php esc_html_e( 'Banner', 'consentinel-cookie-consent' ); ?></h2>
				<div class="cg-card__body">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Show banner', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<label class="cg-toggle">
									<input type="checkbox" class="cg-toggle__input" data-cg-toggle="banner_enabled" <?php checked( $opts['banner_enabled'] ); ?>>
									<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
									<span class="cg-toggle__text"><?php esc_html_e( 'Show the consent banner automatically to new visitors.', 'consentinel-cookie-consent' ); ?></span>
								</label>
								<span class="cg-toggle__status" aria-live="polite"></span>
								<p class="description"><?php esc_html_e( 'Off = banner is suppressed, but shortcodes and the modal still work.', 'consentinel-cookie-consent' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Floating button', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<label class="cg-toggle">
									<input type="checkbox" class="cg-toggle__input" data-cg-toggle="floating_button" <?php checked( $opts['floating_button'] ); ?>>
									<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
									<span class="cg-toggle__text"><?php esc_html_e( 'Show a floating cookie button that reopens the preferences modal.', 'consentinel-cookie-consent' ); ?></span>
								</label>
								<span class="cg-toggle__status" aria-live="polite"></span>
								<p class="description"><?php esc_html_e( 'A persistent launcher in the bottom-left corner. Off = no floating element (some sites prefer a clean screen, especially on mobile); the [consentinel_preferences] shortcode still reopens preferences.', 'consentinel-cookie-consent' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Powered by Consentinel', 'consentinel-cookie-consent' ); ?></th>
							<td>
								<label class="cg-toggle">
									<input type="checkbox" class="cg-toggle__input" data-cg-toggle="show_branding" <?php checked( $opts['show_branding'] ); ?>>
									<span class="cg-toggle__track"><span class="cg-toggle__thumb"></span></span>
									<span class="cg-toggle__text"><?php esc_html_e( 'Show a small “Powered by Consentinel” link on the banner and preferences modal.', 'consentinel-cookie-consent' ); ?></span>
								</label>
								<span class="cg-toggle__status" aria-live="polite"></span>
								<p class="description"><?php esc_html_e( 'Off by default — nothing is shown to your visitors unless you turn this on. When on, the logo links to consentinel.co and the link is tagged with your site’s domain so we can see which sites send traffic. The preferences modal keeps its shield icon either way; it just stops being a link.', 'consentinel-cookie-consent' ); ?></p>
							</td>
						</tr>
					</table>

					<div class="cg-banner-editor">
						<div class="cg-banner-editor__controls">
							<h3 class="cg-subhead"><?php esc_html_e( 'Appearance', 'consentinel-cookie-consent' ); ?></h3>
							<table class="form-table" role="presentation">
								<tr>
									<th scope="row"><label for="cg-position"><?php esc_html_e( 'Position & layout', 'consentinel-cookie-consent' ); ?></label></th>
									<td>
										<div class="cg-control-row">
											<select id="cg-position" name="cg[banner_position]">
												<option value="bottom" <?php selected( $opts['banner_position'], 'bottom' ); ?>><?php esc_html_e( 'Bottom', 'consentinel-cookie-consent' ); ?></option>
												<option value="top"    <?php selected( $opts['banner_position'], 'top' ); ?>><?php esc_html_e( 'Top', 'consentinel-cookie-consent' ); ?></option>
											</select>
											<select id="cg-layout" name="cg[banner_layout]">
												<option value="bar" <?php selected( $opts['banner_layout'], 'bar' ); ?>><?php esc_html_e( 'Full-width bar', 'consentinel-cookie-consent' ); ?></option>
												<option value="box" <?php selected( $opts['banner_layout'], 'box' ); ?>><?php esc_html_e( 'Corner box', 'consentinel-cookie-consent' ); ?></option>
											</select>
										</div>
									</td>
								</tr>
								<tr id="cg-box-align-row">
									<th scope="row"><label for="cg-box-align"><?php esc_html_e( 'Box alignment', 'consentinel-cookie-consent' ); ?></label></th>
									<td>
										<select id="cg-box-align" name="cg[banner_box_align]">
											<option value="left"   <?php selected( $opts['banner_box_align'], 'left' ); ?>><?php esc_html_e( 'Left', 'consentinel-cookie-consent' ); ?></option>
											<option value="center" <?php selected( $opts['banner_box_align'], 'center' ); ?>><?php esc_html_e( 'Center', 'consentinel-cookie-consent' ); ?></option>
											<option value="right"  <?php selected( $opts['banner_box_align'], 'right' ); ?>><?php esc_html_e( 'Right', 'consentinel-cookie-consent' ); ?></option>
										</select>
										<p class="description"><?php esc_html_e( 'Only applies when layout is Corner box.', 'consentinel-cookie-consent' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-accent"><?php esc_html_e( 'Accent color', 'consentinel-cookie-consent' ); ?></label></th>
									<td>
										<input id="cg-accent" name="cg[accent_color]" type="color" value="<?php echo esc_attr( $opts['accent_color'] ); ?>">
										<p class="description"><?php esc_html_e( 'Links and the primary "Accept all" button.', 'consentinel-cookie-consent' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-bg-color"><?php esc_html_e( 'Background color', 'consentinel-cookie-consent' ); ?></label></th>
									<td><input id="cg-bg-color" name="cg[banner_bg_color]" type="color" value="<?php echo esc_attr( $opts['banner_bg_color'] ); ?>"></td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-border-color"><?php esc_html_e( 'Border color', 'consentinel-cookie-consent' ); ?></label></th>
									<td>
										<input id="cg-border-color" name="cg[banner_border_color]" type="color" value="<?php echo esc_attr( $opts['banner_border_color'] ); ?>">
										<p class="description"><?php esc_html_e( 'Banner edge, and the outline of the "Decline" / "Preferences" buttons.', 'consentinel-cookie-consent' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-title-color"><?php esc_html_e( 'Title color', 'consentinel-cookie-consent' ); ?></label></th>
									<td><input id="cg-title-color" name="cg[banner_title_color]" type="color" value="<?php echo esc_attr( $opts['banner_title_color'] ); ?>"></td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-text-color"><?php esc_html_e( 'Text color', 'consentinel-cookie-consent' ); ?></label></th>
									<td>
										<input id="cg-text-color" name="cg[banner_text_color]" type="color" value="<?php echo esc_attr( $opts['banner_text_color'] ); ?>">
										<p class="description"><?php esc_html_e( 'Message body, the "×" close, and the "Decline" / "Preferences" button labels. Set this to a light color for a dark banner background.', 'consentinel-cookie-consent' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-font"><?php esc_html_e( 'Font family', 'consentinel-cookie-consent' ); ?></label></th>
									<td>
										<div class="cg-control-row">
											<select id="cg-font" name="cg[banner_font]">
												<?php foreach ( consentinel_font_presets() as $val => $label ) : ?>
													<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $opts['banner_font'], $val ); ?>><?php echo esc_html( $label ); ?></option>
												<?php endforeach; ?>
											</select>
											<input id="cg-font-custom" name="cg[banner_font_custom]" type="text" class="regular-text" value="<?php echo esc_attr( $opts['banner_font_custom'] ); ?>" placeholder='"Poppins", sans-serif'<?php echo 'custom' === $opts['banner_font'] ? '' : ' hidden'; ?>>
										</div>
										<p class="description"><?php esc_html_e( 'The banner uses its own font by default so it renders consistently everywhere. Choose "Inherit from theme" to blend into the site’s font instead (the old behavior).', 'consentinel-cookie-consent' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><?php esc_html_e( 'Font size', 'consentinel-cookie-consent' ); ?></th>
									<td>
										<label style="margin-right:18px"><?php esc_html_e( 'Body', 'consentinel-cookie-consent' ); ?>
											<input type="number" min="11" max="24" id="cg-font-size" name="cg[banner_font_size]" value="<?php echo esc_attr( $opts['banner_font_size'] ); ?>" style="width:64px"> px</label>
										<label><?php esc_html_e( 'Title', 'consentinel-cookie-consent' ); ?>
											<input type="number" min="14" max="40" id="cg-title-size" name="cg[banner_title_size]" value="<?php echo esc_attr( $opts['banner_title_size'] ); ?>" style="width:64px"> px</label>
									</td>
								</tr>
								<tr>
									<th scope="row"><?php esc_html_e( 'Corner radius', 'consentinel-cookie-consent' ); ?></th>
									<td>
										<label style="margin-right:18px"><?php esc_html_e( 'Banner / card', 'consentinel-cookie-consent' ); ?>
											<input type="number" min="0" max="40" id="cg-radius" name="cg[banner_radius]" value="<?php echo esc_attr( $opts['banner_radius'] ); ?>" style="width:64px"> px</label>
										<label><?php esc_html_e( 'Buttons', 'consentinel-cookie-consent' ); ?>
											<input type="number" min="0" max="40" id="cg-btn-radius" name="cg[banner_button_radius]" value="<?php echo esc_attr( $opts['banner_button_radius'] ); ?>" style="width:64px"> px</label>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-btn-case"><?php esc_html_e( 'Button text', 'consentinel-cookie-consent' ); ?></label></th>
									<td>
										<select id="cg-btn-case" name="cg[banner_button_case]">
											<option value="none"      <?php selected( $opts['banner_button_case'], 'none' ); ?>><?php esc_html_e( 'Normal', 'consentinel-cookie-consent' ); ?></option>
											<option value="uppercase" <?php selected( $opts['banner_button_case'], 'uppercase' ); ?>><?php esc_html_e( 'UPPERCASE', 'consentinel-cookie-consent' ); ?></option>
										</select>
									</td>
								</tr>
								<tr>
									<td colspan="2">
										<p class="description" style="max-width:600px">
											<?php esc_html_e( 'The banner is self-contained: it renders with its own styling and is insulated from your theme’s and Elementor’s CSS, so it looks the same on every site. Use the controls above to match your brand.', 'consentinel-cookie-consent' ); ?>
										</p>
									</td>
								</tr>
							</table>

							<h3 class="cg-subhead"><?php esc_html_e( 'Content', 'consentinel-cookie-consent' ); ?></h3>
							<table class="form-table" role="presentation">
								<tr>
									<th scope="row"><label for="cg-title-field"><?php esc_html_e( 'Title', 'consentinel-cookie-consent' ); ?></label></th>
									<td><input id="cg-title-field" name="cg[banner_title]" type="text" class="regular-text" value="<?php echo esc_attr( $opts['banner_title'] ); ?>"></td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-message"><?php esc_html_e( 'Message', 'consentinel-cookie-consent' ); ?></label></th>
									<td><textarea id="cg-message" name="cg[banner_message]" rows="3" class="large-text"><?php echo esc_textarea( $opts['banner_message'] ); ?></textarea></td>
								</tr>
								<tr>
									<th scope="row"><?php esc_html_e( 'Policy URLs', 'consentinel-cookie-consent' ); ?></th>
									<td>
										<p style="margin:0 0 6px">
											<label for="cg-privacy" style="display:inline-block;width:130px"><?php esc_html_e( 'Privacy policy', 'consentinel-cookie-consent' ); ?></label>
											<input id="cg-privacy" name="cg[privacy_url]" type="url" class="regular-text" value="<?php echo esc_attr( $opts['privacy_url'] ); ?>" placeholder="https://">
										</p>
										<p style="margin:0 0 6px">
											<label for="cg-cookie-policy" style="display:inline-block;width:130px"><?php esc_html_e( 'Cookie policy', 'consentinel-cookie-consent' ); ?></label>
											<input id="cg-cookie-policy" name="cg[cookie_policy_url]" type="url" class="regular-text" value="<?php echo esc_attr( $opts['cookie_policy_url'] ); ?>" placeholder="https://">
										</p>
										<p style="margin:0">
											<label for="cg-terms" style="display:inline-block;width:130px"><?php esc_html_e( 'Terms of Use', 'consentinel-cookie-consent' ); ?></label>
											<input id="cg-terms" name="cg[terms_url]" type="url" class="regular-text" value="<?php echo esc_attr( $opts['terms_url'] ); ?>" placeholder="https://">
										</p>
										<p class="description"><?php esc_html_e( 'Each link only appears in the banner if a URL is set. Links open in a new tab.', 'consentinel-cookie-consent' ); ?></p>
									</td>
								</tr>
								<tr>
									<th scope="row"><?php esc_html_e( 'Buttons', 'consentinel-cookie-consent' ); ?></th>
									<td>
										<?php
										// The "Show Decline button" checkbox was REMOVED here on 2026-08-11
										// (counsel review, A8): reject-all must be present at the first layer
										// and an operator must not be able to switch it off. Rendered as a
										// locked statement rather than deleted outright so an operator who
										// remembers the setting learns what happened to it.
										?>
										<p class="description" style="margin:0 0 6px"><strong><?php esc_html_e( '"Reject all" is always shown', 'consentinel-cookie-consent' ); ?></strong> &mdash; <?php esc_html_e( 'at equal weight to "Accept all". This is required for valid consent and is no longer optional.', 'consentinel-cookie-consent' ); ?></p>
										<label><input type="checkbox" name="cg[show_preferences]" <?php checked( $opts['show_preferences'] ); ?>> <?php esc_html_e( 'Show "Preferences" button', 'consentinel-cookie-consent' ); ?></label>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="cg-dns"><?php esc_html_e( 'CCPA Do-Not-Sell text', 'consentinel-cookie-consent' ); ?></label></th>
									<td><input id="cg-dns" name="cg[do_not_sell_text]" type="text" class="regular-text" value="<?php echo esc_attr( $opts['do_not_sell_text'] ); ?>"></td>
								</tr>
							</table>
						</div>

						<div class="cg-banner-editor__preview">
							<?php $this->render_banner_preview( $opts ); ?>
						</div>
					</div>
				</div>
			</div>

			<div class="cg-shortcodes">
				<h3><?php esc_html_e( 'Shortcodes, blocks & widgets', 'consentinel-cookie-consent' ); ?></h3>
				<p style="margin:0 0 10px;font-size:13px;color:#50575e">
					<?php esc_html_e( 'Each item below can be added to your site three ways: as a shortcode in any text editor, as a Gutenberg block (search "Consentinel" in the block inserter), or as an Elementor widget (under the "Consentinel" category in the Elementor panel).', 'consentinel-cookie-consent' ); ?>
				</p>
				<ul>
					<li>
						<code>[consentinel_preferences]</code>
						<p><?php esc_html_e( 'Re-opens the cookie preferences modal so visitors can change their saved choices. Place this in your site footer or on your privacy policy page — CCPA/CPRA require that opting out be as easy as opting in, and GDPR Art. 7(3) requires that withdrawing consent be as easy as giving it.', 'consentinel-cookie-consent' ); ?></p>
					</li>
					<li>
						<code>[consentinel_do_not_sell]</code>
						<p><?php esc_html_e( 'Renders the "Do Not Sell or Share My Personal Information" link. Clicking it opts the visitor out of analytics, marketing, and social trackers in one action.', 'consentinel-cookie-consent' ); ?></p>
						<p class="cg-shortcode__hint cg-shortcode__hint--required">
							<?php esc_html_e( 'Required for California (CCPA / CPRA): place this in your site footer on every page reachable from the homepage. It renders for every visitor — an EEA visitor simply sees one extra control, whereas hiding it by country meant a cached page could strip it from Californian visitors.', 'consentinel-cookie-consent' ); ?>
						</p>
					</li>
					<li>
						<code>[consentinel_withdraw label="Withdraw consent"]</code>
						<p><?php esc_html_e( 'One-click withdrawal of all non-essential consent (keeps only the strictly-necessary category). Optional convenience link for privacy-conscious visitors — not legally required, but improves trust. Accepts an optional label attribute to customize the button text.', 'consentinel-cookie-consent' ); ?></p>
					</li>
				</ul>
			</div>

			<div class="cg-actions-row">
				<button type="submit" name="consentinel_action" value="save-settings" class="button button-primary"><?php esc_html_e( 'Save changes', 'consentinel-cookie-consent' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Live banner preview for the Settings tab. Renders the front-end banner
	 * class names, seeded from the current settings and styled by a
	 * self-contained block in admin.css (banner.css is intentionally not loaded
	 * in wp-admin). admin-preview.js keeps it in sync as the fields change.
	 * Message is shown as plain text here (the live banner allows limited HTML).
	 */
	protected function render_banner_preview( array $opts ): void {
		// Seed the same CSS custom properties the live banner uses so the
		// preview reflects the saved colors; admin-preview.js updates them live.
		$preview_font  = consentinel_font_stack(
			(string) ( $opts['banner_font'] ?? 'system' ),
			(string) ( $opts['banner_font_custom'] ?? '' )
		);
		$preview_style = sprintf(
			'--cg-accent:%1$s;--cg-accent-fg:%2$s;--cg-bg:%3$s;--cg-bg-fg:%4$s;--cg-border:%5$s;--cg-title:%6$s;--cg-fg:%7$s;--cg-font:%8$s;--cg-font-size:%9$dpx;--cg-title-size:%10$dpx;--cg-radius:%11$dpx;--cg-btn-radius:%12$dpx;--cg-btn-transform:%13$s',
			$opts['accent_color'],
			consentinel_contrast_color( $opts['accent_color'] ),
			$opts['banner_bg_color'],
			consentinel_contrast_color( $opts['banner_bg_color'] ),
			$opts['banner_border_color'],
			$opts['banner_title_color'],
			$opts['banner_text_color'],
			$preview_font,
			(int) $opts['banner_font_size'],
			(int) $opts['banner_title_size'],
			(int) $opts['banner_radius'],
			(int) $opts['banner_button_radius'],
			( ( $opts['banner_button_case'] ?? 'none' ) === 'uppercase' ) ? 'uppercase' : 'none'
		);

		$policy_links = [
			[
				'url'   => $opts['privacy_url'],
				'label' => __( 'Privacy policy', 'consentinel-cookie-consent' ),
			],
			[
				'url'   => $opts['cookie_policy_url'],
				'label' => __( 'Cookie policy', 'consentinel-cookie-consent' ),
			],
			[
				'url'   => $opts['terms_url'],
				'label' => __( 'Terms of Use', 'consentinel-cookie-consent' ),
			],
		];
		$policy_links = array_values(
			array_filter(
				$policy_links,
				static function ( $l ) {
					return ! empty( $l['url'] );
				}
			)
		);
		?>
		<div class="cg-preview" aria-hidden="true">
			<div class="cg-preview__head">
				<span class="cg-preview__dot"></span><span class="cg-preview__dot"></span><span class="cg-preview__dot"></span>
				<span class="cg-preview__label"><?php esc_html_e( 'Live preview', 'consentinel-cookie-consent' ); ?></span>
			</div>
			<div class="cg-preview__stage">
				<div id="cg-preview-root" class="cg-root" data-position="<?php echo esc_attr( $opts['banner_position'] ); ?>" data-layout="<?php echo esc_attr( $opts['banner_layout'] ); ?>" data-box-align="<?php echo esc_attr( $opts['banner_box_align'] ); ?>" style="<?php echo esc_attr( $preview_style ); ?>">
					<div class="cg-banner" role="presentation">
						<button type="button" class="cg-banner__close" tabindex="-1" title="<?php esc_attr_e( 'Close and Accept', 'consentinel-cookie-consent' ); ?>">&times;</button>
						<div class="cg-body">
							<span class="cg-title" data-cg-pv="title"><?php echo esc_html( $opts['banner_title'] ); ?></span>
							<p class="cg-message" data-cg-pv="message"><?php echo esc_html( $opts['banner_message'] ); ?></p>
							<p class="cg-links" data-cg-pv="links"<?php echo empty( $policy_links ) ? ' hidden' : ''; ?>>
								<?php
								$parts = array_map(
									static function ( $l ) {
										return '<a href="' . esc_url( $l['url'] ) . '" tabindex="-1">' . esc_html( $l['label'] ) . '</a>';
									},
									$policy_links
								);
								echo wp_kses( implode( ' <span class="cg-links__sep" aria-hidden="true">&middot;</span> ', $parts ), Frontend::BRANDBAR_ALLOWED_HTML );
								?>
							</p>
						</div>
						<div class="cg-actions">
							<button type="button" class="cg-btn cg-btn--ghost" data-cg-pv="prefs" tabindex="-1"<?php echo empty( $opts['show_preferences'] ) ? ' hidden' : ''; ?>><?php esc_html_e( 'Preferences', 'consentinel-cookie-consent' ); ?></button>
							<button type="button" class="cg-btn cg-btn--primary" data-cg-pv="decline" tabindex="-1"><?php esc_html_e( 'Reject all', 'consentinel-cookie-consent' ); ?></button>
							<button type="button" class="cg-btn cg-btn--primary" tabindex="-1"><?php esc_html_e( 'Accept all', 'consentinel-cookie-consent' ); ?></button>
						</div>
					</div>
				</div>
			</div>
			<p class="description cg-preview__note"><?php esc_html_e( 'Approximate preview — updates live as you edit. The “Powered by Consentinel” strip and the preferences modal are not shown here; the message renders as plain text.', 'consentinel-cookie-consent' ); ?></p>
		</div>
		<?php
	}

	/* ---------- Tab: Scan results ---------- */

	/**
	 * Deep link into this site's Scan tab in Cloud. Uses cloud_base_url() so
	 * self-hosted and staging keep working — never a literal.
	 */
	protected function cloud_scan_url(): string {
		$site_id = get_option( Bridge::OPT_SITE_ID, '' );
		return Bridge::cloud_base_url() . '/sites/' . rawurlencode( (string) $site_id ) . '/scan';
	}

	/**
	 * Cloud's crawl verdict, rendered at the top of the bridged Scan tab.
	 *
	 * EVERY NUMBER HERE IS CLOUD'S. The plugin measured none of it, and the
	 * panel says so — a bridged site's local scanner cannot see what a real
	 * browser crawl sees, and presenting the two at equal weight is the exact
	 * confusion this panel exists to remove.
	 *
	 * Verdict copy is echoed from the payload, never mapped locally: those
	 * strings are legally load-bearing and already live in two Cloud-side maps
	 * that must change together. A third copy here would drift silently.
	 */
	protected function render_cloud_scan_panel(): void {
		$stored = Bridge::scan_summary();
		$blob   = is_array( $stored['blob'] ?? null ) ? $stored['blob'] : [];
		$scan   = $blob['scan'] ?? null;
		/*
		 * TWO empty states, not one, because they are different facts and
		 * collapsing them puts a false sentence on a compliance panel.
		 *
		 *   Cloud ANSWERED and said no completed crawl (a stored
		 *   `{v:1, scan:null}`) — a fact about the SITE.
		 *
		 *   Nothing has ever been stored (`Bridge::scan_summary() === []`, or
		 *   a stored blob whose `scan` is neither an object nor null) — a fact
		 *   about the CONNECTION: Cloud not yet redeployed with the route, a
		 *   plugin build older than the route (404s forever), a failed pull,
		 *   or simply no sync yet.
		 *
		 * The second state is the whole already-paired fleet during rollout —
		 * including sites that DO have real crawls — so the single sentence
		 * this replaced ("Cloud has not completed a crawl of this site yet")
		 * was false for every one of them.
		 */
		$cloud_said_no_crawl = array_key_exists( 'scan', $blob ) && null === $blob['scan'];
		$url                 = $this->cloud_scan_url();
		?>
		<div class="cg-cloud-panel">
			<div class="cg-cloud-head">
				<span class="cg-cloud-eyebrow"><?php esc_html_e( 'Consentinel Cloud — deep crawl', 'consentinel-cookie-consent' ); ?></span>
			</div>
			<?php if ( ! is_array( $scan ) ) : ?>
				<p class="cg-cloud-empty">
					<?php if ( $cloud_said_no_crawl ) : ?>
						<?php esc_html_e( 'Consentinel Cloud has not completed a crawl of this site yet. Once it has, the verdict and what it measured appear here.', 'consentinel-cookie-consent' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'No crawl results have reached this site yet. Either Consentinel Cloud has not crawled this site, or this site has not been able to read a result from Cloud — nothing about your trackers is being claimed here either way. Open the dashboard to see what Cloud has.', 'consentinel-cookie-consent' ); ?>
					<?php endif; ?>
				</p>
			<?php else : ?>
				<h3 class="cg-cloud-verdict cg-cloud-verdict--<?php echo esc_attr( (string) ( $scan['verdict'] ?? 'unknown' ) ); ?>">
					<?php echo esc_html( (string) ( $scan['title'] ?? '' ) ); ?>
				</h3>
				<p class="cg-cloud-blurb"><?php echo esc_html( (string) ( $scan['blurb'] ?? '' ) ); ?></p>
				<div class="cg-cloud-stats">
					<?php
					$counts = is_array( $scan['counts'] ?? null ) ? $scan['counts'] : [];
					$cells  = [
						'gated'     => __( 'CIPA exposure', 'consentinel-cookie-consent' ),
						'tracking'  => __( 'Collects data', 'consentinel-cookie-consent' ),
						'asset'     => __( 'Asset delivery', 'consentinel-cookie-consent' ),
						'necessary' => __( 'Strictly necessary', 'consentinel-cookie-consent' ),
					];
					foreach ( $cells as $key => $label ) :
						?>
						<div class="cg-cloud-stat">
							<span class="cg-cloud-stat__n"><?php echo esc_html( number_format_i18n( (int) ( $counts[ $key ] ?? 0 ) ) ); ?></span>
							<span class="cg-cloud-stat__l"><?php echo esc_html( $label ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
				<p class="cg-cloud-meta">
					<?php
					/*
					 * The AGE of the crawl, not just its size. Display data
					 * has to go visibly stale (spec §3) — without this a
					 * six-month-old verdict renders identically to
					 * yesterday's, and a `v:2` payload this build rejects
					 * would freeze the panel on the old blob indefinitely
					 * with nothing on screen saying so.
					 *
					 * Guarded rather than trusted: `crawledAt` arrives over
					 * the wire from a service that deploys independently, so
					 * an absent or unparseable value drops the age clause
					 * (second printf) instead of printing a fabricated one.
					 */
					$crawled_at = strtotime( (string) ( $scan['crawledAt'] ?? '' ) );
					$pages      = number_format_i18n( (int) ( $scan['pagesCrawled'] ?? 0 ) );
					$cadence    = (string) ( $scan['cadence'] ?? '' );
					if ( is_int( $crawled_at ) && $crawled_at > 0 ) {
						printf(
							/* translators: 1: page count, 2: human-readable age e.g. "3 days", 3: cadence word */
							esc_html__( 'Measured by Consentinel Cloud across %1$s pages, %2$s ago. Automatic crawls: %3$s.', 'consentinel-cookie-consent' ),
							esc_html( $pages ),
							esc_html( human_time_diff( $crawled_at ) ),
							esc_html( $cadence )
						);
					} else {
						printf(
							/* translators: 1: page count, 2: cadence word */
							esc_html__( 'Measured by Consentinel Cloud across %1$s pages. Automatic crawls: %2$s.', 'consentinel-cookie-consent' ),
							esc_html( $pages ),
							esc_html( $cadence )
						);
					}
					?>
				</p>
			<?php endif; ?>
			<p class="cg-cloud-actions">
				<a class="button button-primary" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Open in Consentinel Cloud', 'consentinel-cookie-consent' ); ?>
				</a>
				<span class="description"><?php esc_html_e( 'Sign-in required.', 'consentinel-cookie-consent' ); ?></span>
			</p>
			<p class="description"><?php esc_html_e( 'Compliance tooling, not legal advice.', 'consentinel-cookie-consent' ); ?></p>
		</div>
		<?php
	}

	protected function render_tab_scan(): void {
		$opts   = Settings::get();
		$report = Scanner::get_report();
		$cats   = consentinel_category_labels();
		// Same predicate as the Settings-tab lock (Bridge::frontend_locked(),
		// spec §4): per-tracker Category/Blocking-mode are Cloud-owned once
		// bridged + published. The scanner itself, page selection, and
		// rescanning stay live below regardless, and so does the file-scan
		// results table — it is FILE-derived (which tracker code exists in
		// this server's theme/plugins), not something Cloud's crawl can
		// see, so it stays. Only the table's Status column is removed when
		// bridged: that column is the LIVE-CHECK result (what actually
		// loaded in a browser), which has no consumer once Cloud's own
		// crawl verdict — rendered just below via render_cloud_scan_panel()
		// — is the authoritative answer to that exact question. Category/
		// Blocking-mode render as read-only "managed by Cloud" pills either
		// way (see the $cloud_locked branch inside the table below); a short
		// heading + caveat is prepended explaining what the kept table is
		// and is not.
		$cloud_locked = class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked();

		/*
		 * ONE label, two consumers. Bridged, this button scans source files and
		 * does NOT chain a live check (Scanner::should_run_live_check()), so
		 * "+ verify" promises something it no longer does. The page-selection
		 * hint further down names the button by its label, so hoisting it here
		 * is what stops that hint pointing at a button that isn't on screen.
		 * The submitted action value ('scan') is untouched — only the label.
		 */
		$scan_button = $cloud_locked
			? __( 'Scan source files', 'consentinel-cookie-consent' )
			: __( 'Scan + verify', 'consentinel-cookie-consent' );

		if ( $cloud_locked ) {
			$this->render_cloud_scan_panel();
		}
		?>
		<?php $this->render_autoblock_warning( true ); ?>

		<details class="cg-disclosure cg-disclosure--info">
			<summary><?php esc_html_e( 'How detection works', 'consentinel-cookie-consent' ); ?></summary>
			<?php if ( $cloud_locked ) : ?>
				<?php
				/*
				 * Bridged copy. The local wording below is false here in two
				 * places, and both were shipped statements about how the
				 * product works, not cosmetics: (a) "only those are shown to
				 * visitors in the preferences modal" — bridged + published,
				 * Frontend::boot_data() builds that modal from Cloud's blob
				 * and the local banner is suppressed entirely; (b) "Source
				 * scan also auto-triggers a live check" — Scanner::run()'s
				 * chained call is gated by should_run_live_check(), which is
				 * false whenever Bridge::frontend_locked() is.
				 */
				?>
				<p style="margin:0 0 8px">
					<?php esc_html_e( 'The scan below looks for known tracker signatures inside the source code of your active theme and plugins. A match means the tracker code is present in a file — it does NOT mean the tracker is actively loading on your pages, and this scan never executes JavaScript, so it cannot tell you what any visitor actually received. What visitors receive is measured by Consentinel Cloud, in the panel above: a real browser across your site, twice, before and after consent. While this site is connected to Cloud, Cloud also builds the visitor preferences modal from its own published configuration — not from this scan.', 'consentinel-cookie-consent' ); ?>
				</p>
				<p style="margin:0">
					<?php esc_html_e( 'The source scan runs automatically once a week and after activation, and you can re-run it any time after changing plugin configs. It no longer chains a local live check while this site is connected to Consentinel Cloud — Cloud\'s crawl above is the measurement that is kept current. "Re-verify only" still forces a local live check on demand if you specifically want one.', 'consentinel-cookie-consent' ); ?>
				</p>
			<?php else : ?>
				<p style="margin:0 0 8px">
					<?php esc_html_e( 'The scanner looks for known tracker signatures inside the source code of your active theme and plugins. A match means the tracker code is present in a file — it does NOT always mean the tracker is actively loading on your pages. The follow-up live check fetches your home page and other pages on your site and confirms which trackers actually render there; only those are shown to visitors in the preferences modal. It reads server-rendered HTML only and never runs JavaScript, so a tag injected at runtime by Google Tag Manager or a header-snippet plugin stays invisible no matter how many pages it checks — that is why "not seen" below is not the same as "confirmed absent."', 'consentinel-cookie-consent' ); ?>
				</p>
				<p style="margin:0">
					<?php esc_html_e( 'Both steps run automatically once a week and after activation. Source scan also auto-triggers a live check, so you only need one click. Re-run manually any time after changing plugin configs.', 'consentinel-cookie-consent' ); ?>
				</p>
			<?php endif; ?>
		</details>

		<?php
		/**
		 * Site-specific blind spots, rendered above the general disclaimer
		 * below (which stays — it covers the page-selection limit and the
		 * legal hedge). This block is conditional on purpose: a warning that
		 * shows on every site regardless of findings stops being read.
		 */
		foreach ( consentinel_blind_spots( $report ) as $spot ) :
			/*
			 * The 'unverified' spot is UNSATISFIABLE on a bridged + published
			 * site, so rendering it would be a permanent instruction to click
			 * a button that cannot comply. consentinel_blind_spots() returns
			 * it whenever `live_checked` is empty and source hits exist, and
			 * Scanner::should_run_live_check() stops `live_checked` ever
			 * advancing while bridged — so a site that bridges before ever
			 * running a live check (the normal onboarding path for a new
			 * Cloud customer) would show it forever, directly beneath Cloud's
			 * own verdict, and the "Scan + verify" button it names no longer
			 * performs a live check at all.
			 *
			 * SUPPRESSED rather than reworded: the notice's whole frame is
			 * "nothing here is confirmed to load for a visitor," and that
			 * question is now answered — better, by measurement — in the
			 * panel directly above. Reworded copy would restate a weak local
			 * signal beside a strong Cloud one, which is the exact
			 * conflation this branch exists to remove, and it would be a
			 * fifth place the same claim has to stay in sync. The bridged
			 * "How detection works" copy above already names "Re-verify
			 * only" as the on-demand escape hatch.
			 *
			 * 'container' is deliberately NOT suppressed: it fires only on a
			 * VERIFIED-LOADING tag manager, so it can only appear on a site
			 * that did run a live check, and it reports a real blind spot.
			 */
			if ( $cloud_locked && 'unverified' === $spot['id'] ) {
				continue;
			}
			if ( $spot['id'] === 'unverified' ) :
				?>
				<div class="notice notice-info inline" style="margin: 12px 0">
					<p style="margin:8px 0"><strong><?php esc_html_e( 'These results are source-only so far.', 'consentinel-cookie-consent' ); ?></strong></p>
					<p style="margin:0 0 8px">
						<?php esc_html_e( 'The source scan found tracker code in your theme or plugins, but the live check has not run yet — so nothing here is confirmed to actually load for a visitor. Click "Scan + verify" to check.', 'consentinel-cookie-consent' ); ?>
					</p>
				</div>
			<?php elseif ( $spot['id'] === 'container' ) : ?>
				<div class="notice notice-warning inline" style="margin: 12px 0">
					<p style="margin:8px 0"><strong>
					<?php
						printf(
							/* translators: %s: comma-separated tag manager names, e.g. "Google Tag Manager" */
							esc_html__( 'This scan found %s — and cannot see what it loads.', 'consentinel-cookie-consent' ),
							esc_html( implode( ', ', $spot['trackers'] ) )
						);
					?>
					</strong></p>
					<p style="margin:0 0 8px">
						<?php esc_html_e( 'A tag manager loads its tags from the vendor at runtime, chosen by whoever manages the container. This check reads server HTML and does not execute JavaScript, so those tags are invisible to it — including any that fire before consent. Your tracker list below is therefore incomplete by an amount this scan cannot measure.', 'consentinel-cookie-consent' ); ?>
					</p>
					<p style="margin:0 0 8px">
						<?php esc_html_e( 'Consentinel Cloud runs a real browser across your site, twice — before and after consent — and reports what actually fires. The free tier covers 100 pages.', 'consentinel-cookie-consent' ); ?>
					</p>
					<p style="margin:0 0 8px">
						<a class="button" href="<?php echo esc_url( 'https://app.consentinel.co/login?utm_source=wp_plugin&utm_medium=scan_blind_spot&utm_campaign=gtm_container' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Run a free Cloud scan', 'consentinel-cookie-consent' ); ?></a>
					</p>
				</div>
				<?php
			endif;
		endforeach;
		?>

		<details class="cg-disclosure cg-disclosure--warning">
			<summary><?php esc_html_e( 'This scan is a discovery aid, not a complete legal audit.', 'consentinel-cookie-consent' ); ?></summary>
			<p style="margin:0 0 8px">
				<?php
				printf(
					/* translators: %d: max number of pages checked per live-check run */
					esc_html__( 'The live check reads server-rendered HTML from up to %d pages on your site — your home page, any pages you select below, and pages WordPress already knows about. It does NOT execute JavaScript, so it cannot see tags injected at runtime by Google Tag Manager or a header-snippet plugin (the raw HTML shows only the loader, not what it injects), or cookies set after a visitor interacts. Checking more pages does not change that.', 'consentinel-cookie-consent' ),
					(int) Scanner::MAX_SCAN_URLS
				);
				?>
			</p>
			<p style="margin:0">
				<?php esc_html_e( 'Use these results to help build and gate your tracker inventory — but verify GTM-loaded and multi-page trackers separately, and have your counsel confirm your overall compliance. California\'s CIPA (and CCPA/CPRA) — plus GDPR/ePrivacy for EU visitors — require you to know your trackers and block non-essential ones before consent; no scan alone discharges that duty.', 'consentinel-cookie-consent' ); ?>
			</p>
		</details>

		<form method="post" action="">
			<?php wp_nonce_field( 'consentinel_save' ); ?>
			<input type="hidden" name="tab" value="scan">

			<p class="description">
				<?php if ( $report['generated'] ) : ?>
					<?php
					printf(
						/* translators: 1: time ago, 2: count */
						esc_html__( 'Last source scan: %1$s ago. Found %2$d tracker(s) in the active theme and plugins.', 'consentinel-cookie-consent' ),
						esc_html( human_time_diff( $report['generated'] ) ),
						count( $report['hits'] )
					);
					?>
				<?php else : ?>
					<?php esc_html_e( 'No scan has been run yet.', 'consentinel-cookie-consent' ); ?>
				<?php endif; ?>
				<?php if ( ! empty( $report['live_checked'] ) ) : ?>
					<br>
					<?php
					/*
					 * Bridged: the live check no longer runs on its own
					 * (Scanner::should_run_live_check()), so every figure on
					 * this line is frozen at whatever the last run found —
					 * possibly months ago — while the source-scan line
					 * directly above it stays current, because the source
					 * scan DOES still run weekly. Present-tense "verified
					 * loading" beside a current timestamp read as a live
					 * statement about the site. The clause names the pause;
					 * the figures are reported in the past tense.
					 */
					?>
					<?php if ( $cloud_locked ) : ?>
						<?php
						printf(
							/* translators: 1: time ago, 2: tracker count, 3: page count */
							esc_html__( 'Last local live check: %1$s ago — paused while this site is connected to Consentinel Cloud, so these figures are frozen at that run and do not describe the site now. It found %2$d tracker(s) loading across %3$d page(s) at the time.', 'consentinel-cookie-consent' ),
							esc_html( human_time_diff( $report['live_checked'] ) ),
							count( (array) $report['live_hits'] ),
							(int) $report['live_pages_scanned']
						);
						?>
					<?php else : ?>
						<?php
						printf(
							/* translators: 1: time ago, 2: tracker count, 3: page count */
							esc_html__( 'Last live check: %1$s ago. %2$d tracker(s) verified loading across %3$d page(s).', 'consentinel-cookie-consent' ),
							esc_html( human_time_diff( $report['live_checked'] ) ),
							count( (array) $report['live_hits'] ),
							(int) $report['live_pages_scanned']
						);
						?>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( ! empty( $report['live_errors'] ) ) : ?>
					<br>
					<span style="color:#a00">
					<?php
						$msgs = [];
					foreach ( (array) $report['live_errors'] as $e ) {
						$msgs[] = $e['url'] . ' — ' . $e['error'];
					}
						printf(
							/* translators: %s: list of "page — error" */
							esc_html__( 'Could not fetch: %s', 'consentinel-cookie-consent' ),
							esc_html( implode( '; ', $msgs ) )
						);
					?>
					</span>
				<?php endif; ?>
				<?php if ( ! empty( $report['live_skipped'] ) ) : ?>
					<br>
					<span style="color:#a00">
					<?php
						$labels = (array) $report['live_skipped'];
						printf(
							/* translators: 1: number of pages not reached, 2: list of page labels */
							esc_html__( '%1$d page(s) not checked — the time budget ran out before reaching: %2$s', 'consentinel-cookie-consent' ),
							count( $labels ),
							esc_html( implode( ', ', $labels ) )
						);
					?>
					</span>
				<?php endif; ?>
				<?php if ( ! empty( $report['live_truncated'] ) ) : ?>
					<br>
					<span style="color:#a00">
					<?php
						printf(
							/* translators: 1: number of pages never added to the scan list, 2: the page cap */
							esc_html__( '%1$d additional page(s) on this site were not included in the scan at all — the %2$d-page limit was already full before they were reached. This is different from the time-budget warning above: these pages never had a chance to be checked.', 'consentinel-cookie-consent' ),
							(int) $report['live_truncated'],
							(int) Scanner::MAX_SCAN_URLS
						);
					?>
					</span>
				<?php endif; ?>
			</p>
			<div class="cg-actions-row">
				<button type="submit" name="consentinel_action" value="scan" class="button button-primary"><?php echo esc_html( $scan_button ); ?></button>
				<button type="submit" name="consentinel_action" value="live-check" class="button"><?php esc_html_e( 'Re-verify only (skip source scan)', 'consentinel-cookie-consent' ); ?></button>
			</div>

			<?php
			$pages    = $this->discover_pages();
			$selected = (array) $opts['scan_urls'];
			?>
			<details class="cg-scan-pages"<?php echo ! empty( $selected ) ? ' open' : ''; ?>>
				<summary>
					<?php
					printf(
						/* translators: 1: number of operator-selected pages, 2: max pages checked per run */
						esc_html__( 'Pages to scan — home + %1$d selected + WordPress-discovered pages, up to %2$d total', 'consentinel-cookie-consent' ),
						count( $selected ),
						(int) Scanner::MAX_SCAN_URLS
					);
					?>
				</summary>
				<p class="description" style="margin:8px 0">
					<?php
					printf(
						/* translators: %1$d: max pages checked per run (used twice) */
						esc_html__( 'The home page is always checked. WordPress-discovered published pages and posts are included automatically — you do not have to select them here. Pages you DO select below are checked first, ahead of auto-discovered ones, so a checkout, contact, or landing page you name is guaranteed a slot even on a site with more published pages than the %1$d-page limit. Up to %1$d pages are checked per run; more pages means a slower scan. This still reads server HTML only — it does not execute JavaScript, so GTM-injected tags stay invisible.', 'consentinel-cookie-consent' ),
						(int) Scanner::MAX_SCAN_URLS
					);
					?>
				</p>

				<label style="display:block;margin:4px 0;color:#50575e">
					<input type="checkbox" checked disabled> <strong><?php esc_html_e( 'Home', 'consentinel-cookie-consent' ); ?></strong> <?php echo esc_html( home_url( '/' ) ); ?> <em>(<?php esc_html_e( 'always scanned', 'consentinel-cookie-consent' ); ?>)</em>
				</label>

				<?php if ( empty( $pages ) ) : ?>
					<p><?php esc_html_e( 'No published pages or posts found.', 'consentinel-cookie-consent' ); ?></p>
				<?php else : ?>
					<div class="cg-scan-pages__list">
						<?php foreach ( $pages as $pg ) : ?>
							<label style="display:block;margin:4px 0">
								<input type="checkbox" name="cg[scan_urls][]" value="<?php echo esc_attr( $pg['url'] ); ?>" <?php checked( in_array( $pg['url'], $selected, true ) ); ?>>
								<?php echo esc_html( $pg['title'] ); ?>
								<span style="color:#787c82">— <?php echo esc_html( wp_parse_url( $pg['url'], PHP_URL_PATH ) ?: $pg['url'] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<div class="cg-actions-row">
					<button type="submit" name="consentinel_action" value="save-overrides" class="button"><?php esc_html_e( 'Save page selection', 'consentinel-cookie-consent' ); ?></button>
					<span class="description">
					<?php
					printf(
						/* translators: %s: the label of the scan button above, e.g. "Scan + verify" */
						esc_html__( 'Or just click "%s" — your selection is applied automatically.', 'consentinel-cookie-consent' ),
						esc_html( $scan_button )
					);
					?>
					</span>
				</div>
			</details>

			<?php if ( ! empty( $report['hits'] ) ) : ?>
				<?php if ( $cloud_locked ) : ?>
					<h2><?php esc_html_e( 'Tracker code in this site\'s theme and plugins', 'consentinel-cookie-consent' ); ?></h2>
					<p class="description" style="max-width:70ch">
						<?php esc_html_e( 'This list comes from reading the files installed on this server — it shows what tracker code is present, not what visitors received. Consentinel Cloud\'s crawl above measures what actually loaded in a real browser. Neither can see what the other sees: this scan cannot tell you whether a tracker fired, and the crawl cannot see code that never ran.', 'consentinel-cookie-consent' ); ?>
					</p>
				<?php endif; ?>
				<div class="cg-table-wrap">
				<table class="cg-hits">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Tracker', 'consentinel-cookie-consent' ); ?></th>
							<?php if ( ! $cloud_locked ) : ?>
								<th><?php esc_html_e( 'Status', 'consentinel-cookie-consent' ); ?></th>
							<?php endif; ?>
							<th><?php esc_html_e( 'Vendor', 'consentinel-cookie-consent' ); ?></th>
							<th><?php esc_html_e( 'Category', 'consentinel-cookie-consent' ); ?></th>
							<th><?php esc_html_e( 'Blocking mode', 'consentinel-cookie-consent' ); ?></th>
							<th><?php esc_html_e( 'Personal data', 'consentinel-cookie-consent' ); ?></th>
							<th><?php esc_html_e( 'Found in', 'consentinel-cookie-consent' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						$mode_labels = consentinel_blocking_modes();
						// When "Block trackers" is off, no rules are emitted at all —
						// these selects still save, but nothing enforces them.
						$blocking_off = empty( $opts['auto_block'] );
						// Cloud's effective per-tracker enforcement, so the "managed by
						// Cloud" pills below state Cloud's values rather than the local
						// ones they used to show under that label. Empty when unbridged.
						$cloud_rules       = ( $cloud_locked && class_exists( __NAMESPACE__ . '\\Bridge' ) )
							? Bridge::cloud_tracker_rules()
							: [];
						$domains_map       = consentinel_tracker_domains();
							$cipa_risk_map = consentinel_cipa_risk();
						foreach ( $report['hits'] as $hit ) :
							$t        = $hit['tracker'];
							$current  = $opts['tracker_overrides'][ $t['id'] ] ?? $t['category'];
							$risk     = $cipa_risk_map[ $t['id'] ] ?? '';
								$mode = $opts['tracker_modes'][ $t['id'] ] ?? consentinel_tracker_default_mode( $t['id'], $current );
							/**
							 * Bridged: the pills say "managed by Cloud", so they must show
							 * CLOUD's values, not these local ones. Absence from Cloud's
							 * rules means Cloud enforces nothing for this tracker — that is
							 * an answer ('never'), not missing data, so it is safe to state.
							 * Only the category is genuinely unstated for an unruled
							 * tracker: Cloud publishes no category for something it does
							 * not gate, so the catalog value stands there and the pill must
							 * not claim Cloud authored it.
							 */
							$cloud_category_known = true;
							if ( $cloud_locked ) {
								if ( isset( $cloud_rules[ $t['id'] ] ) ) {
									$current = $cloud_rules[ $t['id'] ]['category'];
									$mode    = $cloud_rules[ $t['id'] ]['mode'];
								} else {
									$mode                 = 'never';
									$cloud_category_known = false;
								}
							}
							$has_domains = ! empty( $domains_map[ $t['id'] ] );
							$sources     = array_unique( array_column( $hit['locations'], 'source' ) );
							$status      = Scanner::status_for( $t['id'] );
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( $t['name'] ); ?></strong>
									<?php if ( $risk ) : ?>
										<div class="cg-cipa cg-cipa--<?php echo esc_attr( $risk ); ?>"><?php echo esc_html( consentinel_cipa_risk_label( $risk ) ); ?></div>
									<?php endif; ?>
								</td>
								<?php if ( ! $cloud_locked ) : ?>
								<td>
									<?php
									echo wp_kses( $this->status_chip_html( $status, $report ), self::CHIP_ALLOWED_HTML );
									if ( $status === 'active' && ! empty( $report['live_locations'][ $t['id'] ] ) ) {
										echo '<div class="cg-loc">' . esc_html__( 'on:', 'consentinel-cookie-consent' ) . ' '
											. esc_html( implode( ', ', (array) $report['live_locations'][ $t['id'] ] ) ) . '</div>';
									}
									?>
								</td>
								<?php endif; ?>
								<td><?php echo esc_html( $t['vendor'] ); ?></td>
								<td>
									<?php if ( $cloud_locked ) : ?>
										<?php
										// Cloud publishes no category for a tracker it does not
										// gate, so that value is the catalog's and the tag must
										// not attribute it to Cloud.
										echo wp_kses(
											$this->managed_value_html(
												'cat-' . $current,
												$cats[ $current ] ?? $current,
												$cloud_category_known ? null : __( 'not gated by Cloud', 'consentinel-cookie-consent' )
											),
											self::CHIP_ALLOWED_HTML
										);
										?>
									<?php else : ?>
										<select class="cg-select cg-select--cat" name="cg[tracker_overrides][<?php echo esc_attr( $t['id'] ); ?>]">
											<?php foreach ( $cats as $key => $label ) : ?>
												<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $current, $key ); ?>><?php echo esc_html( $label ); ?></option>
											<?php endforeach; ?>
										</select>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $cloud_locked ) : ?>
										<?php echo wp_kses( $this->managed_value_html( 'mode-' . $mode, $mode_labels[ $mode ] ?? $mode ), self::CHIP_ALLOWED_HTML ); ?>
									<?php else : ?>
										<select class="cg-select cg-select--mode<?php echo $blocking_off ? ' is-inert' : ''; ?>" name="cg[tracker_modes][<?php echo esc_attr( $t['id'] ); ?>]">
											<?php foreach ( $mode_labels as $mkey => $mlabel ) : ?>
												<option value="<?php echo esc_attr( $mkey ); ?>" <?php selected( $mode, $mkey ); ?>><?php echo esc_html( $mlabel ); ?></option>
											<?php endforeach; ?>
										</select>
										<?php if ( $blocking_off ) : ?>
											<div class="cg-loc cg-loc--warn"><?php esc_html_e( 'Not enforced — tracker blocking is off', 'consentinel-cookie-consent' ); ?></div>
										<?php elseif ( ! $has_domains ) : ?>
											<div class="cg-loc"><?php esc_html_e( 'Tag-only — no runtime domain to block', 'consentinel-cookie-consent' ); ?></div>
										<?php endif; ?>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $t['data'] ); ?></td>
								<td><?php echo esc_html( implode( ', ', $sources ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>

				<p class="description" style="margin-top:12px">
					<?php esc_html_e( 'Blocking mode: "Always block" never lets the tracker load; "Block until consent" lets it load only after the visitor consents to its category; "Never block" lets it always run. Enforcement matches the tracker\'s known domains in the browser (dynamically-inserted scripts, fetch/XHR/beacon requests, and tracking pixels), and — for scripts and stylesheets WordPress enqueues — server-side, before the page is sent. Test on staging first — aggressive blocking can break functional embeds (maps, fonts, reCAPTCHA).', 'consentinel-cookie-consent' ); ?>
				</p>
				<?php
				/**
				 * The one case where a mode shown above does NOT do what it says.
				 *
				 * A font or icon CDN arrives as `<link rel="stylesheet">`, which the
				 * browser's CSS pipeline fetches — touching none of the JS network APIs
				 * blocker.js patches, and firing no MutationObserver, since the node is
				 * already in the parsed HTML. Frontend::gate_enqueued_style() therefore
				 * handles it server-side, but for `always` ONLY: nothing can restore a
				 * <link> after consent, so gating an `until`-mode one would leave the
				 * font permanently dead, which is worse than ungated. See that method's
				 * docblock and FEATURES.md.
				 *
				 * So `until` on a stylesheet-delivered tracker is inert, and the pill
				 * above says "Block until consent" with nothing to indicate it. This
				 * note is deliberately NOT per-tracker: the plugin has no local record
				 * of which trackers arrived as stylesheets, and on a bridged site the
				 * per-tracker crawl evidence that answers it lives in Cloud on purpose
				 * (the bridge's scan-summary carries a verdict and counts, never
				 * per-tracker evidence). Naming the limitation and pointing at Cloud is
				 * therefore both the honest and the intended shape.
				 */
				?>
				<?php
				/*
				 * The edge-injection limit, stated where an operator can act on it.
				 *
				 * This sat only in a code comment on gate_enqueued_script() while the
				 * JS-execution blind spot got five admin strings and the stylesheet
				 * limit got the paragraph below. That asymmetry meant the one
				 * limitation we CANNOT fix was the one we never mentioned — and it is
				 * the one an operator can act on, because turning the feature off at
				 * the CDN is entirely in their hands.
				 *
				 * Deliberately not conditional on detecting Cloudflare: detection
				 * would key off a response header we cannot see from inside PHP on
				 * every host, and a limitation that appears only when we happen to
				 * notice it reads as "does not apply to you" the rest of the time.
				 */
				?>
				<p class="description cg-loc--warn" style="margin-top:8px">
					<?php esc_html_e( 'Note — scripts added by your CDN or host: Consentinel gates what WordPress renders, and it runs before anything on the page. A script injected AFTER WordPress finishes — Cloudflare\'s /cdn-cgi/ features such as Web Analytics, Rocket Loader or Zaraz, or an equivalent from your host or firewall — is added to the response on its way to the visitor, so no plugin on this server can gate it. Consentinel still blocks what such a script sends once it runs, but it cannot stop the browser fetching it. If you use those features and need pre-consent silence, turn them off at the CDN.', 'consentinel-cookie-consent' ); ?>
				</p>
				<p class="description cg-loc--warn" style="margin-top:8px">
					<?php esc_html_e( 'Note — web fonts and icon kits: these load as a stylesheet, which no consent tool can intercept in the browser. "Always block" does stop them, server-side. "Block until consent" does NOT — it is left alone deliberately, because a stylesheet cannot be restored after consent and gating it would break the font permanently. Since "Block until consent" is the usual default for these, treat it as not enforced for them.', 'consentinel-cookie-consent' ); ?>
					<?php if ( $cloud_locked ) : ?>
						<?php
						/*
						 * Deliberately does NOT promise "and where each one fired": the
						 * Scan tab's per-tracker provenance disclosure is paid-tier only,
						 * and a Free org can bridge — it would follow this sentence to
						 * Cloud and not find it. WHICH trackers is safe on every tier
						 * (Customize is ungated by design, and the Free teaser table
						 * carries the same note), so that is all this claims.
						 */
						esc_html_e( 'Consentinel Cloud shows which trackers this affects on your site.', 'consentinel-cookie-consent' );
						?>
					<?php endif; ?>
				</p>
				<?php if ( ! $cloud_locked ) : ?>
					<div class="cg-actions-row">
						<button type="submit" name="consentinel_action" value="save-overrides" class="button button-primary"><?php esc_html_e( 'Save categories & blocking modes', 'consentinel-cookie-consent' ); ?></button>
					</div>
				<?php endif; ?>
			<?php elseif ( $report['generated'] ) : ?>
				<p><?php esc_html_e( 'No known trackers were detected in your active theme or plugins.', 'consentinel-cookie-consent' ); ?></p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Renders Scanner::status_for()'s three-value classification as copy an
	 * operator can trust. That classification itself is untouched by this
	 * method and MUST stay exactly 'active' | 'dormant' | 'unverified' —
	 * Frontend::hooks() gates the visitor-facing consent modal on those
	 * literal strings and Export puts them in evidence artifacts verbatim.
	 * Only what gets PRINTED changes here.
	 *
	 * 'dormant' used to render as "Present, not loading" — read as proof the
	 * tracker was verified absent, when it only means "not found in the
	 * pages this run fetched." It now names that page count directly so the
	 * claim can't be mistaken for stronger than it is.
	 *
	 * @param string $status 'active' | 'dormant' | 'unverified' (or any other
	 *               value, which falls through to the 'unverified' label —
	 *               mirrors the previous default branch).
	 * @param array  $report Scanner::get_report() shape; only
	 *               'live_pages_scanned' is read, for the 'dormant' count.
	 */
	/**
	 * wp_kses() allowlist for status_chip_html() and managed_value_html(),
	 * the two chip-style renderers on the Scan tab. PUBLIC: dev/tests round-
	 * trips it against real helper output (`wp_kses( $html,
	 * self::CHIP_ALLOWED_HTML ) === $html`) — a wrong allowlist would
	 * silently strip markup the helper actually emits, which is the failure
	 * this defense-in-depth wrap exists to prevent, not merely satisfy a
	 * PHPCS sniff about.
	 */
	public const CHIP_ALLOWED_HTML = [
		'span' => [ 'class' => [], 'aria-hidden' => [] ],
	];

	protected function status_chip_html( string $status, array $report ): string {
		switch ( $status ) {
			case 'active':
				return '<span class="cg-chip cg-chip--active">' . esc_html__( 'Active', 'consentinel-cookie-consent' ) . '</span>';
			case 'dormant':
				$pages = (int) ( $report['live_pages_scanned'] ?? 0 );
				$label = sprintf(
					/* translators: %d: number of pages the live check fetched */
					_n( 'Not seen on the %d page checked', 'Not seen on the %d pages checked', $pages, 'consentinel-cookie-consent' ),
					$pages
				);
				return '<span class="cg-chip cg-chip--dormant">' . esc_html( $label ) . '</span>';
			default:
				return '<span class="cg-chip cg-chip--unverified">' . esc_html__( 'Unverified — no live check has run', 'consentinel-cookie-consent' ) . '</span>';
		}
	}

	/**
	 * Static "managed by Cloud" presentation of a Cloud-locked value, rendered
	 * in place of a disabled <select> on the Scan tab when the site is bridged +
	 * published (Bridge::frontend_locked()).
	 *
	 * PRESENTATION ONLY. The value shown is exactly what the live control would
	 * show, and the server-side lock guards (Bridge::frontend_locked() in the
	 * save path, Bridge::toggle_locked() in the ajax handler) are what actually
	 * prevent edits — this method changes none of that. A greyed, caret-bearing
	 * disabled dropdown reads as a broken widget; a tinted pill with a
	 * "· managed by Cloud" tag reads as the intentional managed state it is.
	 * Mirrors the dashboard design system's CategoryChip / StatusPill; the color
	 * modifier reuses the same triple as the matching live select (admin.css).
	 *
	 * Pure — string in, escaped HTML out. Unit-tested in
	 * dev/tests/test-frontend-bridge.php.
	 *
	 * @param string $variant Color modifier, e.g. 'cat-analytics' / 'mode-until'.
	 * @param string $label   Resolved value label (already localized).
	 */
	protected function managed_value_html( string $variant, string $label, ?string $tag = null ): string {
		return sprintf(
			'<span class="cg-managed cg-managed--%1$s"><span class="cg-managed__dot" aria-hidden="true"></span>%2$s</span>'
			. '<span class="cg-managed__tag">&middot; %3$s</span>',
			esc_attr( $variant ),
			esc_html( $label ),
			esc_html( null === $tag ? __( 'managed by Cloud', 'consentinel-cookie-consent' ) : $tag )
		);
	}

	/* ---------- Tab: Consent log ---------- */

	protected function render_tab_log(): void {
		global $wpdb;
		$table = $wpdb->prefix . Consent::LOG_TABLE;

		$per_page = 50;
		$page     = max( 1, absint( wp_unslash( $_GET['lpage'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination index, reduced to a positive integer.
		$offset   = ( $page - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at, ip_hash, method, choices, jurisdiction, gpc, gpc_signal FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
				$table,
				$per_page,
				$offset
			)
		);
		?>
		<?php $retention = (int) Settings::get( 'log_retention_months' ); ?>
		<p class="description">
			<?php
			printf(
				/* translators: 1: total log rows, 2: table name, 3: retention months */
				esc_html__( 'Server-side consent log — %1$d record(s) total. Stored in %2$s. Records older than %3$d month(s) are purged daily.', 'consentinel-cookie-consent' ),
				absint( $total ),
				'<code>' . esc_html( $table ) . '</code>',
				absint( $retention )
			);
			?>
		</p>

		<?php if ( $total === 0 ) : ?>
			<p><?php esc_html_e( 'No consent has been recorded yet.', 'consentinel-cookie-consent' ); ?></p>
		<?php else : ?>
			<div class="cg-table-wrap">
			<table class="cg-log">
				<thead>
					<tr>
						<th style="width:160px"><?php esc_html_e( 'When (UTC)', 'consentinel-cookie-consent' ); ?></th>
						<th style="width:100px"><?php esc_html_e( 'Region', 'consentinel-cookie-consent' ); ?></th>
						<th style="width:120px"><?php esc_html_e( 'Method', 'consentinel-cookie-consent' ); ?></th>
						<th><?php esc_html_e( 'Choices', 'consentinel-cookie-consent' ); ?></th>
						<th style="width:110px" title="<?php esc_attr_e( 'Sec-GPC header / browser signal as the page reported it. A dash means not reported (or a row from before 0.2.81) — never "no".', 'consentinel-cookie-consent' ); ?>"><?php esc_html_e( 'GPC', 'consentinel-cookie-consent' ); ?></th>
						<th style="width:100px"><?php esc_html_e( 'IP hash', 'consentinel-cookie-consent' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $rows as $r ) :
						$choices = json_decode( $r->choices, true ) ?: [];
						$summary = [];
						foreach ( $choices as $cat => $on ) {
							$summary[] = ( $on ? '✓ ' : '✗ ' ) . $cat;
						}
						?>
						<tr>
							<td><?php echo esc_html( $r->created_at ); ?></td>
							<td><code><?php echo esc_html( $r->jurisdiction ); ?></code></td>
							<td><code><?php echo esc_html( $r->method ); ?></code></td>
							<td><?php echo esc_html( implode( ' · ', $summary ) ); ?></td>
							<td><code><?php
								// Header / client, each: 1, 0, or "–" for NULL (not reported).
								$gpc_cell = static function ( $v ): string {
									return null === $v ? '–' : ( (int) $v ? '1' : '0' );
								};
								echo esc_html( $gpc_cell( $r->gpc ) . ' / ' . $gpc_cell( $r->gpc_signal ) );
							?></code></td>
							<td><code><?php echo esc_html( substr( $r->ip_hash, 0, 8 ) ); ?>…</code></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>

			<?php
			$total_pages = (int) ceil( $total / $per_page );
			if ( $total_pages > 1 ) :
				?>
				<p class="cg-pager">
					<?php
					for ( $i = 1; $i <= $total_pages; $i++ ) :
						$url = $this->page_url( 'log', [ 'lpage' => $i ] );
						if ( $i === $page ) {
							echo '<strong>' . absint( $i ) . '</strong> ';
						} else {
							echo '<a href="' . esc_url( $url ) . '">' . absint( $i ) . '</a> ';
						}
					endfor;
					?>
				</p>
			<?php endif; ?>

			<div class="cg-actions-row">
				<form method="post" action="">
					<?php wp_nonce_field( 'consentinel_save' ); ?>
					<input type="hidden" name="tab" value="log">
					<button type="submit" name="consentinel_action" value="download-log" class="button">
						<span class="dashicons dashicons-download" style="vertical-align:middle"></span>
						<?php esc_html_e( 'Download CSV', 'consentinel-cookie-consent' ); ?>
					</button>
				</form>
				<form method="post" action="" onsubmit="return confirm('<?php echo esc_js( __( 'Permanently delete all consent log records?', 'consentinel-cookie-consent' ) ); ?>');">
					<?php wp_nonce_field( 'consentinel_save' ); ?>
					<input type="hidden" name="tab" value="log">
					<button type="submit" name="consentinel_action" value="clear-log" class="button button-link-delete">
						<?php esc_html_e( 'Clear consent log', 'consentinel-cookie-consent' ); ?>
					</button>
				</form>
			</div>
		<?php endif; ?>

		<?php
		// Data-on-uninstall opt-in. OUTSIDE the "any records yet" branch on
		// purpose: an admin must be able to arm or disarm this before any
		// records exist, and the table survives an empty log too.
		//
		// This card is also where the "export before you destroy" offer lives.
		// It cannot live in uninstall.php — that runs headless when WordPress
		// deletes the plugin, with no UI and no response context, and by then
		// the decision is already made. The only moment an export can be
		// offered is before deletion, next to the switch that permits it.
		require_once CONSENTINEL_DIR . 'includes/uninstall-runner.php';
		global $wpdb;
		$cg_log_table   = $wpdb->prefix . Consent::LOG_TABLE;
		$cg_will_delete = consentinel_uninstall_should_delete_data();
		?>
		<div class="cg-card">
			<h2 class="cg-card__title"><?php esc_html_e( 'Data on uninstall', 'consentinel-cookie-consent' ); ?></h2>
			<div class="cg-card__body">
				<p class="description">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: database table name */
							__( 'Deleting this plugin removes its settings, but <strong>keeps your consent log</strong> (%s). Those records are your proof of consent — they are not reproducible by reinstalling, so they are preserved by default.', 'consentinel-cookie-consent' ),
							'<code>' . esc_html( $cg_log_table ) . '</code>'
						),
						[
							'strong' => [],
							'code'   => [],
						]
					);
					?>
				</p>

				<form method="post" action="" onsubmit="return ! this.delete_data.checked || confirm('<?php echo esc_js( __( 'Permanently destroy the consent log when this plugin is deleted? Download the CSV first if you may need these records.', 'consentinel-cookie-consent' ) ); ?>');">
					<?php wp_nonce_field( 'consentinel_save' ); ?>
					<input type="hidden" name="tab" value="log">
					<label style="display:block;margin:8px 0">
						<input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( $cg_will_delete ); ?>>
						<?php esc_html_e( 'Also delete the consent log when this plugin is deleted', 'consentinel-cookie-consent' ); ?>
					</label>
					<p class="description" style="margin:0 0 8px">
						<?php esc_html_e( 'Leave this off unless you are certain you no longer need the records. Deletion is permanent and cannot be undone from within WordPress.', 'consentinel-cookie-consent' ); ?>
					</p>
					<button type="submit" name="consentinel_action" value="save-uninstall" class="button">
						<?php esc_html_e( 'Save uninstall preference', 'consentinel-cookie-consent' ); ?>
					</button>
				</form>

				<?php if ( $cg_will_delete ) : ?>
					<div class="notice notice-warning inline" style="margin:12px 0 0">
						<p>
						<?php
						echo wp_kses(
							__( '<strong>Armed:</strong> deleting this plugin will permanently destroy the consent log. Download the CSV above first if these records could ever be needed — once the plugin is deleted they are gone. <em>Not legal advice.</em>', 'consentinel-cookie-consent' ),
							[
								'strong' => [],
								'em'     => [],
							]
						);
						?>
						</p>
					</div>
				<?php else : ?>
					<p class="description" style="margin:8px 0 0">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: %s: database table name */
								__( 'The table <code>%s</code> will remain in your database after deletion. Reinstalling the plugin picks the records back up; if you later want them gone, drop that table directly or re-enable this option before deleting.', 'consentinel-cookie-consent' ),
								esc_html( $cg_log_table )
							),
							[ 'code' => [] ]
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>

		<?php
		// Deliberately OUTSIDE the "any records yet" branch: the configuration
		// snapshot is meaningful even with an empty consent log (an empty log is
		// itself a fact worth preserving), so it must never be gated on log rows.
		$posture = Settings::get();
		?>
		<div class="cg-card">
			<h2 class="cg-card__title"><?php esc_html_e( 'Litigation preservation', 'consentinel-cookie-consent' ); ?></h2>
			<div class="cg-card__body">
				<p class="description">
					<?php
					echo wp_kses(
						__( 'Exports a timestamped JSON record of <strong>how this site was configured</strong> to treat trackers right now: compliance mode, whether blocking was actually being enforced, the resolved blocking decision for every tracker, the last scan result, and the consent-log date range. Includes a SHA-256 integrity hash. Intended to be handed to counsel under a litigation hold (CIPA / CCPA).', 'consentinel-cookie-consent' ),
						[ 'strong' => [] ]
					);
					?>
				</p>
				<p class="description">
					<?php
					echo wp_kses(
						__( 'It records <strong>configuration, not observed traffic</strong> — it does not prove which trackers did or did not fire for a given visitor. The file states its own limitations. Consent records themselves are the separate CSV export above. <em>Not legal advice.</em>', 'consentinel-cookie-consent' ),
						[
							'strong' => [],
							'em'     => [],
						]
					);
					?>
				</p>

				<?php if ( empty( $posture['auto_block'] ) ) : ?>
					<div class="notice notice-error inline" style="margin:12px 0">
						<p>
						<?php
						echo wp_kses(
							__( '<strong>Heads up before you export:</strong> tracker blocking is currently <strong>OFF</strong>, so no per-tracker blocking mode is being enforced. The export will record that accurately — it will show this site as <em>not</em> blocking. That is the honest state, and it is what the file will say.', 'consentinel-cookie-consent' ),
							[
								'strong' => [],
								'em'     => [],
							]
						);
						?>
						</p>
					</div>
				<?php endif; ?>

				<div class="cg-actions-row">
					<form method="post" action="">
						<?php wp_nonce_field( 'consentinel_save' ); ?>
						<input type="hidden" name="tab" value="log">
						<button type="submit" name="consentinel_action" value="export-config" class="button button-primary">
							<span class="dashicons dashicons-media-text" style="vertical-align:middle"></span>
							<?php esc_html_e( 'Export configuration snapshot (JSON)', 'consentinel-cookie-consent' ); ?>
						</button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * The only field in `cg` that legitimately carries HTML.
	 *
	 * Everything else the settings form posts is a hex colour, an enum, an
	 * integer, a URL, or a single line of plain text, so `sanitize_text_field()`
	 * is non-destructive for all of them. `banner_message` is rendered with
	 * `wp_kses_post()` on the front end, so running the text sanitizer over it
	 * at the read would silently strip the operator's `<strong>`/`<a>` markup
	 * out of their own banner copy — a data-loss bug produced by sanitizing
	 * harder, which is why a blanket `map_deep()` was NOT the fix here.
	 */
	const HTML_INPUT_KEYS = [ 'banner_message' ];

	/**
	 * The settings form's POST payload, sanitized at the read.
	 *
	 * SANITIZED HERE AS WELL AS DOWNSTREAM, deliberately. Every field is still
	 * sanitized to its real TYPE in save_settings_tab() / save_scan_tab() —
	 * `sanitize_hex_color()`, `esc_url_raw()`, `(int)`, enum whitelists — and
	 * that typed pass is what actually constrains the values. This pass exists
	 * so the constraint is visible AT THE READ, which is where WordPress.org's
	 * "sanitize early" guidance looks and where its review tooling reports
	 * from. The previous shape returned the raw array with a suppression
	 * explaining that the real sanitizing happened elsewhere; explaining is
	 * what this plugin already lost a review round doing.
	 *
	 * `map_deep()` recurses, which matters: `tracker_overrides`,
	 * `tracker_modes` and `scan_urls` all arrive as nested arrays.
	 *
	 * Callers are unchanged and must stay unchanged — every one of them is
	 * reached only through maybe_handle_post(), which runs
	 * current_user_can( 'manage_options' ) and check_admin_referer(
	 * 'consentinel_save' ) first.
	 *
	 * @return array
	 */
	protected function cg_input(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked by check_admin_referer( 'consentinel_save' ) in maybe_handle_post(), which is the only path that reaches any caller of this method; the sniff cannot follow that across the function boundary.
		$raw = map_deep( wp_unslash( $_POST['cg'] ?? [] ), 'sanitize_text_field' );
		if ( ! is_array( $raw ) ) {
			return [];
		}

		// Re-read the HTML-bearing field through the escaper it is actually
		// stored and rendered with, so the text sanitizer above cannot flatten
		// it. Read from $_POST again rather than "un-sanitizing" $raw — there
		// is no inverse of sanitize_text_field(), and pretending otherwise is
		// how a field silently loses its markup one release later.
		foreach ( self::HTML_INPUT_KEYS as $key ) {
			// GUARDED ON THE SANITIZED COPY, NOT THE SUPERGLOBAL, and that is
			// deliberate rather than incidental: $raw[$key] is a string exactly
			// when the posted value was a scalar, absent when it was absent, and
			// an array when `cg[banner_message][]=x` was posted — the
			// array-injection shape this plugin has shipped a bug from before.
			// So this reproduces the isset()+is_string() test without touching
			// $_POST a second time, which keeps the superglobal down to ONE
			// access here and therefore one annotation instead of three.
			if ( ! is_string( $raw[ $key ] ?? null ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- same nonce as above, checked in maybe_handle_post() before any caller reaches this method.
			$raw[ $key ] = wp_kses_post( wp_unslash( $_POST['cg'][ $key ] ?? '' ) );
		}

		return $raw;
	}

	protected function page_url( string $tab = 'settings', array $extra = [] ): string {
		$args = array_merge(
			[
				'page' => self::PAGE_SLUG,
				'tab'  => $tab,
			],
			$extra
		);
		// Top-level menu pages live under admin.php (not options-general.php);
		// the menu slug is registered via add_menu_page() in menu().
		return admin_url( 'admin.php?' . http_build_query( $args ) );
	}
}
