<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * [consentinel_cookie_policy] — the site's Consentinel Cloud cookie policy,
 * rendered as a first-party page under the site's own domain.
 *
 * Cloud generates the policy from a real-browser crawl and HOSTS it at a
 * public URL (a page, a script embed, and this JSON form). Copying HTML into
 * a page failed in the field — page builders reflow it, and every
 * regeneration meant re-pasting — so this shortcode fetches the JSON
 * server-side and prints the HTML itself. No script on the visitor's page,
 * no iframe, and regeneration in Cloud reaches the site within an hour.
 *
 * Bridge status is IRRELEVANT here, deliberately. The document is public and
 * keyed by domain, so a Cloud site with a manual snippet (not bridged) gets
 * it too, and — the part that matters — nothing on this path touches the
 * bridge token, so a failure here can never feed the severance decision
 * (see Bridge::pull_scan_summary() for why that rule exists).
 *
 * Visitors are never made to wait on Cloud once a copy exists:
 *   · a stored copy renders immediately and a refresh goes to WP-Cron;
 *   · a failed refresh keeps the stored copy (last-known-good);
 *   · with NO copy yet, ONE synchronous fetch with a short timeout runs, and
 *     a failure gates retries for five minutes so a Cloud outage does not cost
 *     every page view a timeout.
 * Output is escaped at the return site with wp_kses_post() — the stored HTML
 * is Cloud's generator output, but it is stored in an option, and the rule is
 * escape late, not trust storage.
 */

class Cloud_Policy {
	/** Last-known-good copy: html, version, generated_at, fetched_at. */
	const OPTION = 'consentinel_cloud_policy';
	/** Present while the stored copy is fresh enough not to refresh. */
	const FRESH_TRANSIENT = 'consentinel_cloud_policy_fresh';
	/** Present after a FAILED fetch; gates retries. */
	const RETRY_TRANSIENT = 'consentinel_cloud_policy_retry';
	const CRON_HOOK = 'consentinel_cloud_policy_refresh';

	const FRESH_FOR    = HOUR_IN_SECONDS;
	const RETRY_AFTER  = 5 * MINUTE_IN_SECONDS;
	/** A visitor may be waiting on the first fetch — keep it short. */
	const SYNC_TIMEOUT = 5;
	const CRON_TIMEOUT = 15;

	public static function register(): void {
		add_shortcode( 'consentinel_cookie_policy', [ __CLASS__, 'shortcode' ] );
		add_action( self::CRON_HOOK, [ __CLASS__, 'cron_refresh' ] );
	}

	/**
	 * The domain as Cloud stores it: the Site Address host, lowercased, with a
	 * leading "www." removed (Cloud's addSite normalizes the same way). A real
	 * subdomain is kept — shop.example.com is its own Cloud site.
	 */
	public static function domain(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = strtolower( $host );
		$host = preg_replace( '/^www\./', '', $host );
		/**
		 * The Cloud site domain this WordPress install's policy belongs to.
		 * For a staging copy, or a multisite subsite whose Cloud site is the
		 * network domain, the Site Address is not it. Return a bare hostname.
		 *
		 * @param string $host Site Address host, lowercased, "www." removed.
		 */
		return (string) apply_filters( 'consentinel_cloud_policy_domain', $host );
	}

	public static function url(): string {
		return Bridge::cloud_base_url() . '/policy/' . rawurlencode( self::domain() ) . '/cookies.json';
	}

	/** @return array{html:string,version:int,generated_at:string,fetched_at:int}|null */
	public static function stored(): ?array {
		$s = get_option( self::OPTION );
		if ( ! is_array( $s ) || ! isset( $s['html'] ) || ! is_string( $s['html'] ) || '' === $s['html'] ) {
			return null;
		}
		return $s;
	}

	/**
	 * Fetch and store. Returns true only when a well-formed v1 payload with a
	 * non-empty html string was stored; every other outcome leaves the stored
	 * copy exactly as it was and sets the retry gate.
	 */
	public static function fetch( int $timeout = self::CRON_TIMEOUT ): bool {
		$res = wp_remote_get(
			self::url(),
			[
				'timeout' => $timeout,
				'headers' => [ 'Accept' => 'application/json' ],
			]
		);
		$ok = false;
		if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
			$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			if (
				is_array( $body )
				&& 1 === ( $body['v'] ?? null )
				&& isset( $body['html'] ) && is_string( $body['html'] ) && '' !== trim( $body['html'] )
			) {
				update_option(
					self::OPTION,
					[
						'html'         => $body['html'],
						// The "Generated with Consentinel" footer, rendered by Cloud
						// (0.2.82+) so the link text and its tagging are one
						// implementation across the hosted page, the embed and this
						// shortcode. Present exactly when Cloud says branding shows
						// — Free-tier rule, same flag as the banner — and absent
						// from older payloads, which is the same as "no footer".
						'branding'     => isset( $body['branding'] ) && is_string( $body['branding'] ) ? $body['branding'] : '',
						'version'      => (int) ( $body['version'] ?? 0 ),
						'generated_at' => (string) ( $body['generatedAt'] ?? '' ),
						'fetched_at'   => time(),
					]
				);
				$ok = true;
			}
		}
		if ( $ok ) {
			set_transient( self::FRESH_TRANSIENT, 1, self::FRESH_FOR );
			delete_transient( self::RETRY_TRANSIENT );
		} else {
			set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_AFTER );
		}
		return $ok;
	}

	public static function cron_refresh(): void {
		self::fetch( self::CRON_TIMEOUT );
	}

	/**
	 * Decide whether this render needs Cloud at all, and if so whether the
	 * visitor should wait for it. Only the no-copy case fetches inline.
	 */
	protected static function maybe_refresh(): void {
		if ( get_transient( self::FRESH_TRANSIENT ) || get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		if ( null === self::stored() ) {
			self::fetch( self::SYNC_TIMEOUT );
			return;
		}
		// Stale but present: serve it, refresh in the background. One pending
		// event at a time — a busy page must not queue a fetch per view.
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK );
		}
	}

	public static function shortcode(): string {
		self::maybe_refresh();
		$s = self::stored();
		if ( null === $s ) {
			// Nothing to show a visitor. An operator gets told why, in the
			// spot where they expected the policy to appear.
			if ( current_user_can( 'manage_options' ) ) {
				return '<p class="consentinel-cloud-policy-missing">'
					. esc_html__( 'No cookie policy has been generated in Consentinel Cloud for', 'consentinel-cookie-consent' )
					. ' <code>' . esc_html( self::domain() ) . '</code>. '
					. esc_html__( 'Generating one needs a Consentinel Cloud plan that includes the cookie-policy generator (Pro and above): run a deep crawl there and generate it on the Policies tab. Only site administrators see this note.', 'consentinel-cookie-consent' )
					. '</p>';
			}
			return '';
		}
		// Both parts go through wp_kses_post() at the return site; the footer's
		// <a target="_blank" rel="noopener"> survives it (both attributes are
		// in the post allowlist), and anything Cloud did not emit cannot appear.
		$branding = isset( $s['branding'] ) && is_string( $s['branding'] ) ? $s['branding'] : '';
		return '<div class="consentinel-cookie-policy">' . wp_kses_post( $s['html'] . $branding ) . '</div>';
	}
}
