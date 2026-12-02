<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cloud bridge — pairing state and the client half of the handshake. Every
 * cloud-facing concern lives here so no existing class changes behaviour when
 * unbridged (bridge spec §1: strict branch). Steady-state operations are all
 * WP→Cloud; the one Cloud→WP call is domain-challenge verification.
 */
class Bridge {

	/**
	 * AUTOLOAD IS DECIDED PER OPTION AND STATED AT EVERY WRITE.
	 *
	 * Every update_option() call in this class used to omit the third argument.
	 * That is not "the default"; it means WordPress decides, and for a NEW
	 * option it decides to AUTOLOAD — so all of this was being read into
	 * `alloptions` on every request, including every front-end page view, and
	 * including OPT_TOKEN, which is a live site-scoped bearer credential.
	 *
	 * The split is by READ PATH, not by taste:
	 *   · OPT_CONFIG and OPT_SITE_ID are read by Bridge::config(), which runs
	 *     from Frontend::hooks() on EVERY front-end request. They are autoloaded
	 *     `true` deliberately — writing the flag out makes that a decision
	 *     rather than something inherited.
	 *   · Everything else is admin- or cron-only. `false` costs one query on
	 *     the rare paths that read them and keeps them out of every page load.
	 *
	 * WHAT THIS DOES AND DOES NOT DO ON AN EXISTING SITE: since WordPress 6.4
	 * update_option() can change an option's autoload value, and the plugin's
	 * floor is 6.8 — so a paired site moves its rows on the next write of each
	 * one. Rows nothing writes again keep whatever they have. This is a
	 * performance and exposure improvement, not a migration.
	 *
	 * dev/tests/test-branding-optin.php asserts every write here carries an
	 * explicit flag, so a new option cannot quietly rejoin `alloptions`.
	 */
	const OPT_TOKEN            = 'consentinel_bridge_token';      // raw site-scoped token
	const OPT_CHALLENGE        = 'consentinel_bridge_challenge';  // nonce we serve back
	const OPT_SITE_ID          = 'consentinel_bridge_site_id';
	const OPT_CONFIG           = 'consentinel_bridge_config';     // opaque blob (§7.2)
	const OPT_VERIFIER         = 'consentinel_bridge_verifier';   // transient
	const OPT_STATE            = 'consentinel_bridge_state';      // transient
	const OPT_STATUS_CACHE     = 'consentinel_bridge_status_cache'; // transient
	const OPT_CONFIG_SYNCED_AT = 'consentinel_bridge_config_synced'; // unix time of last valid pull
	const OPT_POKE_LOCK        = 'consentinel_bridge_poke_lock';  // transient: poke debounce

	// Severance tracking (spec 2026-07-27-bridge-severance-recovery-design.md §2.1).
	const OPT_LAST_PULL     = 'consentinel_bridge_last_pull';     // 'ok'|'revoked'|'transient'
	const OPT_REVOKED_SINCE = 'consentinel_bridge_revoked_since'; // unix ts of the first UNINTERRUPTED 401
	const OPT_REVERTED_AT   = 'consentinel_bridge_reverted_at';   // unix ts of the auto-revert

	// Stale-config honesty (spec 2026-07-27-bridge-stale-config-honesty-design.md §2.1).
	const OPT_STALE_DISMISSED_UNTIL = 'consentinel_bridge_stale_dismissed_until'; // unix ts the dismissal expires

	// Bridged scan summary — DISPLAY DATA (spec 2026-07-29). Deliberately NOT
	// part of the config blob: a display failure must never be able to
	// invalidate enforcement config that is protecting a live site.
	const OPT_SCAN_SUMMARY = 'consentinel_bridge_scan_summary';

	public static function is_bridged(): bool {
		$t = get_option( self::OPT_TOKEN, '' );
		return is_string( $t ) && $t !== '';
	}

	public static function cloud_base_url(): string {
		return apply_filters( 'consentinel_cloud_base_url', 'https://app.consentinel.co' );
	}

	/**
	 * Headers for an authenticated Cloud request.
	 *
	 * Exists so a future route cannot forget the version header: every
	 * token-authenticated call goes through here.
	 *
	 * The version is TELEMETRY, and it is the only signal Cloud has for "which
	 * build is this site running?" — the first question support asks. It was
	 * previously recorded once, at pairing, and never again, so it went stale
	 * the moment a site updated: as of 2026-08-11 three live bridged sites all
	 * reported the version they paired on, not the one they were running.
	 *
	 * It cannot affect enforcement or severance in either direction. Cloud
	 * ignores an absent or malformed value and leaves the stored version
	 * untouched, which is what makes this safe to roll out unilaterally — an
	 * older plugin that never sends it keeps working exactly as before, and a
	 * Cloud that does not yet read it simply discards an extra header.
	 *
	 * @param string $token Raw bridge token from wp_options.
	 * @return array Request headers for wp_remote_get/post.
	 */
	private static function auth_headers( string $token ): array {
		// CONSENTINEL_VERSION is NOT guaranteed to be defined here. This class is
		// deliberately loadable on its own — consentinel_uninstall_load_bridge()
		// requires it directly during uninstall, where WordPress runs its minimal
		// bootstrap and the plugin's main consentinel.php (which defines the
		// constant) is never loaded. On PHP 8 an undefined constant is a fatal
		// Error, so reading it bare made `uninstall.php` FATAL on any bridged
		// site: the legal-hold check calls site_status(), which lands here.
		// The hold check fails safe on data (it aborts before the DROP TABLE, so
		// the consent log survives), but the uninstall itself dies with a PHP
		// error and leaves options behind.
		// Telemetry must never be able to break the call it rides on.
		$version = defined( 'CONSENTINEL_VERSION' ) ? CONSENTINEL_VERSION : 'unknown';
		return [
			'authorization'                => 'Bearer ' . $token,
			'x-consentinel-plugin-version' => $version,
		];
	}

	/**
	 * Is this site paired but with nothing published in Cloud?
	 *
	 * The state the onboarding walkthrough kept landing in. `config()` returns
	 * `[]` for an unpublished blob, which routes the frontend down the LOCAL
	 * path — correct, and deliberately so: taking over on *paired* rather than
	 * *published* would leave a site with no banner and no blocking at all,
	 * which is the stranding failure severance exists to prevent. But nothing
	 * told the operator they were one publish away from done, so a correct
	 * state looked like a broken one.
	 */
	public static function awaiting_publish(): bool {
		return self::is_bridged() && [] === self::config();
	}

