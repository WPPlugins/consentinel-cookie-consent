<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cloud-connect admin surface. Deliberately its own file, not grown into the
 * 1,255-line class-admin.php (bridge spec §6). Renders the Connect button and
 * handles the OAuth-style return leg.
 */
class Bridge_Admin {

	public static function hooks(): void {
		add_action( 'admin_init', [ __CLASS__, 'maybe_handle_callback' ] );
		add_action( 'admin_post_consentinel_connect', [ __CLASS__, 'start_connect' ] );
		add_action( 'admin_post_consentinel_bridge_refresh', [ __CLASS__, 'handle_refresh' ] );
		add_action( 'admin_post_consentinel_bridge_sync_now', [ __CLASS__, 'handle_sync_now' ] );
		add_action( 'admin_post_consentinel_bridge_disconnect', [ __CLASS__, 'handle_disconnect' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_notices' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_sync_notice' ] );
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
			wp_safe_redirect( admin_url( 'admin.php?page=consentinel&tab=cloud&consentinel_bridge=' . $blocker ) );
			exit;
		}
		// Allow-listed for this redirect only — see allow_cloud_redirect().
		// Without it wp_safe_redirect() silently falls back to wp-admin/ and
		// the Connect button appears to work while never leaving this site.
		self::allow_cloud_redirect();
		wp_safe_redirect( Bridge::build_connect_url() );
		exit;
	}

	/** Nonce-checked "check again": drop the cached status and reload the tab. */
	public static function handle_refresh(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'consentinel-cookie-consent' ) );
		}
		check_admin_referer( 'consentinel_bridge_refresh' );
		Bridge::clear_status_cache();
		wp_safe_redirect( admin_url( 'admin.php?page=consentinel&tab=cloud' ) );
		exit;
	}

	/** Nonce-checked "Sync now": pull the bridged config and reload the tab. */
	public static function handle_sync_now(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'consentinel-cookie-consent' ) );
		}
		check_admin_referer( 'consentinel_bridge_sync_now' );
		$pulled = Bridge::pull_config();
		Bridge::pull_scan_summary();
		// The button ran correctly and changed nothing whenever Cloud has no
		// published config — and said nothing, so a correct no-op was
		// indistinguishable from a broken button. Report the outcome.
		$result = ! $pulled ? 'failed' : ( Bridge::awaiting_publish() ? 'unpublished' : 'ok' );
		wp_safe_redirect(
			admin_url( 'admin.php?page=consentinel&tab=cloud&consentinel_sync=' . $result )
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
		wp_safe_redirect( admin_url( 'admin.php?page=consentinel&tab=cloud&consentinel_bridge=disconnected' ) );
		exit;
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
		update_option( Bridge::OPT_STALE_DISMISSED_UNTIL, time() + 30 * DAY_IN_SECONDS, false );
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

		$dest = admin_url( 'admin.php?page=consentinel&tab=cloud&consentinel_bridge=' . ( $ok ? 'connected' : 'failed' ) );
		wp_safe_redirect( $dest );
		exit;
	}

	/** Renders the "Sync config now" outcome. Separate flag from the connect
	 *  notices so the two can never mask each other. */
	public static function render_sync_notice(): void {
		if ( empty( $_GET['consentinel_sync'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag; presence only, no state change.
			return;
		}
		$state = sanitize_key( wp_unslash( $_GET['consentinel_sync'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag, sanitized to a key and only used to pick a message.
		if ( 'ok' === $state ) {
			self::render_toast( __( 'Synced with Consentinel Cloud.', 'consentinel-cookie-consent' ) );
		} elseif ( 'unpublished' === $state ) {
			self::render_toast(
				__( 'Synced — but nothing is published in Cloud yet, so there was nothing to apply. Publish your banner in Cloud to hand this site over.', 'consentinel-cookie-consent' )
			);
		} elseif ( 'failed' === $state ) {
			self::render_toast(
				__( 'Could not reach Consentinel Cloud. This site kept its last known settings — nothing changed.', 'consentinel-cookie-consent' )
			);
		}
	}

	/** Renders the connect/disconnect result after the callback redirect. */
	public static function render_notices(): void {
		if ( empty( $_GET['consentinel_bridge'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag; presence only, no state change.
			return;
		}
		$state = sanitize_key( wp_unslash( $_GET['consentinel_bridge'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- post-redirect notice flag, sanitized to a key and only used to pick a message.
		if ( 'connected' === $state ) {
			// The old copy said "Cloud is now the system of record" unconditionally,
			// which is FALSE until something is published — the plugin is still
			// serving its own banner at that point.
			if ( Bridge::awaiting_publish() ) {
				self::render_toast(
					__( 'Connected to Consentinel Cloud. Nothing is published there yet, so this site is still using its own Consentinel banner and blocking — publish in Cloud to hand it over.', 'consentinel-cookie-consent' )
				);
			} else {
				self::render_toast( __( 'Connected to Consentinel Cloud. Cloud is now the system of record for this site.', 'consentinel-cookie-consent' ) );
			}
		} elseif ( 'disconnected' === $state ) {
			self::render_toast( __( 'Disconnected from Consentinel Cloud. This site is now using its own Consentinel settings for the banner and blocking.', 'consentinel-cookie-consent' ) );
		} elseif ( 'failed' === $state ) {
			self::render_toast( __( 'Could not connect to Consentinel Cloud. Please try again.', 'consentinel-cookie-consent' ), 'error' );
		} elseif ( 'host_mismatch' === $state ) {
			self::render_toast( __( 'Consentinel Cloud couldn\'t start the connection: this site\'s Site Address and WordPress Address are on different domains, and Cloud verifies a single domain per site. Both need to be on the same domain for this site to connect.', 'consentinel-cookie-consent' ), 'error' );
		} elseif ( 'subpath' === $state ) {
			self::render_toast( __( 'Consentinel Cloud couldn\'t start the connection: this site is served from a subfolder path, and Cloud verifies one dedicated domain per site. Connect a site that has its own domain or subdomain — for example, by mapping a dedicated domain onto this subsite.', 'consentinel-cookie-consent' ), 'error' );
		}
	}

	/**
	 * Compact, dismissible feedback for a completed bridge action. Persistent
	 * bridge safety conditions still use their dedicated notices below.
	 *
	 * @param string $message Display message.
	 * @param string $tone    Visual tone.
	 * @return void
	 */
	private static function render_toast( string $message, string $tone = 'success' ): void {
		echo '<div class="cg-toast cg-toast--' . esc_attr( $tone ) . '" role="status" aria-live="polite"><p>' . esc_html( $message ) . '</p><button type="button" class="cg-toast__close" aria-label="' . esc_attr__( 'Dismiss notice', 'consentinel-cookie-consent' ) . '"><span aria-hidden="true">&times;</span></button></div>';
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
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$state = Bridge::severance_state()['state'];
		if ( 'none' === $state ) {
			return;
		}

		// $msg is built RAW here — plain translated text, no esc_html() at this
		// stage — and escaped exactly once, at the printf() below. Escaping it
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

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( $msg ),
			esc_url( admin_url( 'admin.php?page=consentinel&tab=cloud' ) ),
			esc_html__( 'Open the Cloud tab', 'consentinel-cookie-consent' )
		);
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
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$stale = Bridge::staleness_state();
		if ( 'stale' !== $stale['state'] ) {
			return;
		}
		$until = get_option( Bridge::OPT_STALE_DISMISSED_UNTIL, 0 );
		if ( is_numeric( $until ) && (int) $until > time() ) {
			return;
		}

		$synced_at = get_option( Bridge::OPT_CONFIG_SYNCED_AT, 0 );
		// Built RAW, escaped exactly once at the echo below — see the comment
		// above render_severance_notice()'s $msg for why double-escaping is the
		// wrong direction to fix here.
		$msg = sprintf(
			/* translators: %s: human-readable time diff since the last successful Cloud sync, e.g. "3 days" or "45 mins" */
			__( 'This site\'s consent settings haven\'t been updated from Consentinel Cloud in %s. The banner and tracker blocking are still working, using the settings from that last update — but any changes made in the dashboard since then haven\'t reached this site. If that\'s unexpected, ask your administrator to check it in Consentinel Cloud.', 'consentinel-cookie-consent' ),
			human_time_diff( (int) $synced_at )
		);

		echo '<div class="notice notice-warning"><p>' . esc_html( $msg ) .
			' <a href="' . esc_url( admin_url( 'admin.php?page=consentinel&tab=cloud' ) ) . '">' .
			esc_html__( 'Open the Cloud tab', 'consentinel-cookie-consent' ) . '</a></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px">';
		echo '<input type="hidden" name="action" value="consentinel_bridge_dismiss_stale" />';
		wp_nonce_field( 'consentinel_bridge_dismiss_stale' );
		echo '<button type="submit" class="button-link">' . esc_html__( 'Dismiss for 30 days', 'consentinel-cookie-consent' ) . '</button>';
		echo '</form></div>';
	}

	/** Renders the `action=consentinel_connect` form. $label is already translated. */
	private static function render_connect_form( string $label, string $css_class = 'button-primary' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="consentinel_connect" />';
		wp_nonce_field( 'consentinel_connect' );
		echo '<button type="submit" class="button ' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * The Disconnect form. Destructive, so it is confirm()-gated and styled
	 * with core's destructive link class unless it is being promoted alongside
	 * Reconnect on a severed bridge.
	 */
	private static function render_disconnect_form( bool $promote ): void {
		$confirm = __( 'Disconnect this site from Consentinel Cloud? This site will go back to using its own Consentinel banner and blocking settings. You can reconnect at any time.', 'consentinel-cookie-consent' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block" onsubmit="return confirm(\'' . esc_js( $confirm ) . '\');">';
		echo '<input type="hidden" name="action" value="consentinel_bridge_disconnect" />';
		wp_nonce_field( 'consentinel_bridge_disconnect' );
		echo '<button type="submit" class="button ' . ( $promote ? 'button-secondary' : 'button-link-delete' ) . '">' .
			esc_html__( 'Disconnect', 'consentinel-cookie-consent' ) . '</button>';
		echo '</form>';
	}

	/** The tab body — call from class-admin's tab router for tab=cloud. */
	public static function render_tab(): void {
		echo '<div class="consentinel-cloud-tab">';
		if ( Bridge::is_bridged() ) {
			$status  = Bridge::cached_status();
			$display = Bridge::status_display( $status );

			// Checked FIRST, and it outranks 'verified': a site can be connected
			// and fully verified while Cloud has published nothing, in which case
			// "Cloud is the system of record" is simply untrue — the plugin is
			// still serving its own banner and blocking. That combination is what
			// the onboarding walkthrough kept landing in, and the old copy
			// asserted the opposite of what was happening.
			if ( Bridge::awaiting_publish() ) {
				$cloud = Bridge::cloud_site_url( '/customize' );
				echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p>' .
					esc_html__( 'Connected, but nothing has been published in Consentinel Cloud yet — so this site is still using its own Consentinel banner and blocking. That is deliberate: Cloud only takes over once it has a banner to serve, so a connected-but-empty account can never leave this site unprotected.', 'consentinel-cookie-consent' );
				if ( '' !== $cloud ) {
					echo ' <a href="' . esc_url( $cloud ) . '" target="_blank" rel="noopener noreferrer"><strong>' .
						esc_html__( 'Publish your banner in Cloud', 'consentinel-cookie-consent' ) .
						'</strong></a> ' . esc_html__( 'to hand this site over.', 'consentinel-cookie-consent' );
				}
				echo '</p></div>';
			} elseif ( 'verified' === $display['state'] ) {
				echo '<div class="notice notice-success inline" style="margin:0 0 12px"><p>' .
					esc_html__( 'Connected and verified. Consentinel Cloud is the system of record for this site.', 'consentinel-cookie-consent' ) .
					'</p></div>';
			} elseif ( 'unverified' === $display['state'] ) {
				echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p>' .
					esc_html__( 'Connected, but this site\'s domain isn\'t verified yet. Cloud verifies by fetching a one-time challenge from your domain; if that can\'t be reached it falls back to DNS verification.', 'consentinel-cookie-consent' ) .
					'</p></div>';
			} elseif ( 'revoked' === $display['state'] ) {
				echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p>' .
					esc_html__( 'Connected, but Consentinel Cloud is rejecting this site\'s connection. The site may have been removed from Cloud, or this connection may have been replaced. Reconnect if the site still exists in Cloud, or disconnect to go back to this site\'s own Consentinel settings.', 'consentinel-cookie-consent' ) .
					'</p></div>';
			} else { // 'unreachable'
				$stale = Bridge::staleness_state();
				echo '<div class="notice notice-warning inline" style="margin:0 0 12px"><p>' .
					( 'stale' === $stale['state']
						? sprintf(
							/* translators: %s: human-readable time diff since the last successful Cloud sync, e.g. "3 days" or "45 mins" */
							esc_html__( 'Connected, but Consentinel Cloud can\'t be reached, and this site\'s settings are now %s old. The site keeps using that last configuration, so anything changed in the dashboard since then hasn\'t reached it.', 'consentinel-cookie-consent' ),
							esc_html( human_time_diff( (int) get_option( Bridge::OPT_CONFIG_SYNCED_AT, 0 ) ) )
						)
						: esc_html__( 'Connected, but Consentinel Cloud can\'t be reached right now. This is usually temporary — the site keeps using the last configuration Cloud published.', 'consentinel-cookie-consent' ) ) .
					'</p></div>';
			}

			if ( isset( $status['checked_at'] ) ) {
				echo '<p class="description">' . sprintf(
					/* translators: %s: human-readable time diff, e.g. "2 minutes" */
					esc_html__( 'Last checked: %s ago.', 'consentinel-cookie-consent' ),
					esc_html( human_time_diff( (int) $status['checked_at'] ) )
				) . '</p>';
			}

			$cdisp = Bridge::config_display(
				Bridge::config(),
				get_option( Bridge::OPT_CONFIG_SYNCED_AT, 0 )
			);
			if ( 'synced' === $cdisp['state'] ) {
				echo '<p class="description">' . sprintf(
					/* translators: 1: config version number, 2: human-readable time diff, e.g. "2 minutes" */
					esc_html__( 'Cloud config v%1$d — last synced %2$s ago.', 'consentinel-cookie-consent' ),
					(int) $cdisp['version'],
					$cdisp['synced_at']
						? esc_html( human_time_diff( $cdisp['synced_at'] ) )
						: esc_html__( 'unknown', 'consentinel-cookie-consent' )
				) . '</p>';
			} elseif ( 'reverted' === Bridge::severance_state()['state'] ) {
				echo '<p class="description">' .
					esc_html__( 'Bridged delivery is off: Consentinel Cloud rejected this site\'s connection, so this site went back to its own Consentinel settings. Reconnect to resume Cloud management, or disconnect to clear the connection.', 'consentinel-cookie-consent' ) .
					'</p>';
			} else {
				echo '<p class="description">' .
					esc_html__( 'No published Cloud config yet — publish this site in the Cloud dashboard to activate bridged delivery.', 'consentinel-cookie-consent' ) .
					'</p>';
			}

			echo '<div>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			echo '<input type="hidden" name="action" value="consentinel_bridge_refresh" />';
			wp_nonce_field( 'consentinel_bridge_refresh' );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Check again', 'consentinel-cookie-consent' ) . '</button>';
			echo '</form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			echo '<input type="hidden" name="action" value="consentinel_bridge_sync_now" />';
			wp_nonce_field( 'consentinel_bridge_sync_now' );
			echo '<button type="submit" class="button-link">' . esc_html__( 'Sync config now', 'consentinel-cookie-consent' ) . '</button>';
			echo '</form>';
			if ( ! empty( $display['reconnect'] ) ) {
				echo '<span style="display:inline-block;margin-right:8px">';
				self::render_connect_form( __( 'Reconnect', 'consentinel-cookie-consent' ), 'button-secondary' );
				echo '</span>';
			}
			// Always available while bridged, and given equal weight to
			// Reconnect whenever Cloud is rejecting or unreachable — Reconnect
			// cannot succeed against a site that no longer exists in Cloud, and
			// offering it alone steers the operator toward the one action that
			// is guaranteed to fail.
			$severed = in_array( $display['state'], [ 'revoked', 'unreachable' ], true );
			self::render_disconnect_form( $severed );
			echo '</div>';
		} else {
			echo '<p>' . esc_html__( 'Connect this site to Consentinel Cloud to manage consent from the cloud dashboard.', 'consentinel-cookie-consent' ) . '</p>';
			self::render_connect_form( __( 'Connect to Consentinel Cloud', 'consentinel-cookie-consent' ) );
		}
		echo '<p class="description">' . esc_html__( 'Compliance tooling, not legal advice.', 'consentinel-cookie-consent' ) . '</p>';
		echo '</div>';
	}
}
