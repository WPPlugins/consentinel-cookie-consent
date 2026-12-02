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

	/** Script and style handle of the React admin app (build/index.js, build/index.css). */
	const HANDLE = 'consentinel-admin';

	/**
	 * The PHP admin's form actions, each with the screen that replaced it. A
	 * page left open across the update still posts them; maybe_handle_post()
	 * saves nothing and sends the admin to that screen with a message.
	 */
	const LEGACY_FORM_VIEWS = [
		'save-settings'  => 'settings',
		'scan'           => 'scan',
		'live-check'     => 'scan',
		'save-overrides' => 'scan',
		'save-uninstall' => 'log',
		'clear-log'      => 'log',
	];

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

	public function hooks(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'menu_icon_css' ] );
		add_action( 'admin_init', [ $this, 'redirect_legacy_url' ] );
		add_action( 'admin_init', [ $this, 'maybe_handle_post' ] );
		add_action( 'current_screen', [ $this, 'suppress_unrelated_admin_notices' ], 100 );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_filter( 'admin_body_class', [ $this, 'body_class' ] );
	}

	/**
	 * Keep the Consentinel workspace free of unrelated plugin marketing and
	 * license nags. This applies only to our own top-level page; every other
	 * wp-admin screen keeps WordPress's normal notice behavior.
	 *
	 * Consentinel's own notices are NOT re-registered here any more: The app
	 * renders every one of them from `state.notices` (Admin_Notices::collect())
	 * under its top bar, and the bridge redirect flags as a one-time toast. A
	 * native copy as well would print each warning twice on this screen.
	 *
	 * The one exception is the duplicate-install notice. It is emitted by the
	 * BAILING second copy of the plugin in consentinel.php, before any class
	 * exists, which is why it is a plain named function rather than a class
	 * callable; that copy may be an older build this release cannot change, so
	 * it stays a native WordPress notice. function_exists is the whole
	 * condition: The function is only ever defined when there IS a duplicate.
	 *
	 * NOT when the app's build is missing: Then there is no app to render
	 * Consentinel's notices, and removing the native ones would hide a warning
	 * such as "consent records could not be saved" on exactly the screen an
	 * operator opens to investigate. Every native notice stays, above render()'s
	 * "missing build" error.
	 *
	 * @param \WP_Screen $screen Current wp-admin screen.
	 * @return void
	 */
	public function suppress_unrelated_admin_notices( $screen ): void {
		if ( ! $screen || 'toplevel_page_' . self::PAGE_SLUG !== $screen->id ) {
			return;
		}
		if ( ! file_exists( $this->asset_file() ) ) {
			return;
		}

		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );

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

	/**
	 * Load the React admin app (src/, built to build/) on this screen only.
	 *
	 * The inline config is printed BEFORE the bundle and encoded with
	 * JSON_HEX_TAG | JSON_HEX_AMP, so a `</script>` or `&` anywhere in the
	 * payload (banner_message is operator HTML) cannot end the script tag or
	 * start an entity. This bundle is the whole of this screen: The
	 * PHP-rendered screens, and the script and stylesheet they used, are gone.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function assets( $hook ): void {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		$asset_file = $this->asset_file();
		if ( ! file_exists( $asset_file ) ) {
			return; // render() explains that the app has not been built.
		}
		$asset = require $asset_file;

		wp_enqueue_script( self::HANDLE, CONSENTINEL_URL . 'build/index.js', $asset['dependencies'], $asset['version'], true );
		wp_enqueue_style( self::HANDLE, CONSENTINEL_URL . 'build/index.css', [], $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		wp_set_script_translations( self::HANDLE, 'consentinel-cookie-consent', CONSENTINEL_DIR . 'languages' );

		wp_add_inline_script(
			self::HANDLE,
			'window.consentinelAdmin = ' . wp_json_encode( self::app_config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
			'before'
		);
	}

	/**
	 * The app's config, read once on load as `window.consentinelAdmin`.
	 *
	 * `toast` is the one-time message for a redirect back from a bridge action
	 * (the consentinel_bridge / consentinel_sync flags); the app shows it and
	 * then strips the flags from the URL so a reload does not repeat it.
	 * `forms` carries the nonces for the actions that stay plain form posts
	 * (downloads under consentinel_save, the Cloud connect redirect).
	 *
	 * @return array
	 */
	public static function app_config(): array {
		// The banner stylesheet URL exactly as the front end enqueues it: The
		// version-stamped staged copy when present, else the plain path + ?ver=.
		list( $preview_css, $preview_ver ) = Frontend::asset_ref( 'assets/css/banner.css', CONSENTINEL_VERSION, CONSENTINEL_DIR, CONSENTINEL_URL );
		if ( null !== $preview_ver ) {
			$preview_css = add_query_arg( 'ver', $preview_ver, $preview_css );
		}

		return [
			'pageUrl'       => admin_url( 'admin.php?page=' . self::PAGE_SLUG ),
			'version'       => CONSENTINEL_VERSION,
			// BUNDLED, never hot-linked. It once loaded from S3, which wp.org
			// flags twice over (plugins ship their assets; the request sent every
			// admin's IP to AWS, undisclosed). The S3 copy is gzip-encoded, so a
			// re-sync needs `curl --compressed` or the .svg is a gzip blob.
			'vendorLogo'    => CONSENTINEL_URL . 'assets/img/slistudios-logo-dark.svg',
			// The full Consentinel logo (shield + wordmark), shown in the top bar.
			'logoUrl'       => CONSENTINEL_URL . 'assets/img/consentinel-logo-01-gold-solid.svg',
			'previewCssUrl' => $preview_css,
			'adminPostUrl'  => admin_url( 'admin-post.php' ),
			'forms'         => [
				'consentinelSave' => wp_create_nonce( 'consentinel_save' ),
				'connect'         => wp_create_nonce( 'consentinel_connect' ),
			],
			// Read-only routing data: Each flag is reduced to a key and only
			// picks one of a fixed set of sentences; nothing is stored or acted on.
			'toast'         => Admin_View::toast_for_flags( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flags; presence and value only pick a message.
			'bootstrap'     => Admin_Rest::state_data(),
		];
	}

	/**
	 * Path of the build's asset manifest (dependencies + version). Its absence
	 * means the app was never built, which render() reports.
	 *
	 * @return string
	 */
	protected function asset_file(): string {
		return CONSENTINEL_DIR . 'build/index.asset.php';
	}

	/**
	 * Whether the current screen is the Consentinel app.
	 *
	 * @return bool
	 */
	protected function is_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'toplevel_page_' . self::PAGE_SLUG === $screen->id;
	}

	/**
	 * Tag the body on this screen, so app.css can take over the wp-admin canvas
	 * there and nowhere else.
	 *
	 * @param string $classes Admin body classes.
	 * @return string
	 */
	public function body_class( $classes ): string {
		return $this->is_screen() ? $classes . ' consentinel-screen' : (string) $classes;
	}

	/**
	 * The two downloads that stay plain form posts, the consent-log CSV and the
	 * configuration snapshot, so the browser handles each file response itself.
	 * This handler serves only those two: The app's other writes go through the
	 * REST routes under consentinel/v1/admin/ (Admin_Rest), and the Cloud and
	 * notice actions through their own admin-post handlers and links.
	 */
	public function maybe_handle_post(): void {
		if ( ! isset( $_POST['consentinel_action'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'consentinel-cookie-consent' ), 403 );
		}
		check_admin_referer( 'consentinel_save' );

		$action = sanitize_key( $_POST['consentinel_action'] );

		if ( $action === 'download-log' ) {
			$this->stream_log_csv();
			exit;
		}

		if ( $action === 'export-config' ) {
			$this->stream_config_snapshot();
			exit;
		}

		// A form from the PHP admin this app replaced, posted from a page left
		// open across the update. Nothing is saved (every write is a REST route
		// now, behind its own checks), but saying nothing would let the admin
		// believe the save worked: Send them to the matching screen, where the
		// app says the page was out of date (Admin_View::toast_for_flags()).
		if ( isset( self::LEGACY_FORM_VIEWS[ $action ] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&view=' . self::LEGACY_FORM_VIEWS[ $action ] . '&consentinel_stale_form=1' ) );
			$this->end_request();
		}
	}

	/**
	 * Ends the request after a redirect. A method so the dispatch test can
	 * observe it without the process exiting.
	 */
	protected function end_request(): void {
		exit;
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

	/**
	 * The app root. Everything on this screen is rendered by the React app.
	 *
	 * Inside the root sits a server-built FALLBACK that the app replaces when it
	 * starts (React clears the root on its first render). It shows only when
	 * the app never starts: JavaScript off, the bundle blocked by an optimizer
	 * or a security policy, a missing file, or another plugin's script error.
	 * The app's stylesheet keeps it hidden for a moment so a working app never
	 * flashes it, and shows it at once when the browser reports scripting is off.
	 *
	 * Deliberately NOT a `<noscript>`: That stays hidden whenever JavaScript is
	 * on, so a blocked or failing bundle left the screen blank.
	 *
	 * The fallback carries Consentinel's own notices (Admin_Notices::collect()),
	 * because suppress_unrelated_admin_notices() removed their native copies;
	 * without them a failed app would hide "consent records could not be saved"
	 * on exactly the screen an operator opens to investigate. And it carries the
	 * two evidence downloads, which maybe_handle_post() serves without the app.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! file_exists( $this->asset_file() ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Consentinel', 'consentinel-cookie-consent' ) . '</h1><div class="notice notice-error"><p>';
			esc_html_e( 'The admin app is missing its build files. Reinstall the plugin, or run "npm run build" in the plugin folder if you are developing it.', 'consentinel-cookie-consent' );
			echo '</p></div></div>';
			return;
		}
		echo '<div id="consentinel-app" class="cn-root"><div class="cn-fallback"><h1>' . esc_html__( 'Consentinel', 'consentinel-cookie-consent' ) . '</h1>';
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'The Consentinel screen did not load.', 'consentinel-cookie-consent' ) . '</strong> ';
		echo esc_html__( 'JavaScript may be off or blocked in this browser, or one of the files this screen needs did not load. Your settings have not changed. Reload the page. If this keeps happening, check for a script optimizer or a JavaScript error from another plugin.', 'consentinel-cookie-consent' ) . '</p></div>';
		self::echo_plain_notices( Admin_Notices::collect() );
		echo '<h2>' . esc_html__( 'Consent Records', 'consentinel-cookie-consent' ) . '</h2><p>' . esc_html__( 'The consent log and the configuration snapshot can still be downloaded here.', 'consentinel-cookie-consent' ) . '</p>';
		self::echo_download_form( 'download-log', __( 'Download consent log (CSV)', 'consentinel-cookie-consent' ) );
		self::echo_download_form( 'export-config', __( 'Export configuration snapshot (JSON)', 'consentinel-cookie-consent' ) );
		echo '</div></div>';
	}

	/**
	 * One evidence download as a plain form post to this screen, handled by
	 * maybe_handle_post() on admin_init under the consentinel_save nonce, the
	 * same request the app's download buttons send.
	 *
	 * @param string $action `download-log` or `export-config`.
	 * @param string $label  Button text (already translated).
	 */
	private static function echo_download_form( string $action, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">';
		echo '<input type="hidden" name="consentinel_action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'consentinel_save' ) ) . '" />';
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Admin_Notices::collect() as plain WordPress notices, for the
	 * `<noscript>`. Every value is escaped here, at its echo. A `get` action
	 * is a link; a `post` action is a real form with its fields, so it reaches
	 * its admin-post handler without JavaScript.
	 *
	 * @param array $notices Admin_Notices::collect().
	 */
	private static function echo_plain_notices( array $notices ): void {
		foreach ( $notices as $notice ) {
			$tone = ( 'error' === ( $notice['tone'] ?? '' ) ) ? 'error' : 'warning';
			echo '<div class="notice notice-' . esc_attr( $tone ) . '"><p>';
			if ( '' !== (string) ( $notice['title'] ?? '' ) ) {
				echo '<strong>' . esc_html( (string) $notice['title'] ) . '</strong> ';
			}
			echo esc_html( (string) ( $notice['body'] ?? '' ) ) . '</p>';
			foreach ( (array) ( $notice['actions'] ?? [] ) as $action ) {
				if ( 'post' === ( $action['method'] ?? '' ) ) {
					echo '<form method="post" action="' . esc_url( (string) $action['url'] ) . '">';
					foreach ( (array) ( $action['fields'] ?? [] ) as $name => $value ) {
						echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
					}
					echo '<button type="submit" class="button-link">' . esc_html( (string) $action['label'] ) . '</button></form>';
				} else {
					echo '<p><a href="' . esc_url( (string) $action['url'] ) . '">' . esc_html( (string) $action['label'] ) . '</a></p>';
				}
			}
			echo '</div>';
		}
	}

	/**
	 * The banner preview markup for the Settings screen, seeded from a set of
	 * settings. It uses the front-end banner's class names; the app renames the
	 * root to #consentinel-root so banner.css styles it (src/app/settings/
	 * model.js). The message is shown as plain text here (the live banner allows
	 * limited HTML).
	 *
	 * Built as a string so the React app can render an UNSAVED draft in a
	 * sandboxed iframe (POST /admin/preview). The markup carries no script and
	 * never loads banner.js or blocker.js; every interpolated value is escaped
	 * where it is echoed.
	 *
	 * @param array $opts Sanitized settings (the saved ones or a draft run through Admin_Service::sanitize_settings()).
	 */
	public static function preview_html( array $opts ): string {
		ob_start();
		self::echo_preview_markup( $opts );
		return (string) ob_get_clean();
	}

	/** The preview markup, echoed; each value is escaped at its own echo. */
	private static function echo_preview_markup( array $opts ): void {
		// Seed the same CSS custom properties the live banner uses, so the
		// preview reflects the colors in $opts (saved or draft).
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
}