	/**
	 * Deep link into this site's Cloud dashboard, or '' if we have no site id.
	 * Built only from cloud_base_url() and the stored id — never user input.
	 *
	 * @param string $path Optional sub-path appended after the site id, e.g. '/customize'.
	 * @return string Absolute Cloud URL, or '' when no site id is stored.
	 */
	public static function cloud_site_url( string $path = '' ): string {
		$id = get_option( self::OPT_SITE_ID, '' );
		if ( ! is_string( $id ) || '' === $id ) {
			return '';
		}
		return self::cloud_base_url() . '/sites/' . rawurlencode( $id ) . $path;
	}

	/** base64url( sha256( verifier ) ), unpadded — PKCE S256. Pure. */
	public static function pkce_challenge( string $verifier ): string {
		$hash = hash( 'sha256', $verifier, true );
		return rtrim( strtr( base64_encode( $hash ), '+/', '-_' ), '=' );
	}

	/**
	 * Reason the connect flow cannot proceed against this install, or '' if it can.
	 *
	 * Cloud registers one HOST per site, fetches the domain-proof challenge at
	 * https://<host>/wp-json/consentinel/v1/challenge, and its same-origin check
	 * requires the connect redirect_uri's host to equal that registered host. Two
	 * site shapes break that model:
	 *   'host_mismatch' — Site Address host (home_url) differs from WordPress Address
	 *      host (admin_url / site_url): Cloud's same-origin check rejects redirect_uri.
	 *   'subpath' — the site is served from a URL PATH (a subfolder multisite subsite,
	 *      or a subfolder-served single site): the host-only `domain` drops the path,
	 *      so Cloud would fetch the challenge from the host root — the wrong site.
	 * A subsite with its own domain/subdomain (home_url at a bare host, no path) is
	 * fine, which is why mapping a dedicated domain onto a subfolder subsite resolves
	 * this. The common "WordPress in its own directory, site at root" layout (home_url
	 * at the root, only siteurl carrying a /path) is also fine — only home_url's path
	 * matters here.
	 */
	public static function connect_blocker(): string {
		$home       = wp_parse_url( home_url() );
		$admin      = wp_parse_url( admin_url() );
		$home_host  = isset( $home['host'] ) ? $home['host'] : '';
		$admin_host = isset( $admin['host'] ) ? $admin['host'] : '';
		if ( $home_host !== $admin_host ) {
			return 'host_mismatch';
		}
		$home_path = isset( $home['path'] ) ? trim( $home['path'], '/' ) : '';
		if ( '' !== $home_path ) {
			return 'subpath';
		}
		return '';
	}

	/** Assemble the /connect URL. Stores verifier + state as transients (15 min). */
	public static function build_connect_url(): string {
		$verifier = bin2hex( random_bytes( 32 ) );      // 64 chars, PKCE-valid
		$state    = bin2hex( random_bytes( 16 ) );
		set_transient( self::OPT_VERIFIER, $verifier, 15 * MINUTE_IN_SECONDS );
		set_transient( self::OPT_STATE, $state, 15 * MINUTE_IN_SECONDS );

		$home         = wp_parse_url( home_url() );
		$domain       = isset( $home['host'] ) ? $home['host'] : '';
		$redirect_uri = admin_url( 'admin.php?page=consentinel&tab=cloud&consentinel_bridge_cb=1' );

		return add_query_arg(
			[
				'domain'         => $domain,
				'code_challenge' => self::pkce_challenge( $verifier ),
				'state'          => $state,
				// add_query_arg() does NOT url-encode its values (build_query()
				// passes urlencode=false), so a value that itself contains a
				// query string must be pre-encoded — otherwise its inner
				// "&tab=cloud&consentinel_bridge_cb=1" leak out as separate
				// top-level params of the /connect URL and vanish from
				// redirect_uri. Cloud would then send the browser back to a
				// callback URL missing consentinel_bridge_cb=1, so
				// maybe_handle_callback() returns early and the exchange never
				// fires. rawurlencode keeps the whole callback URL intact.
				'redirect_uri'   => rawurlencode( $redirect_uri ),
			],
			self::cloud_base_url() . '/connect'
		);
	}

	/** Verify state, exchange code+verifier, store the results, trigger verify. */
	public static function handle_callback( string $code, string $state ): bool {
		$expected_state = get_transient( self::OPT_STATE );
		$verifier       = get_transient( self::OPT_VERIFIER );
		if ( ! $expected_state || ! hash_equals( (string) $expected_state, $state ) || ! $verifier ) {
			return false;
		}
		delete_transient( self::OPT_STATE );
		delete_transient( self::OPT_VERIFIER );

		$res = wp_remote_post(
			self::cloud_base_url() . '/api/bridge/exchange',
			[
				'timeout' => 15,
				'headers' => [ 'content-type' => 'application/json' ],
				'body'    => wp_json_encode(
					[
						'code'           => $code,
						'code_verifier'  => $verifier,
						'plugin_version' => CONSENTINEL_VERSION,
					]
				),
			]
		);
		if ( is_wp_error( $res ) || (int) wp_remote_retrieve_response_code( $res ) !== 200 ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) || empty( $body['bridge_token'] ) || empty( $body['site_id'] ) || empty( $body['challenge_token'] ) ) {
			return false;
		}

		update_option( self::OPT_TOKEN, sanitize_text_field( (string) $body['bridge_token'] ), false );
		update_option( self::OPT_CHALLENGE, sanitize_text_field( (string) $body['challenge_token'] ), false );
		update_option( self::OPT_SITE_ID, sanitize_text_field( (string) $body['site_id'] ), true );
		update_option( self::OPT_CONFIG, wp_json_encode( isset( $body['config'] ) ? $body['config'] : [] ), true );
		update_option( self::OPT_CONFIG_SYNCED_AT, time(), false );
		// A fresh pairing has no revocation history by definition: clear it here,
		// not just in unbridge(). Without this, a stale 'revoked' + a clock
		// already past the grace window SURVIVES a successful reconnect, so the
		// very next transient 401 (which per record_pull_outcome() correctly does
		// NOT restart an existing clock) trips maybe_auto_revert() immediately —
		// zero grace, on one ambiguous 401, in exactly the recovery flow this
		// feature exists to support.
		delete_option( self::OPT_LAST_PULL );
		delete_option( self::OPT_REVOKED_SINCE );
		delete_option( self::OPT_REVERTED_AT );
		delete_option( self::OPT_STALE_DISMISSED_UNTIL );
		if ( ! wp_next_scheduled( 'consentinel_bridge_sync' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'consentinel_bridge_sync' );
		}

