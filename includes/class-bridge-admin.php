<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cloud-connect admin surface. Deliberately its own file, apart from
 * class-admin.php (bridge spec §6). Handles the admin-post Cloud actions and
 * the OAuth-style return leg, and renders the two bridge notices (severance,
 * stale config) that print on every other wp-admin screen. The Cloud screen
 * itself is the React app's (Admin_View::cloud()).
 */
class Bridge_Admin {

	public static function hooks(): void {
		add_action( 'admin_init', [ __CLASS__, 'maybe_handle_callback' ] );
		add_action( 'admin_post_consentinel_connect', [ __CLASS__, 'start_connect' ] );
		add_action( 'admin_post_consentinel_bridge_refresh', [ __CLASS__, 'handle_refresh' ] );
		add_action( 'admin_post_consentinel_bridge_sync_now', [ __CLASS__, 'handle_sync_now' ] );
		add_action( 'admin_post_consentinel_bridge_disconnect', [ __CLASS__, 'handle_disconnect' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_severance_notice' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_stale_notice' ] );
		add_action( 'admin_post_consentinel_bridge_dismiss_stale', [ __CLASS__, 'handle_dismiss_stale' ] );
	}

	/**
	 * Allow-list the Cloud host for the NEXT redirect only.
	 *
	 * SCOPE IS THE POINT. This filter used to be registered unconditionally in
	 * hooks(), which made app.consentinel.co a valid wp_safe_redirect() target
	 * for EVERY redirect in wp-admin — including other plugins' — for the whole
	 * request. wp_safe_redirect()'s job is to refuse off-site targets, so
	 * widening it globally to serve two of our own calls hands every other
	 * caller a hole they did not ask for.
	 *
	 * Called immediately before each of the two off-site redirects instead.
	 * Both `exit` on the next line, so the widening cannot outlive the redirect
	 * it exists for, and there is nothing to unregister.
	 *
	 * TIMING IS UNCHANGED AND THAT MATTERS: the original comment warned against
	 * moving the registration to admin_init or later, because a rejected host is
	 * a SILENT fallback to wp-admin/ rather than an error. Registering one line
	 * above the call is strictly earlier than the call, so that hazard does not
	 * apply — what it warned about was registering AFTER the redirect ran.
	 */
	protected static function allow_cloud_redirect(): void {
		add_filter( 'allowed_redirect_hosts', [ __CLASS__, 'allow_cloud_host' ] );
	}