		self::request_verification();
		// Pull the Cloud crawl summary NOW rather than waiting for the daily
		// cron. The exchange response carries the config but not the summary,
		// so before this a freshly-connected site showed "No crawl results have
		// reached this site yet" for up to 24h even when Cloud already held a
		// finished crawl — observed on swedroe.com 2026-07-30, which connected
		// with a 98-page crawl sitting in Cloud. Connecting is the one moment
		// the operator is guaranteed to be looking, so an empty panel there
		// reads as "Cloud found nothing" rather than "not fetched yet".
		//
		// Safe to call here, on both counts that matter: the summary is
		// DISPLAY-ONLY and can never affect enforcement (spec 2026-07-29 —
		// deliberately not part of the config blob), and its result is
		// discarded, so a non-200 cannot reach record_pull_outcome() and can
		// never feed the severance decision. An older Cloud deployment without
		// the route simply 404s and leaves the empty state exactly as it was.
		self::pull_scan_summary();
		self::clear_status_cache();
		return true;
	}

	public static function request_verification(): bool {
		$token = get_option( self::OPT_TOKEN, '' );
		if ( ! $token ) {
			return false;
		}
		$res = wp_remote_post(
			self::cloud_base_url() . '/api/bridge/verify',
			[
				'timeout' => 15,
				'headers' => [ 'content-type' => 'application/json' ],
				'body'    => wp_json_encode( [ 'bridge_token' => $token ] ),
			]
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $body ) && ! empty( $body['verified'] );
	}

	public static function challenge_token(): string {
		$c = get_option( self::OPT_CHALLENGE, '' );
		return is_string( $c ) ? $c : '';
	}

	/**
	 * Hosts a published bundle may legitimately be served from.
	 *
	 * The exact Cloud host, plus its registrable parent so sibling hosts are
	 * covered — which is not a convenience but the actual deployment: the Cloud
	 * app lives on `app.consentinel.co` while bundles are served from
	 * `api.consentinel.co`. A same-host check would reject every bundle in the
	 * field. Measured before it was written: all seven published site configs in
	 * production carry `api.consentinel.co`.
	 *
	 * DERIVED FROM cloud_base_url(), never hardcoded, so a filtered or
	 * self-hosted Cloud is allow-listed automatically and this cannot become a
	 * second wire contract that breaks the paired fleet when a host moves. The
	 * `consentinel_bundle_url_hosts` filter is the escape hatch for a deployment
	 * that serves bundles from an unrelated domain.
	 *
	 * HONEST LIMIT, because there is no public-suffix list here: the parent is
	 * "the base host minus its first label", taken only when the base has three
	 * or more labels. For `app.consentinel.co` that is `consentinel.co`, which is
	 * right. For a self-hosted base filtered to a three-label host on a
	 * multi-part TLD — `example.co.uk` — it would yield `co.uk` and admit any
	 * host under it. That needs a deliberately filtered base to reach, the blast
	 * radius is that operator's own deployment, and the filter above is the fix.
	 * The shipped default is unaffected.
	 *
	 * @return array<int,string> Lowercased hosts.
	 */
	protected static function bundle_url_hosts(): array {
		$hosts = [];
		$base  = wp_parse_url( self::cloud_base_url(), PHP_URL_HOST );

		if ( is_string( $base ) && '' !== $base ) {
			$base    = strtolower( $base );
			$hosts[] = $base;

			$labels = explode( '.', $base );
			if ( count( $labels ) >= 3 ) {
				array_shift( $labels );
				$hosts[] = implode( '.', $labels );
			}
		}

		/**
		 * Filters the hosts a Cloud bundle may be served from.
		 *
		 * @param array<int,string> $hosts Derived hosts.
		 */
		$hosts = (array) apply_filters( 'consentinel_bundle_url_hosts', $hosts );

		return array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'strval', $hosts ) ) ) ) );
	}

	/**
	 * May this URL be used as the site's consent bundle?
	 *
	 * WHY THIS EXISTS. `bundleUrl` arrives from Cloud and becomes the src of the
	 * FIRST SYNCHRONOUS SCRIPT on every page of the site — and pin_bundle_src()
	 * re-asserts it at PHP_INT_MAX, so no other plugin can override it either.
	 * It was previously validated as "a non-empty string" and nothing more.
	 * `esc_url()` in core stops `javascript:`, but a protocol-relative
	 * `//evil.example/x.js` passes it cleanly, so a compromised or impersonated
	 * Cloud response could point every bridged site's first script anywhere.
	 *
	 * It also made the readme's External Services disclosure — "the plugin loads
	 * it into your pages from https://api.consentinel.co" — a statement the code
	 * did not enforce. Now it does.
	 *
	 * FAILURE IS SAFE, and that is what makes this checkable rather than
	 * dangerous. valid_config_blob() is shared by pull_config() and config(), so
	 * a rejected URL both refuses to be STORED and, if one were already stored,
	 * makes config() return [] — which drops the site to its LOCAL banner and
	 * blocker, not to nothing. The visitor keeps a consent UI either way.
	 *
	 * @param mixed $url Candidate URL from the config blob.
	 * @return bool
	 */
	public static function bundle_url_allowed( $url ): bool {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		// https ONLY. A protocol-relative URL parses with no scheme at all and
		// is exactly the shape esc_url() lets through, so an absent scheme has
		// to be a rejection rather than something to default.
		if ( 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return false;
		}

		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host ) {
			return false;
		}

		foreach ( self::bundle_url_hosts() as $allowed ) {
			// LABEL BOUNDARY, never a bare suffix match. `str_ends_with` alone
			// would let the real domain `sentinel.co` satisfy `consentinel.co`
			// — the same trap the Cloud side documents for cookie-domain
			// matching, and the reason the dot is part of the comparison.
			if ( $host === $allowed || substr( $host, - ( strlen( $allowed ) + 1 ) ) === '.' . $allowed ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate a decoded blob v2 (config-delivery spec §1/§3.2). Pure.
	 * Rejects v !== 2 (never half-consume a future shape) and any blob for a
	 * DIFFERENT site (defends against token/site confusion mapping one site's
	 * rules onto another). Unknown extra fields are ignored — additive
	 * changes keep v:2. published:false requires only the three id fields.
	 */
	public static function valid_config_blob( $blob, string $site_id ): bool {
		if ( ! is_array( $blob ) ) {
			return false;
		}
		if ( ! isset( $blob['v'] ) || 2 !== $blob['v'] ) {
			return false;
		}
		if ( ! isset( $blob['siteId'], $blob['siteKey'] )
			|| ! is_string( $blob['siteId'] ) || ! is_string( $blob['siteKey'] ) ) {
			return false;
		}
		if ( $blob['siteId'] !== $site_id ) {
			return false;
		}
		if ( empty( $blob['published'] ) ) {
			return true; // published:false shape — ids only.
		}
		if ( empty( $blob['bundleUrl'] ) || ! is_string( $blob['bundleUrl'] ) ) {
			return false;
		}
		if ( ! self::bundle_url_allowed( $blob['bundleUrl'] ) ) {
			return false;
		}
		if ( ! isset( $blob['cookie'] ) || ! is_array( $blob['cookie'] )
			|| empty( $blob['cookie']['name'] ) || ! is_string( $blob['cookie']['name'] ) ) {
			return false;
		}
		if ( ! isset( $blob['blockRules'] ) || ! is_array( $blob['blockRules'] ) ) {
			return false;
		}
		if ( ! isset( $blob['purgeCookies'] ) || ! is_array( $blob['purgeCookies'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Last-known-good PUBLISHED config blob, or [] when absent, invalid, or
	 * published:false. THE read path for bridged behaviour (spec §3.5):
	 * an empty return means the frontend takes today's LOCAL path.
	 */
	public static function config(): array {
		$raw = get_option( self::OPT_CONFIG, '' );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return [];
		}
		$blob    = json_decode( $raw, true );
		$site_id = get_option( self::OPT_SITE_ID, '' );
		if ( ! self::valid_config_blob( $blob, is_string( $site_id ) ? $site_id : '' ) ) {
			return [];
		}
		if ( empty( $blob['published'] ) ) {
			return [];
		}
		return $blob;
	}

	/**
	 * Pure mapping from a config()/synced-at pair to a display state for the
	 * Cloud tab (mirrors status_display: stable keys, no WP calls, no
	 * translatable strings). Unit-tested in dev/tests/test-bridge.php.
	 */
	public static function config_display( array $config, $synced_at ): array {
		if ( empty( $config ) ) {
			return [ 'state' => 'none' ];
		}
		return [
			'state'     => 'synced',
			'version'   => isset( $config['configVersion'] ) ? (int) $config['configVersion'] : 0,
			'synced_at' => is_numeric( $synced_at ) ? (int) $synced_at : 0,
		];
	}

	/**
	 * Persist what the last config pull PROVED (spec §2.1). Called on every
	 * pull outcome before the blob is validated, because the two questions are
	 * different: "did Cloud accept our token?" (reachability) vs "was the body
	 * usable?" (validity). A 200 with an unusable body still proves the token
	 * resolves, so it clears the severance records.
	 */
	protected static function record_pull_outcome( string $outcome ): void {
		update_option( self::OPT_LAST_PULL, $outcome, false );
		if ( 'ok' === $outcome ) {
			delete_option( self::OPT_REVOKED_SINCE );
			delete_option( self::OPT_REVERTED_AT );
			return;
		}
		// Only a 401 starts the clock, and only the FIRST one: restarting it on
		// every 401 would make the grace window infinite and the auto-revert
		// unreachable. A transient failure touches neither record.
		if ( 'revoked' === $outcome && ! get_option( self::OPT_REVOKED_SINCE, 0 ) ) {
			update_option( self::OPT_REVOKED_SINCE, time(), false );
		}
	}

	/**
	 * Authenticated config pull (spec §3.2). LAST-KNOWN-GOOD on every failure:
	 * OPT_CONFIG is overwritten only by a response that validates — network
	 * errors, non-200s, malformed bodies and wrong-site blobs change nothing.
	 * A stale config still shows a banner and still blocks; an emptied one
	 * would not. 401 additionally clears the status cache so the Cloud tab
	 * surfaces reconnect — but never clears the config.
	 */
	public static function pull_config(): bool {
		$token = get_option( self::OPT_TOKEN, '' );
		if ( ! is_string( $token ) || '' === $token ) {
			return false;
		}
		$res = wp_remote_get(
			self::cloud_base_url() . '/api/bridge/config',
			[
				'timeout' => 15,
				'headers' => self::auth_headers( $token ),
			]
		);
		if ( is_wp_error( $res ) ) {
			self::record_pull_outcome( 'transient' );
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code ) {
			self::record_pull_outcome( 'revoked' );
			self::clear_status_cache();
			return false;
		}
		if ( 200 !== $code ) {
			self::record_pull_outcome( 'transient' );
			return false;
		}
		self::record_pull_outcome( 'ok' );
		$body_raw = wp_remote_retrieve_body( $res );
		$blob     = json_decode( $body_raw, true );
		$site_id  = get_option( self::OPT_SITE_ID, '' );
		if ( ! self::valid_config_blob( $blob, is_string( $site_id ) ? $site_id : '' ) ) {
			return false;
		}
		// Spec §3.2: store the raw JSON VERBATIM — no decode/re-encode round
		// trip, so unknown (future, additive) fields survive byte-for-byte.
		update_option( self::OPT_CONFIG, $body_raw, true );
		// The dismissal lasts until the config genuinely REFRESHES, or 30 days.
		// Cleared here rather than in record_pull_outcome('ok') because 'ok'
		// fires on any 200 — including one whose blob fails validation and
		// therefore does NOT refresh the config. Clearing there would drop the
		// dismissal for a still-stale site, so the notice would reappear the
		// instant it was dismissed.
		update_option( self::OPT_CONFIG_SYNCED_AT, time(), false );
		delete_option( self::OPT_STALE_DISMISSED_UNTIL );
		return true;
	}

	/**
	 * Pull Cloud's crawl summary. DISPLAY ONLY.
	 *
	 * Deliberately does NOT call record_pull_outcome(): a non-200 here must
	 * never move the severance clock in either direction. Every already-paired
	 * site 404s this route until Cloud redeploys, and a plugin build older
	 * than the route 404s it forever — feeding that into the revoke decision
	 * would auto-revert bridged sites 72h later over a cosmetic endpoint,
	 * silently at both ends. Only pull_config() may record pull outcomes.
	 *
	 * Any failure keeps the last stored blob. Never throws, never touches
	 * config(), never reaches the frontend.
	 */
	public static function pull_scan_summary(): bool {
		$token = get_option( self::OPT_TOKEN, '' );
		if ( ! is_string( $token ) || '' === $token ) {
			return false;
		}
		$res = wp_remote_get(
			self::cloud_base_url() . '/api/bridge/scan-summary',
			[
				'timeout' => 15,
				'headers' => self::auth_headers( $token ),
			]
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return false;
		}
		$blob = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $blob ) || ! isset( $blob['v'] ) || 1 !== (int) $blob['v'] ) {
			return false;
		}
		if ( ! array_key_exists( 'scan', $blob ) ) {
			return false;
		}
		update_option( self::OPT_SCAN_SUMMARY, [
				'blob'       => $blob,
				'fetched_at' => time(),
			], false );
		return true;
	}

	/** Stored summary, or [] when absent/malformed. Pure read. */
	public static function scan_summary(): array {
		$stored = get_option( self::OPT_SCAN_SUMMARY, [] );
		if ( ! is_array( $stored ) || ! isset( $stored['blob'] ) || ! is_array( $stored['blob'] ) ) {
			return [];
		}
		return $stored;
	}

	/**
	 * Cloud's EFFECTIVE per-tracker enforcement, keyed by tracker id:
	 * `[ id => [ 'category' => string, 'mode' => 'always'|'until' ] ]`.
	 *
	 * WHY THIS EXISTS. The Scan tab's "· managed by Cloud" pills used to render
	 * the LOCAL plugin's category/mode under a label asserting Cloud owned the
	 * value. Verified false on a live bridged site 2026-07-30: Cloud had
	 * `fonts => until` and `bunny-fonts => always` while the admin displayed
	 * both as "Never block", and `gmaps` was absent from Cloud's rules (so not
	 * enforced at all) while the admin displayed "Block until consent". The
	 * error ran in BOTH directions, so the pill could overstate or understate
	 * protection on a compliance surface.
	 *
	 * The blob needs no extension to answer this. A rule carries the effective
	 * `mode`, and a tracker whose mode is `never` is OMITTED from `blockRules`
	 * at publish — so **absence is the answer, not missing data**. A caller must
	 * therefore read a missing key as "Cloud enforces nothing here", never as
	 * "Cloud did not say".
	 *
	 * Deliberately mirrors `Frontend::block_rules()`'s bridged branch exactly:
	 * same required fields, same `always`-else-`until` normalization. If that
	 * validation ever changes, change it here too — a pill that disagrees with
	 * what the blocker actually loaded is the bug this method exists to kill.
	 *
	 * Returns [] when unbridged, unpublished, or the blob carries no rules; the
	 * caller falls back to local values and must not claim Cloud owns them.
	 *
	 * Pure read. Unit-tested in dev/tests/test-cloud-tracker-rules.php.
	 */
	public static function cloud_tracker_rules(): array {
		$config = self::config();
		if ( [] === $config ) {
			return [];
		}
		$out = [];
		foreach ( (array) ( $config['blockRules'] ?? [] ) as $r ) {
			if ( ! is_array( $r )
				|| empty( $r['id'] ) || ! is_string( $r['id'] )
				|| empty( $r['category'] ) || ! is_string( $r['category'] )
				|| empty( $r['domains'] ) || ! is_array( $r['domains'] ) ) {
				continue;
			}
			$out[ $r['id'] ] = [
				'category' => $r['category'],
				'mode'     => ( ( $r['mode'] ?? '' ) === 'always' ) ? 'always' : 'until',
			];
		}
		return $out;
	}

	/**
	 * Grace period a 401 must persist through before an auto-revert fires.
	 * 72h ≈ three daily confirmations. Filterable so the live demonstration can
	 * shorten it without waiting three days.
	 */
	public static function revoke_grace(): int {
		return (int) apply_filters( 'consentinel_bridge_revoke_grace', 3 * DAY_IN_SECONDS );
	}

	/**
	 * Should a bridged site revert to local? PURE — no WP calls, stable string
	 * keys, unit-tested in dev/tests/test-bridge.php.
	 *
	 * 'revert' requires positive evidence on BOTH axes: the CURRENT state is a
	 * rejection, AND a valid clock has run past the grace window. Every other
	 * input — a missing clock, a corrupt one, clock skew putting it in the
	 * future, an unrecognised outcome — resolves to 'hold'.
	 *
	 * Why persistence is required at all: Cloud's verifyBridgeToken() returns
	 * null both for a genuinely absent token AND for a transient DB read error,
	 * so a SINGLE 401 cannot distinguish "site deleted" from "Cloud had a bad
	 * second." Only an uninterrupted 401 streak can (spec §1).
	 *
	 * 'hold' is not merely "not yet" — it is the state that drives the operator
	 * notice, i.e. the fast human recovery path.
	 *
	 * @param string $last_pull      'ok'|'revoked'|'transient' (or '' when unknown).
	 * @param mixed  $revoked_since  Unix ts, or anything falsy/garbage.
	 * @return string 'revert'|'hold'|'none'
	 */
	public static function revocation_decision( string $last_pull, $revoked_since, int $now, int $grace ): string {
		$clock = ( is_numeric( $revoked_since ) && (int) $revoked_since > 0 ) ? (int) $revoked_since : 0;
		if ( 'revoked' !== $last_pull ) {
			// A network/5xx failure neither proves health nor proves revocation:
			// it must not clear a running clock, and must not start one.
			return ( 'transient' === $last_pull && $clock > 0 ) ? 'hold' : 'none';
		}
		if ( 0 === $clock ) {
			return 'hold';
		}
		return ( $now - $clock >= $grace ) ? 'revert' : 'hold';
	}

	/**
	 * Poke handler decision (spec §3.1): the unauthenticated poke's ONLY
	 * effect is scheduling the authenticated pull the daily cron would run
	 * anyway. 30-second transient debounce bounds abuse.
	 */
	public static function schedule_pull(): string {
		if ( ! self::is_bridged() ) {
			return 'not_bridged';
		}
		if ( get_transient( self::OPT_POKE_LOCK ) ) {
			return 'debounced';
		}
		set_transient( self::OPT_POKE_LOCK, 1, 30 );
		wp_schedule_single_event( time(), 'consentinel_bridge_pull' );
		return 'scheduled';
	}

	/**
	 * Ask Cloud for hold/verification status. Returns ok=false if Cloud is
	 * unreachable or the token is rejected — callers MUST fail safe on ok=false
	 * (the uninstall guard treats unknown-hold as "do not destroy").
	 *
	 * 'reason' ('ok'|'revoked'|'unreachable') is ADDITIVE and exists so the
	 * Cloud tab can distinguish a rejected token from an unreachable Cloud.
	 * 'ok' keeps its exact meaning: uninstall-runner.php's legal-hold guard
	 * gates on empty($status['ok']) and must keep failing closed.
	 */
	public static function site_status(): array {
		$fail  = static function ( string $reason ): array {
			return [
				'ok'         => false,
				'reason'     => $reason,
				'legal_hold' => false,
				'verified'   => false,
			];
		};
		$token = get_option( self::OPT_TOKEN, '' );
		if ( ! $token ) {
			return $fail( 'unreachable' );
		}
		$res = wp_remote_get(
			self::cloud_base_url() . '/api/bridge/site-status',
			[
				'timeout' => 15,
				'headers' => self::auth_headers( $token ),
			]
		);
		if ( is_wp_error( $res ) ) {
			return $fail( 'unreachable' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		// 401 is the ONE definitive answer: Cloud resolved our token and
		// rejected it. Everything else is ambiguous by construction.
		if ( 401 === $code ) {
			return $fail( 'revoked' );
		}
		if ( 200 !== $code ) {
			return $fail( 'unreachable' );
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) ) {
			return $fail( 'unreachable' );
		}
		return [
			'ok'         => true,
			'reason'     => 'ok',
			'legal_hold' => ! empty( $body['legal_hold'] ),
			'verified'   => ! empty( $body['verified'] ),
		];
	}

	/**
	 * SOFT revert: stop consuming Cloud's config, keep the pairing.
	 *
	 * Deliberately does NOT clear the token, site_id, challenge or crons — the
	 * site stays PAIRED, it just stops being DRIVEN. That is what makes the
	 * auto-revert self-healing: the daily cron keeps running, and a later 200
	 * repopulates the config and re-bridges with no human action. The hard
	 * teardown is unbridge(), which only the operator's Disconnect button calls.
	 *
	 * Everything downstream follows from the ONE existing predicate: config()
	 * becomes [], so Frontend::hooks() takes the local branch (banner, blocker
	 * and recording return, and the dead bundle snippet stops being emitted)
	 * and frontend_locked() releases the admin lock — the controls become
	 * editable at the same instant they become effective again.
	 *
	 * @return bool True iff it acted (idempotent: false when already local).
	 */
	public static function revert_to_local(): bool {
		if ( [] === self::config() ) {
			return false;
		}
		delete_option( self::OPT_CONFIG );
		delete_option( self::OPT_CONFIG_SYNCED_AT );
		update_option( self::OPT_REVERTED_AT, time(), false );
		self::clear_status_cache();
		return true;
	}

	/**
	 * Apply the §3 decision. Separated from daily_sync() so the decision can be
	 * exercised without an HTTP round trip.
	 */
	public static function maybe_auto_revert(): bool {
		if ( ! self::is_bridged() ) {
			return false;
		}
		$decision = self::revocation_decision(
			(string) get_option( self::OPT_LAST_PULL, '' ),
			get_option( self::OPT_REVOKED_SINCE, 0 ),
			time(),
			self::revoke_grace()
		);
		if ( 'revert' !== $decision ) {
			return false;
		}
		$reverted = self::revert_to_local();
		// Severance restores the LOCAL banner, and boot_data() builds the
		// visitor modal from the last live check. Without an immediate re-run
		// a site that reverts after months would show visitors a stale
		// detected list until the next weekly cron. Gated on $reverted, not
		// on $decision alone: revert_to_local() is idempotent (false once
		// already local), so a site that stays severed across several daily
		// cron ticks requests the live check exactly ONCE, at the actual
		// state transition, not on every subsequent tick.
		//
		// SCHEDULED, never called inline — see Scanner::LIVE_CHECK_HOOK. This
		// runs on the daily cron leg that has already spent up to two 15s
		// Cloud calls in daily_sync(); adding a synchronous 20s live check on
		// top of that is how a cron request dies mid-teardown.
		if ( $reverted && class_exists( '\\Consentinel\\Scanner' ) ) {
			wp_schedule_single_event( time(), \Consentinel\Scanner::LIVE_CHECK_HOOK );
		}
		return $reverted;
	}

	/**
	 * The DAILY cron entry point — pull, then decide.
	 *
	 * The poke path and the admin "Sync config now" button keep calling bare
	 * pull_config(): they record evidence but can never tear down. That is
	 * structural, not policy — they do not call the decision at all — so
	 * neither an impatient operator nor a poke flood can accelerate a revert.
	 */
	public static function daily_sync(): void {
		self::pull_config();
		// Display data, pulled AFTER config and deliberately not guarded by its
		// result: a failed summary must not affect enforcement, and a failed
		// config pull must not suppress a summary refresh.
		self::pull_scan_summary();
		self::maybe_auto_revert();
	}

	/**
	 * Every persistent option this class writes. THE single source of truth for
	 * bridge teardown — unbridge() below and the uninstall runner both consume
	 * it, so neither can drift from the other. That drift was a real defect:
	 * uninstall used to delete only the four consentinel_* settings options and
	 * left all eleven bridge rows behind, meaning a LIVE site-scoped bearer
	 * token survived deleting the plugin. Add a new OPT_ constant here when you
	 * add one above, and both paths clean it up for free.
	 *
	 * @return string[]
	 */
	public static function option_keys(): array {
		return [
			self::OPT_TOKEN,
			self::OPT_CHALLENGE,
			self::OPT_SITE_ID,
			self::OPT_CONFIG,
			self::OPT_CONFIG_SYNCED_AT,
			self::OPT_LAST_PULL,
			self::OPT_REVOKED_SINCE,
			self::OPT_REVERTED_AT,
			self::OPT_STALE_DISMISSED_UNTIL,
			self::OPT_SCAN_SUMMARY,
		];
	}

	/**
	 * Every transient this class writes. Separate from option_keys() because
	 * these need delete_transient(), not delete_option() — a transient lives in
	 * two rows (value + timeout) under _transient_ prefixes, so deleting it as
	 * a plain option would orphan the timeout row.
	 *
	 * @return string[]
	 */
	public static function transient_keys(): array {
		return [
			self::OPT_POKE_LOCK,
			self::OPT_STATUS_CACHE,
			self::OPT_VERIFIER,
			self::OPT_STATE,
		];
	}

	public static function unbridge(): void {
		foreach ( self::option_keys() as $opt ) {
			delete_option( $opt );
		}
		foreach ( self::transient_keys() as $transient ) {
			delete_transient( $transient );
		}
		wp_clear_scheduled_hook( 'consentinel_bridge_sync' );
		wp_clear_scheduled_hook( 'consentinel_bridge_pull' );
		// (The status cache used to be cleared here by its own call; it is now
		// one of transient_keys() above, so the explicit call would be a no-op.)
		// Severance restores the LOCAL banner, and boot_data() builds the
		// visitor modal from the last live check (Scanner::should_run_live_check()
		// stopped scheduling it while this site was bridged+published). Without
		// an immediate re-run here, a site that disconnects after months would
		// show visitors a stale detected list until the next weekly cron.
		//
		// SCHEDULED, never called inline. This method runs inside the
		// Disconnect request — the Cloud screen's POST
		// consentinel/v1/admin/cloud/disconnect (Admin_Rest::cloud_disconnect()),
		// or the admin-post Bridge_Admin::handle_disconnect() — BEFORE its
		// response is sent, and run_live_check() budgets
		// LIVE_CHECK_BUDGET_SECONDS = 20 with an 8s home timeout, which on a
		// host with max_execution_time = 30 can fatal. Teardown itself would
		// have completed (every delete_option() above precedes this), but the
		// response would never arrive, so the one action an operator reaches
		// for when the bridge has gone wrong would APPEAR broken. A single
		// event at time() fires on the very next request, so the fresh-list
		// guarantee is kept and nothing blocks.
		if ( class_exists( '\\Consentinel\\Scanner' ) ) {
			wp_schedule_single_event( time(), \Consentinel\Scanner::LIVE_CHECK_HOOK );
		}
	}

	/**
	 * site_status(), cached ~2 minutes so the Cloud screen (and anything else
	 * that wants live status) doesn't fire an HTTP request to Cloud on every
	 * admin page render. Adds a 'checked_at' timestamp (unix time) to the
	 * returned array, set at the moment the underlying call was actually
	 * made — absent from a cache-hit's stored value, it's part of what's
	 * cached, so it correctly reflects when the real check happened, not
	 * when it was read.
	 *
	 * This one MAY block for up to site_status()'s 15-second timeout, so only
	 * the Cloud screen's own request calls it (GET consentinel/v1/admin/cloud
	 * and the Cloud screen's actions). Everything that renders on a general
	 * admin load reads stored_status() instead.
	 */
	public static function cached_status(): array {
		$cached = self::stored_status();
		if ( null !== $cached ) {
			return $cached;
		}
		$status               = self::site_status();
		$status['checked_at'] = time();
		set_transient( self::OPT_STATUS_CACHE, $status, 2 * MINUTE_IN_SECONDS );
		return $status;
	}

	/**
	 * The status cached_status() last stored, or null when none is cached.
	 * NEVER asks Cloud. The app's bootstrap, GET /admin/state, the Overview and
	 * every save response read this, so an ordinary Consentinel screen load
	 * cannot wait on Cloud; a null here means "not checked recently", never a
	 * state of the connection.
	 *
	 * @return array|null
	 */
	public static function stored_status(): ?array {
		$cached = get_transient( self::OPT_STATUS_CACHE );
		return is_array( $cached ) ? $cached : null;
	}

	/** Force the next cached_status() call to hit Cloud again. */
	public static function clear_status_cache(): void {
		delete_transient( self::OPT_STATUS_CACHE );
	}

	/**
	 * Pure mapping from a site_status() result to a display state. No WP
	 * calls, no translatable strings — returns stable KEYS the renderer maps
	 * to escaped, translated copy. Unit-tested in dev/tests/test-bridge.php.
	 *
	 * 'unreachable' = Cloud couldn't be reached, or the token/response was
	 * rejected/malformed (ok:false) — the connection may have been revoked,
	 * so offer reconnect. This DOMINATES: an ok:false result never reads as
	 * verified even if 'verified' happens to be true in the same array (a
	 * stale/mocked value) — an unreachable Cloud cannot be trusted to have
	 * told the truth about anything else in its response.
	 * 'unverified' = connected but domain proof hasn't landed yet.
	 * 'verified' = connected and domain-proved.
	 *
	 * @return array{state:string,reconnect:bool}
	 */
	public static function status_display( array $status ): array {
		if ( empty( $status['ok'] ) ) {
			// A 401 means Cloud resolved our token and rejected it — worth
			// saying plainly, because Reconnect alone cannot fix a site that
			// no longer exists in Cloud. An absent reason reads as
			// 'unreachable', which is the pre-existing, safe default.
			$reason = isset( $status['reason'] ) ? (string) $status['reason'] : '';
			return [
				'state'     => ( 'revoked' === $reason ) ? 'revoked' : 'unreachable',
				'reconnect' => true,
			];
		}
		if ( empty( $status['verified'] ) ) {
			return [
				'state'     => 'unverified',
				'reconnect' => true,
			];
		}
		return [
			'state'     => 'verified',
			'reconnect' => false,
		];
	}

	/**
	 * Pure mapping to the operator-notice state. Stable keys, no WP calls —
	 * same convention as status_display()/config_display().
	 *
	 * The suspected_serving / suspected_local split is a HONESTY requirement,
	 * not cosmetics: a bridged-but-never-published site that gets revoked is
	 * already running its local banner, so its notice must not claim a Cloud
	 * banner is being served.
	 *
	 * @param string $decision     revocation_decision() output.
	 * @param bool   $has_config   Is a published Cloud config currently in force?
	 * @param mixed  $reverted_at  Unix ts of the auto-revert, or anything falsy/garbage.
	 * @return array{state:string}
	 */
	public static function severance_display( string $decision, bool $has_config, $reverted_at ): array {
		$reverted = is_numeric( $reverted_at ) && (int) $reverted_at > 0;
		if ( $reverted && ! $has_config ) {
			return [ 'state' => 'reverted' ];
		}
		if ( 'hold' === $decision || 'revert' === $decision ) {
			return [ 'state' => $has_config ? 'suspected_serving' : 'suspected_local' ];
		}
		return [ 'state' => 'none' ];
	}

	/**
	 * severance_display() for THIS site, read from options only. Deliberately
	 * makes no HTTP call: it renders on every admin page load, so it must be
	 * free.
	 */
	public static function severance_state(): array {
		if ( ! self::is_bridged() ) {
			return [ 'state' => 'none' ];
		}
		$decision = self::revocation_decision(
			(string) get_option( self::OPT_LAST_PULL, '' ),
			get_option( self::OPT_REVOKED_SINCE, 0 ),
			time(),
			self::revoke_grace()
		);
		return self::severance_display(
			$decision,
			[] !== self::config(),
			get_option( self::OPT_REVERTED_AT, 0 )
		);
	}

	/**
	 * How old may the stored config get before we stop calling an outage
	 * "temporary"? Filterable so the live demonstration need not wait a
	 * fortnight.
	 *
	 * 14 days, not 7: WP-Cron only fires on traffic, so a genuinely
	 * low-traffic site can miss several consecutive daily syncs while Cloud is
	 * perfectly reachable. 14 clears any plausible cron gap and sits ~5x the
	 * 72h revocation grace, so the two states never blur.
	 */
	public static function stale_after(): int {
		return (int) apply_filters( 'consentinel_bridge_stale_after', 14 * DAY_IN_SECONDS );
	}

	/**
	 * Is the stored Cloud config too old to keep calling this "temporary"?
	 * PURE — no WP calls, stable keys, unit-tested.
	 *
	 * DISPLAY ONLY (spec §1). This must never be an input to
	 * revocation_decision(), maybe_auto_revert() or revert_to_local(). It is
	 * computed from exactly the transient failures the severance design
	 * refuses to act on, so giving it the power to act would re-create by the
	 * back door the fleet-wide auto-revert that the 401-only rule prevents.
	 *
	 * Measures CONFIG AGE, not outage duration, because age is the thing that
	 * matters (the site enforces rules frozen N days ago) and it is the only
	 * quantity we can honestly report: the plugin cannot tell Cloud being down
	 * from this host blocking outbound, so the copy states an observable and
	 * never a cause.
	 *
	 * Every ambiguous input returns 'fresh'. That is the mirror of
	 * revocation_decision()'s rule: there ambiguity must never REVERT, here it
	 * must never ALARM — the reader (spec §0.2, persona C) cannot verify it,
	 * so a false alarm is worse than silence.
	 *
	 * @param mixed $synced_at Unix ts, or anything absent/garbage.
	 * @return array{state:string,days:int} state = 'fresh'|'stale'
	 */
	public static function staleness_display( $synced_at, int $now, int $threshold ): array {
		$fresh = [
			'state' => 'fresh',
			'days'  => 0,
		];
		if ( ! is_numeric( $synced_at ) || (int) $synced_at <= 0 ) {
			return $fresh;
		}
		$elapsed = $now - (int) $synced_at;
		if ( $elapsed < $threshold ) {
			return $fresh; // also covers a future stamp: negative elapsed.
		}
		return [
			'state' => 'stale',
			'days'  => (int) floor( $elapsed / DAY_IN_SECONDS ),
		];
	}

	/**
	 * staleness_display() for THIS site, read from OPTIONS ONLY — no HTTP,
	 * because it renders on every admin page load and must be free.
	 *
	 * Gated on two conditions, each necessary:
	 *  · config() non-empty — the site must actually be RUNNING frozen Cloud
	 *    settings. A bridged-but-unpublished site is on its local banner with
	 *    unlocked controls, so "your Cloud settings are stale" would be both
	 *    false and confusing. Same predicate as the frontend switch and the
	 *    admin lock, so all three agree by construction.
	 *  · severance_state() is 'none' — revocation messaging wins; a rejected
	 *    site has a more specific story and stacking both reads as noise.
	 *
	 * Deliberately NOT dismissal-gated: a dismissal suppresses the NOTICE, not
	 * the truth, so the Cloud tab keeps reporting real staleness.
	 */
	public static function staleness_state(): array {
		$fresh = [
			'state' => 'fresh',
			'days'  => 0,
		];
		if ( ! self::is_bridged() || [] === self::config() ) {
			return $fresh;
		}
		if ( 'none' !== self::severance_state()['state'] ) {
			return $fresh;
		}
		return self::staleness_display(
			get_option( self::OPT_CONFIG_SYNCED_AT, 0 ),
			time(),
			self::stale_after()
		);
	}

	/**
	 * Is the local config-authoring surface locked because Cloud's published
	 * config is driving this site's frontend? SAME predicate as the
	 * Frontend::hooks() branch (bridged-frontend spec §1) — the frontend
	 * switch and the admin lock can never disagree. A bridged-but-unpublished
	 * site is NOT locked: it still runs the local banner, so local controls
	 * still matter (2026-07-24 decision record, Decision 1).
	 */
	public static function frontend_locked(): bool {
		return [] !== self::config();
	}

	/**
	 * The settings a site keeps editing locally while Cloud drives its
	 * frontend. auto_block and output_buffer_gating are HOST-RESOURCE switches
	 * (whether this server runs each gating layer), not consent policy — WHICH
	 * trackers are gated is Cloud's.
	 *
	 * THE ONE LIST. Admin_Service::LOCKED_EDITABLE is this constant (it
	 * decides which keys a bridged settings save may write, and the REST state
	 * sends it to the app as `bridge.editable`), and toggle_locked() reads it.
	 * The app keeps its own copy in src/app/settings/model.js, which
	 * dev/tests/test-admin-service.php checks against this one.
	 */
	const LOCAL_TOGGLES = [ 'auto_block', 'output_buffer_gating' ];

	/**
	 * Whether a setting is locked because Cloud drives this site's frontend:
	 * True for every key outside LOCAL_TOGGLES while frontend_locked(),
	 * including unknown future keys (fail closed); false for every key when
	 * the site is not locked. The per-key form of the rule Admin_Service
	 * applies to a whole settings save; its one production caller, the
	 * instant-save AJAX endpoint, was removed with the PHP admin.
	 */
	public static function toggle_locked( string $key ): bool {
		if ( ! self::frontend_locked() ) {
			return false;
		}
		return ! in_array( $key, self::LOCAL_TOGGLES, true );
	}
}