	/**
	 * wp_safe_redirect() validates the target host against this list and, on a
	 * rejection, falls back to wp-admin/ SILENTLY — no error, no log line, just
	 * a Connect button that appears to work and never leaves this site. Register
	 * the Cloud host here once so both off-site redirects below can use
	 * wp_safe_redirect() instead of carrying a SafeRedirect suppression.
	 *
	 * Reads Bridge::cloud_base_url() rather than a hardcoded string, so a
	 * filtered ('consentinel_cloud_base_url') or self-hosted Cloud base is
	 * allow-listed automatically.
	 *
	 * @param array $hosts Hosts already allowed by core / other plugins.
	 * @return array
	 */
	public static function allow_cloud_host( array $hosts ): array {
		$host = wp_parse_url( Bridge::cloud_base_url(), PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/** Nonce-checked kickoff: redirect the admin to Cloud's /connect. */
	public static function start_connect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'consentinel-cookie-consent' ) );
		}
		check_admin_referer( 'consentinel_connect' );
		$blocker = Bridge::connect_blocker();
		if ( '' !== $blocker ) {
			wp_safe_redirect( admin_url( 'admin.php?page=consentinel&view=cloud&consentinel_bridge=' . $blocker ) );
			exit;
		}
		// Allow-listed for this redirect only — see allow_cloud_redirect().
		// Without it wp_safe_redirect() silently falls back to wp-admin/ and
		// the Connect button appears to work while never leaving this site.
		self::allow_cloud_redirect();
		wp_safe_redirect( Bridge::build_connect_url() );
		exit;
	}

	/**
	 * Nonce-checked "Check again" as an admin-post action: Drop the cached
	 * status and go to the Cloud screen. No screen posts here since the PHP
	 * Cloud tab was removed (the app uses POST consentinel/v1/admin/cloud/refresh);
	 * the handler stays registered for a hand-built form post.
	 */
	public static function handle_refresh(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'consentinel-cookie-consent' ) );
		}
		check_admin_referer( 'consentinel_bridge_refresh' );
		Bridge::clear_status_cache();
		wp_safe_redirect( admin_url( 'admin.php?page=consentinel&view=cloud' ) );
		exit;
	}

	/**
	 * Pull the bridged config and the scan summary, and say what happened.
	 *
	 * ONE implementation behind the admin-post button and the REST route, so the
	 * two can never report different outcomes for the same sync.
	 *
	 * The button ran correctly and changed nothing whenever Cloud has no
	 * published config, and said nothing, so a correct no-op was
	 * indistinguishable from a broken button. The outcome is reported.
	 *
	 * @return string 'ok' | 'unpublished' | 'failed'
	 */
	public static function sync_now(): string {
		$pulled = Bridge::pull_config();
		Bridge::pull_scan_summary();
		return ! $pulled ? 'failed' : ( Bridge::awaiting_publish() ? 'unpublished' : 'ok' );
	}

	/**
	 * Nonce-checked "Sync config now" as an admin-post action: Pull the bridged
	 * config and go to the Cloud screen with the outcome flag, which the app
	 * shows once (Admin_View::toast_for_flags()). No screen posts here since
	 * the PHP Cloud tab was removed (the app uses POST
	 * consentinel/v1/admin/cloud/sync); the handler stays registered for a
	 * hand-built form post.
	 */
	public static function handle_sync_now(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'consentinel-cookie-consent' ) );
		}
		check_admin_referer( 'consentinel_bridge_sync_now' );
		$result = self::sync_now();
		wp_safe_redirect(
			admin_url( 'admin.php?page=consentinel&view=cloud&consentinel_sync=' . $result )
		);
		exit;
	}

	/**
	 * Nonce-checked "Disconnect": the deliberate, HARD teardown.
	 *
	 * unbridge() clears the token, config, ids and crons — unlike the automatic
	 * soft revert, which keeps the pairing so it can self-heal. This is the
	 * escape hatch for a site whose Cloud site is genuinely gone, where
	 * Reconnect cannot succeed.
	 */
	public static function handle_disconnect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'consentinel-cookie-consent' ) );
		}
		check_admin_referer( 'consentinel_bridge_disconnect' );
		Bridge::unbridge();
		wp_safe_redirect( admin_url( 'admin.php?page=consentinel&view=cloud&consentinel_bridge=disconnected' ) );
		exit;
	}

	/** Suppress the stale-config notice for 30 days (shared by the button and the REST route). */
	public static function dismiss_stale(): void {
		update_option( Bridge::OPT_STALE_DISMISSED_UNTIL, time() + 30 * DAY_IN_SECONDS, false );
	}

	/**
	 * Nonce-checked "Dismiss" for the stale-config notice. Suppresses it for 30
	 * days; a config refresh clears it sooner (Bridge::pull_config()).
	 */
	public static function handle_dismiss_stale(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'consentinel-cookie-consent' ) );
		}
		check_admin_referer( 'consentinel_bridge_dismiss_stale' );
		self::dismiss_stale();
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/** Return leg: Cloud redirected back with ?code&state&consentinel_bridge_cb=1. */
	public static function maybe_handle_callback(): void {
		if ( empty( $_GET['consentinel_bridge_cb'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth-style return leg; CSRF protection is the PKCE state compared with hash_equals() in Bridge::handle_callback(), not a WP nonce.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth return leg; validated by the PKCE state/verifier check in Bridge::handle_callback().
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this IS the CSRF token for the connect flow; hash_equals()'d against the stored transient in Bridge::handle_callback().
		$ok    = $code && $state && Bridge::handle_callback( $code, $state );

		// A successful pairing with nothing published in Cloud is the state the
		// onboarding walkthrough kept dead-ending in: the site is connected and
		// correctly still running its LOCAL banner, with no indication that one
		// publish completes the handover. Cloud is where that step lives, and
		// the operator just came from there, so send them back to finish rather
		// than leaving them on a WP screen whose controls look unchanged.
		//
		// Only when there is genuinely something left to do there — a site that
		// pairs with a published config already waiting is complete on arrival
		// and stays in WP.
		if ( $ok && Bridge::awaiting_publish() ) {
			$cloud = Bridge::cloud_site_url( '/customize' );
			if ( '' !== $cloud ) {
				// Same one-shot allow-listing as the outbound connect leg above.
				self::allow_cloud_redirect();
				wp_safe_redirect( $cloud );
				exit;
			}
		}

		$dest = admin_url( 'admin.php?page=consentinel&view=cloud&consentinel_bridge=' . ( $ok ? 'connected' : 'failed' ) );
		wp_safe_redirect( $dest );
		exit;
	}

	/**
	 * Persistent warning while Cloud is rejecting this site's connection.
	 *
	 * Reads OPTIONS ONLY — no HTTP — because it renders on every admin page.
	 * Deliberately NOT dismissible: this is a live, silent failure state (the
	 * site may be serving a bundle that no longer loads), and it disappears by
	 * itself the moment the condition resolves. A dismissed notice would
	 * restore the silence the whole feature exists to remove.
	 */
	public static function render_severance_notice(): void {
		$notice = self::severance_notice();
		if ( null === $notice ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( $notice['body'] ),
			esc_url( $notice['actions'][0]['url'] ),
			esc_html( $notice['actions'][0]['label'] )
		);
	}

	/**
	 * The severance notice as plain-text data, or null exactly when
	 * render_severance_notice() prints nothing. The notice has no separate
	 * heading, so `title` is empty; the sentence is the body.
	 *
	 * @return array{id:string,tone:string,title:string,body:string,actions:array}|null
	 */
	public static function severance_notice(): ?array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$state = Bridge::severance_state()['state'];
		if ( 'none' === $state ) {
			return null;
		}

		// $msg is built RAW here — plain translated text, no esc_html() at this
		// stage — and escaped exactly once, in render_severance_notice(). Escaping it
		// twice (once here, once there) would double-encode the apostrophes
		// already in these strings; escaping it only here left the printf()
		// call needing a suppression, since the sniff cannot see across the
		// assignment to know %1$s was already made safe.
		if ( 'reverted' === $state ) {
			$when = (int) get_option( Bridge::OPT_REVERTED_AT, 0 );
			$msg  = sprintf(
				/* translators: 1: human-readable grace window, e.g. "3 days" or "1 min" (filterable, so a literal day count can print "0 days"), 2: human-readable time diff, e.g. "3 days" */
				__( 'Consentinel Cloud rejected this site\'s connection for more than %1$s, so Consentinel went back to this site\'s own banner and blocking %2$s ago. Reconnect to let Cloud manage this site again, or disconnect to clear the connection.', 'consentinel-cookie-consent' ),
				human_time_diff( 0, Bridge::revoke_grace() ),
				$when ? human_time_diff( $when ) : __( 'recently', 'consentinel-cookie-consent' )
			);
		} else {
			$since = (int) get_option( Bridge::OPT_REVOKED_SINCE, 0 );
			$ago   = $since ? human_time_diff( $since ) : '';
			if ( 'suspected_serving' === $state ) {
				$msg = $ago
					? sprintf(
						/* translators: %s: human-readable time diff, e.g. "2 hours" */
						__( 'Consentinel Cloud has been rejecting this site\'s connection for %s. This site is still showing the last banner Cloud published, but if the site was removed from Cloud that banner\'s script may no longer load. Check this site in your Cloud dashboard, or disconnect to go back to this site\'s own Consentinel settings.', 'consentinel-cookie-consent' ),
						$ago
					)
					: __( 'Consentinel Cloud is rejecting this site\'s connection. This site is still showing the last banner Cloud published, but if the site was removed from Cloud that banner\'s script may no longer load. Check this site in your Cloud dashboard, or disconnect to go back to this site\'s own Consentinel settings.', 'consentinel-cookie-consent' );
			} else { // suspected_local — no Cloud config in force, visitors unaffected.
				$msg = __( 'Consentinel Cloud is rejecting this site\'s connection. This site is using its own Consentinel settings, so visitors are not affected. Reconnect or disconnect to clear this.', 'consentinel-cookie-consent' );
			}
		}

		return [
			'id'      => 'bridge_severance',
			'tone'    => 'warning',
			'title'   => '',
			'body'    => $msg,
			'actions' => [ self::cloud_view_action() ],
		];
	}

	/** The "Open the Cloud screen" link both bridge notices carry. */
	private static function cloud_view_action(): array {
		return [
			'label'  => __( 'Open the Cloud screen', 'consentinel-cookie-consent' ),
			'url'    => admin_url( 'admin.php?page=consentinel&view=cloud' ),
			'method' => 'get',
			'fields' => [],
		];
	}

	/**
	 * "Your Cloud settings haven't been updated in <span>" — for the wp-admin
	 * user who has no Cloud access (spec §0.2, persona C). Its job is to TRAVEL
	 * to their administrator, not to be acted on here.
	 *
	 * The span is rendered by human_time_diff(), so it reads "2 weeks" at the
	 * 14-day default and "1 min" under a filtered-down threshold — a plain
	 * "%d days" would print "0 days" during the spec's own live demonstration.
	 *
	 * Dismissible, unlike the severance notice, and the asymmetry is
	 * deliberate: the site is still WORKING (last-known-good renders and still
	 * blocks) and this reader cannot fix it. A permanent nag aimed at someone
	 * powerless to act breeds notice-blindness, which would blunt the
	 * revocation warning that IS urgent.
	 *
	 * States the observable age and never a cause: the plugin cannot tell Cloud
	 * being down from this host blocking outbound.
	 */
	public static function render_stale_notice(): void {
		$notice = self::stale_notice();
		if ( null === $notice ) {
			return;
		}

		// Both actions come from the data: the Cloud link (get) and the dismiss
		// form (post). The form is printed with wp_nonce_field() so the
		// handler's wp_get_referer() has its _wp_http_referer.
		$cloud   = $notice['actions'][0];
		$dismiss = $notice['actions'][1];

		echo '<div class="notice notice-warning"><p>' . esc_html( $notice['body'] ) .
			' <a href="' . esc_url( $cloud['url'] ) . '">' .
			esc_html( $cloud['label'] ) . '</a></p>';
		echo '<form method="post" action="' . esc_url( $dismiss['url'] ) . '" style="margin:0 0 8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $dismiss['fields']['action'] ) . '" />';
		wp_nonce_field( 'consentinel_bridge_dismiss_stale' );
		echo '<button type="submit" class="button-link">' . esc_html( $dismiss['label'] ) . '</button>';
		echo '</form></div>';
	}

	/**
	 * The stale notice as plain-text data, or null exactly when
	 * render_stale_notice() prints nothing (no capability, not stale, or
	 * dismissed). Its dismiss action is a POST form, not a link.
	 *
	 * @return array{id:string,tone:string,title:string,body:string,actions:array}|null
	 */
	public static function stale_notice(): ?array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$stale = Bridge::staleness_state();
		if ( 'stale' !== $stale['state'] ) {
			return null;
		}
		$until = get_option( Bridge::OPT_STALE_DISMISSED_UNTIL, 0 );
		if ( is_numeric( $until ) && (int) $until > time() ) {
			return null;
		}

		$synced_at = get_option( Bridge::OPT_CONFIG_SYNCED_AT, 0 );
		// Built RAW, escaped exactly once in render_stale_notice() — see the comment
		// above render_severance_notice()'s $msg for why double-escaping is the
		// wrong direction to fix here.
		$msg = sprintf(
			/* translators: %s: human-readable time diff since the last successful Cloud sync, e.g. "3 days" or "45 mins" */
			__( 'This site\'s consent settings haven\'t been updated from Consentinel Cloud in %s. The banner and tracker blocking are still working, using the settings from that last update — but any changes made in the dashboard since then haven\'t reached this site. If that\'s unexpected, ask your administrator to check it in Consentinel Cloud.', 'consentinel-cookie-consent' ),
			human_time_diff( (int) $synced_at )
		);

		return [
			'id'      => 'bridge_stale',
			'tone'    => 'warning',
			'title'   => '',
			'body'    => $msg,
			'actions' => [
				self::cloud_view_action(),
				[
					'label'  => __( 'Dismiss for 30 days', 'consentinel-cookie-consent' ),
					'url'    => admin_url( 'admin-post.php' ),
					'method' => 'post',
					'fields' => [
						'action'   => 'consentinel_bridge_dismiss_stale',
						'_wpnonce' => wp_create_nonce( 'consentinel_bridge_dismiss_stale' ),
					],
				],
			],
		];
	}
}
