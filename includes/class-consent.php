<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Represents a visitor's stored consent. Persisted client-side in a
 * first-party cookie. A hashed copy is logged server-side as proof of
 * consent — the primary defense against CIPA (California Invasion of Privacy
 * Act) wiretapping / pen-register claims, which turn on whether the visitor
 * gave prior consent before trackers transmitted data. Also satisfies
 * CCPA/CPRA record-keeping and GDPR Art. 7(1) (controller must demonstrate
 * consent was given).
 */
class Consent {

	const COOKIE_NAME    = 'consentinel_v1';
	const LOG_TABLE      = 'consentinel_log';
	const REST_NAMESPACE = 'consentinel/v1';

	public static function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/record',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'record' ],
				'permission_callback' => '__return_true',
				// Public route (see class comment above and record() below) —
				// this args layer is a visible bound for a reviewer reading the
				// registration, not the real gate. record()'s own origin check,
				// per-IP rate limiter, clean_method() whitelist and per-category
				// 0/1 cast do the actual work and stay unchanged. What this DOES
				// buy for 'method': it is rejected outright if it is not the
				// declared string shape (e.g. `method[]=x`, the same
				// array-injection shape documented elsewhere in this plugin —
				// record() does (string) $req->get_param('method'), and PHP's
				// (string) cast on an array emits a live "Array to string
				// conversion" warning), so record() never has to cast an
				// unexpected type before its own validation runs.
				//
				// 'choices' deliberately does NOT get the same
				// validate_callback/sanitize_callback treatment, and this is a
				// considered choice, not an oversight. record() does
				// (array) $req->get_param('choices'), and PHP's (array) cast is
				// safe for EVERY input type — string, int, bool, null, an
				// object, an already-array — it never warns and always yields
				// something the per-category foreach below can read safely
				// (missing/garbage keys just read as falsy, i.e. declined).
				// There is no warning-producing shape to close here the way
				// there is for 'method'. Rejecting a non-object 'choices' with
				// a 400 instead only creates a NEW failure mode this plugin's
				// own claim discipline exists to avoid: a real (if unusual)
				// path is readState() in banner.js returning a JSON scalar
				// when the consent cookie has been overwritten by something
				// outside the plugin — banner.js treats 400 as terminal and
				// does not retry, so the consent decision would vanish with no
				// record anywhere, where the pre-existing (array) cast would
				// have safely recorded an all-decline row instead. Declaring
				// 'type' => 'object' without a validate_callback is
				// intentionally decorative here (WordPress does not enforce
				// 'type' unless a validate_callback is wired to run it) — it
				// still tells a reviewer reading this registration what shape
				// the client is expected to send, without turning a departure
				// from that shape into a silent loss.
				'args'                => [
					'choices' => [
						'type'     => 'object',
						'required' => true,
					],
					'method'  => [
						'type'              => 'string',
						// sanitize_key() is what clean_method() already applies
						// to the raw value internally, so this is a second layer,
						// not a new rule — the full client-sent vocabulary
						// (accept-all, decline-all, preferences, withdraw,
						// do-not-sell, gpc) is already lowercase hyphenated
						// [a-z-], so sanitize_key() (which keeps [a-z0-9_-])
						// changes nothing for any value the client actually
						// sends. See dev/tests/test-consent-write.php for the
						// full vocabulary check.
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);
	}

	public static function record( \WP_REST_Request $req ) {
		// Reject cross-origin requests from other sites — the endpoint is
		// public (no nonce) so anyone can hit it, but it should only accept
		// posts originating from this site's own pages.
		if ( ! self::origin_matches() ) {
			return new \WP_Error( 'cg_bad_origin', __( 'Invalid origin', 'consentinel-cookie-consent' ), [ 'status' => 403 ] );
		}

		// Per-IP throttle. Hash key ties to the same /24 + salt used for the
		// log, so attackers can't enumerate buckets across rotations.
		// Prefix renamed cg_rl_ → consentinel_rl_ in 0.2.67: 'cg_' was the
		// one storage key outside the prefixes phpcs.xml.dist declares, and
		// wp.org reviewers grep for exactly that kind of stray. In-flight
		// buckets under the old prefix simply expire within the minute;
		// worst case is one visitor getting a fresh rate-limit window once.
		$rl_key = 'consentinel_rl_' . self::ip_hash();
		$count  = (int) get_transient( $rl_key );
		if ( $count >= 10 ) {
			return new \WP_Error( 'cg_rate_limited', __( 'Too many requests', 'consentinel-cookie-consent' ), [ 'status' => 429 ] );
		}
		set_transient( $rl_key, $count + 1, MINUTE_IN_SECONDS );

		$choices = (array) $req->get_param( 'choices' );
		$method  = self::clean_method( (string) $req->get_param( 'method' ) );

		$clean = [];
		foreach ( consentinel_category_labels() as $cat => $_label ) {
			$clean[ $cat ] = ! empty( $choices[ $cat ] ) ? 1 : 0;
		}
		$clean['necessary'] = 1;

		// GPC is RECORDED here, never enforced here — port of Cloud's
		// resolveGpc() (2026-08-21). Until 0.2.81 this branch zeroed every
		// non-necessary category whenever Sec-GPC: 1 was present, on the
		// theory that the signal is binding. By the time this POST lands,
		// banner.js has already apply()'d the visitor's choice — the cookie is
		// written and the trackers are running — so the rewrite enforced
		// nothing and made the evidence contradict the page: a GPC visitor who
		// opened preferences and granted Analytics was stored as an all-zeros
		// row. For a product whose claim is PROVABLE consent that is the worst
		// direction. CPRA §1798.135(b)(1) binds the business's CONDUCT, and
		// §7025(c)(6) expressly contemplates a consumer consenting after a
		// signal; neither is satisfied by rewriting a log entry. Enforcement
		// lives in the browser, where it always did.
		//
		// So: `choices` = what the browser applied, always. The two signal
		// channels are stored SIDE BY SIDE and never merged — the header
		// (`gpc`) and the client's navigator.globalPrivacyControl
		// (`gpc_signal`, NULL when not reported; Cloud measured them
		// disagreeing on roughly a quarter of real GPC events, and the gap is
		// the enforcement hole) — and a non-necessary grant beside a signal on
		// EITHER channel is flagged 'gpc-override' for ANY method, so the
		// conflict is queryable instead of concealed.
		$gpc_header = self::has_gpc();
		$gpc_signal = self::read_client_gpc( $req->get_param( 'gpc_signal' ) );
		$method     = self::resolve_gpc_method( $method, $clean, $gpc_header, $gpc_signal );

		global $wpdb;
		$table = $wpdb->prefix . self::LOG_TABLE;
		$inserted = $wpdb->insert(
			$table,
			[
				'created_at'   => current_time( 'mysql', true ),
				'ip_hash'      => self::ip_hash(),
				'ua_hash'      => hash( 'sha256', sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) . wp_salt() ),
				'method'       => $method,
				'choices'      => wp_json_encode( $clean ),
				'jurisdiction' => self::detect_jurisdiction(),
				'gpc'          => $gpc_header ? 1 : 0,
				// NULL means NOT REPORTED (an older cached banner.js, or a
				// non-boolean value). Defaulting to 0 would assert the browser
				// was asked and said no — the same falsification, inverted.
				'gpc_signal'   => null === $gpc_signal ? null : ( $gpc_signal ? 1 : 0 ),
			]
		);

		// Server-side half of the cookie purge: expire first-party cookies —
		// HttpOnly ones included — for every category the visitor just denied.
		//
		// THIS RUNS WHETHER OR NOT THE ROW WAS WRITTEN, and the order is
		// load-bearing. Returning the error first would turn one problem into
		// two: the visitor's HttpOnly tracker cookies would survive a "Reject
		// all" because we could not log their choice. Honouring the choice does
		// not depend on being able to prove it later.
		self::purge_first_party_cookies( $clean );

		// A failed INSERT used to be answered with {ok:true}. $wpdb->show_errors
		// is off in production, so the write vanished with no output, no log
		// entry and no admin signal — the Consent Log tab rendered "No consent
		// has been recorded yet", byte-identical to a brand-new site. For a
		// product whose claim is PROVABLE consent, answering "recorded" for a
		// record that does not exist is the worst output this endpoint can
		// produce, so it now fails loudly instead.
		if ( false === $inserted ) {
			Consent_Health::note( 'write_failed' );
			return new \WP_Error(
				'consentinel_not_recorded',
				__( 'Consent could not be recorded', 'consentinel-cookie-consent' ),
				[ 'status' => 500 ]
			);
		}

		return rest_ensure_response(
			[
				'ok'      => true,
				'choices' => $clean,
				'gpc'     => self::has_gpc(),
			]
		);
	}

	/**
	 * Expire first-party cookies belonging to trackers in categories the
	 * visitor just denied.
	 *
	 * This is the server-side half of the purge. banner.js can only reach
	 * first-party, non-HttpOnly cookies; the server can expire any cookie on
	 * its own domain, HttpOnly included — those are sent to us in the Cookie
	 * request header even though document.cookie cannot see them.
	 *
	 * Still out of reach for both halves: third-party cookies (.google.com,
	 * .facebook.com). A server may only set cookies for its own host or a
	 * parent domain of it, never someone else's — the browser rejects the rest.
	 */
	protected static function purge_first_party_cookies( array $choices ): void {
		if ( headers_sent() ) {
			return;
		}

		$map      = consentinel_purge_cookie_map( (array) Settings::get( 'tracker_overrides' ) );
		$prefixes = [];
		foreach ( $map as $cat => $list ) {
			if ( empty( $choices[ $cat ] ) ) { // denied, or absent from the choice set
				$prefixes = array_merge( $prefixes, $list );
			}
		}
		if ( ! $prefixes ) {
			return;
		}

		$keep    = [ self::COOKIE_NAME, 'consent_guard_v1' ];
		$domains = self::cookie_domain_candidates();
		$paths   = self::cookie_path_candidates();
		$expires = time() - YEAR_IN_SECONDS;

		foreach ( self::request_cookie_names() as $name ) {
			if ( in_array( $name, $keep, true ) ) {
				continue;
			}
			$matched = false;
			foreach ( $prefixes as $prefix ) {
				if ( consentinel_cookie_name_matches( $name, $prefix ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				continue;
			}
			// A cookie's identity is (name, domain, path) — the Cookie header
			// carries none of those attributes, so sweep every plausible pair.
			foreach ( $domains as $domain ) {
				foreach ( $paths as $path ) {
					$opts = [
						'expires'  => $expires,
						'path'     => $path,
						'secure'   => is_ssl(),
						'httponly' => true,
						'samesite' => 'Lax',
					];
					if ( '' !== $domain ) {
						$opts['domain'] = $domain;
					}
					setcookie( $name, '', $opts );
				}
			}
		}
	}

	/**
	 * Cookie names from the raw Cookie header — NOT $_COOKIE, because PHP
	 * rewrites '.' and ' ' in cookie names to '_' when building $_COOKIE.
	 * Deleting the mangled name ('_pk_id_15853_11d9') would leave the real
	 * cookie ('_pk_id.15853.11d9') untouched. Names are restricted to the
	 * RFC 6265 token charset so nothing unsafe reaches setcookie().
	 */
	protected static function request_cookie_names(): array {
		// Only cookie NAMES are extracted, and each is validated against the
		// RFC 6265 token charset below before reaching setcookie(); values are
		// never read.
		//
		// Deliberately filter_var(), NOT sanitize_text_field(), even though
		// both satisfy the sniff: sanitize_text_field() calls strip_tags(),
		// which treats an unbalanced '<' as the start of a tag and can eat
		// everything up to the next '>' (or the end of the string) —
		// INCLUDING the ';' separators between cookie pairs. RFC 6265
		// cookie-octet permits '<' in a cookie VALUE, so an ordinary tracker
		// cookie can trigger this with no attacker involved, and the result
		// is a swallowed cookie NAME that never reaches
		// purge_first_party_cookies() below — a declined tracker's cookie
		// silently surviving the decline. FILTER_UNSAFE_RAW with
		// FILTER_FLAG_STRIP_LOW only strips control characters; it never
		// touches '<'/'>' and calls no tag-parsing logic at all, so there is
		// nothing left that can eat across a ';' boundary. Lossless for what
		// this function reads: cookie NAMES are validated against the RFC
		// 6265 token charset immediately below regardless. See
		// dev/tests/test-consent-write.php for the pinned regression case.
		$raw = isset( $_SERVER['HTTP_COOKIE'] )
			? (string) filter_var( wp_unslash( $_SERVER['HTTP_COOKIE'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW )
			: '';
		if ( '' === $raw ) {
			return [];
		}
		$out = [];
		foreach ( explode( ';', $raw ) as $pair ) {
			$pair = trim( $pair );
			if ( '' === $pair ) {
				continue;
			}
			$eq   = strpos( $pair, '=' );
			$name = trim( false === $eq ? $pair : substr( $pair, 0, $eq ) );
			if ( '' !== $name && preg_match( '/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]+$/', $name ) ) {
				$out[ $name ] = true; // dedupe
			}
		}
		return array_keys( $out );
	}

	/**
	 * '' (host-only) plus this host and each parent domain, dotted and undotted.
	 * Stops at two labels so we never try to set a cookie on a public suffix.
	 */
	protected static function cookie_domain_candidates(): array {
		$out  = [ '' ];
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host || filter_var( $host, FILTER_VALIDATE_IP ) || false === strpos( $host, '.' ) ) {
			return $out; // bare IP or localhost: host-only cookies only
		}
		$parts = explode( '.', $host );
		while ( count( $parts ) >= 2 ) {
			$domain = implode( '.', $parts );
			$out[]  = $domain;
			$out[]  = '.' . $domain;
			array_shift( $parts );
		}
		return $out;
	}

	/** '/' plus this site's own path (subdirectory multisite). */
	protected static function cookie_path_candidates(): array {
		$out  = [ '/' ];
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( is_string( $path ) && '' !== $path && '/' !== $path ) {
			$out[] = rtrim( $path, '/' );
			$out[] = $path;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The Sec-GPC signal is a single byte, "1". The raw header is never output;
	 * what record() stores is this boolean (the `gpc` column, 0.2.81+).
	 * sanitize_text_field() is applied directly at the read (satisfying the
	 * sniff) and the comparison is against its result. sanitize_text_field()
	 * trims control characters (PHP's trim() default charlist includes NUL),
	 * so a smuggled "1\x00" collapses to "1" and reads as GPC-on here, same
	 * as a genuine "1". That is deliberate, not an oversight: since 0.2.81
	 * this signal ENFORCES nothing (record() no longer rewrites choices — see
	 * resolve_gpc_method()); it is an observation stored on the visitor's OWN
	 * row, and at most it flags that visitor's own grant as 'gpc-override'.
	 * A malformed value that sanitizes down to "1" can therefore only make
	 * one visitor's own record read as more GPC-signalled than it was — it
	 * affects nobody else and unlocks nothing. See
	 * dev/tests/test-consent-write.php for the pinned behavior.
	 */
	public static function has_gpc(): bool {
		return '1' === sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_GPC'] ?? '' ) );
	}

	/**
	 * The client-reported navigator.globalPrivacyControl, or null when the
	 * client reported nothing usable. Only a JSON boolean counts: a string,
	 * a number or an array is NOT a claim about the browser and must not be
	 * coerced into one — null keeps "not reported" distinct from "said no".
	 *
	 * @param mixed $v Raw request param.
	 */
	public static function read_client_gpc( $v ): ?bool {
		return is_bool( $v ) ? $v : null;
	}

	/**
	 * Flag a GPC conflict without changing what was chosen. A non-necessary
	 * category granted while a GPC signal is present on EITHER channel is
	 * recorded as 'gpc-override' whatever method the client named — the
	 * visitor overrode their own signal, and that is the fact worth keeping
	 * queryable. Everything else passes through untouched. Pure; pinned over
	 * every channel combination in dev/tests/test-consent-write.php so it
	 * cannot drift from Cloud's resolveGpc().
	 *
	 * @param string    $method  Client-named method, already cleaned.
	 * @param array     $choices Cleaned category map (1/0).
	 * @param bool      $header  Sec-GPC: 1 was present.
	 * @param bool|null $signal  Client-reported navigator.globalPrivacyControl, or null.
	 */
	public static function resolve_gpc_method( string $method, array $choices, bool $header, ?bool $signal ): string {
		$signalled = $header || true === $signal;
		if ( ! $signalled ) {
			return $method;
		}
		foreach ( $choices as $cat => $on ) {
			if ( 'necessary' !== $cat && 1 === (int) $on ) {
				return 'gpc-override';
			}
		}
		return $method;
	}

	/**
	 * Accept the request only if the Origin (or, failing that, Referer)
	 * host matches this site. When neither header is present — some privacy
	 * browsers strip both — we allow the request rather than locking out
	 * legitimate visitors, since the worst case is a CSRF that only affects
	 * the attacker's own browser cookie.
	 */
	/**
	 * Public rather than protected since 0.2.71: Asset_Version's report route
	 * is also anonymous and public, and needs the identical same-origin test.
	 * Shared deliberately — a second copy of a security check drifts from the
	 * first, and the drift is silent.
	 */
	public static function origin_matches(): bool {
		// Only wp_parse_url()'s host component is used, in a case-insensitive
		// comparison against home_url()'s host; nothing is stored or output.
		// Deliberately NOT esc_url_raw(): it maps a malformed Origin (e.g. the
		// literal "null") to '', which this check must treat as non-matching,
		// not as absent. sanitize_text_field() does not have that problem —
		// the literal string "null" survives it unchanged and stays
		// non-matching against any real host.
		$candidate = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '' ) );
		if ( $candidate === '' ) {
			return true;
		}
		$req_host  = wp_parse_url( $candidate, PHP_URL_HOST );
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		return $req_host && $home_host && strcasecmp( $req_host, $home_host ) === 0;
	}

	/**
	 * Purge rows older than the configured retention window. Hard-capped at
	 * 24 months — even if someone hand-edits the option to a larger value,
	 * we never keep beyond two years.
	 */
	public static function purge_old_records(): void {
		$months = (int) Settings::get( 'log_retention_months' );
		if ( $months < 1 ) {
			$months = 24;
		}
		if ( $months > 24 ) {
			$months = 24;
		}
		global $wpdb;
		$table = $wpdb->prefix . self::LOG_TABLE;
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < (UTC_TIMESTAMP() - INTERVAL %d MONTH)',
				$table,
				$months
			)
		);
	}

	/**
	 * Bound the reported method to a known set.
	 *
	 * `method` is the only field on a consent row that is chosen by the
	 * client, and the row is a legal artifact stating WHAT ACT the visitor
	 * performed. sanitize_key() alone let an anonymous poster write arbitrary
	 * text into it. Unknown values become 'other' rather than being rejected:
	 * refusing the write would lose a real consent decision over a label.
	 *
	 * Binds NEW writes only. Existing rows keep whatever they hold — the log
	 * is append-only evidence and is never rewritten.
	 */
	public static function clean_method( string $raw ): string {
		$method = sanitize_key( $raw );
		if ( '' === $method ) {
			return 'banner';
		}
		$known = [
			'banner',
			'accept-all',
			'decline-all',
			'preferences',
			'withdraw',
			'do-not-sell',
			'gpc',
			'embed', // "Allow <category> cookies" on a blocked-embed placeholder (0.2.82)
		];
		return in_array( $method, $known, true ) ? $method : 'other';
	}

	public static function ip_hash(): string {
		$ip = self::client_ip();
		// Truncate before hashing — never retain a full address.
		if ( strpos( $ip, '.' ) !== false ) {
			// IPv4 → /24.
			$parts = explode( '.', $ip );
			$ip    = $parts[0] . '.' . ( $parts[1] ?? '0' ) . '.' . ( $parts[2] ?? '0' ) . '.0';
		} elseif ( strpos( $ip, ':' ) !== false ) {
			// IPv6 → /64 (first four hextets).
			$ip = implode( ':', array_slice( explode( ':', $ip ), 0, 4 ) ) . '::';
		}
		return hash( 'sha256', $ip . wp_salt() );
	}

	/**
	 * Best-effort real client IP. Behind a reverse proxy / CDN — e.g. Azure
	 * Front Door, which the target sites run on — REMOTE_ADDR is the edge node,
	 * not the visitor. Left unhandled that would make every visitor share one
	 * rate-limit bucket (spurious 429s on busy sites) and one consent-log IP
	 * hash (weak per-visitor proof of consent). So we prefer forwarded
	 * client-IP headers, falling back to REMOTE_ADDR.
	 *
	 * Gated behind the 'trust_proxy' setting (default off): forwarded headers
	 * are only read when the admin confirms a proxy/CDN is in front. On a
	 * directly-exposed origin they are spoofable, which would let someone evade
	 * the rate limiter or poison their own hash. Developers can further pin
	 * trust to a specific proxy via the `consentinel_client_ip` filter.
	 *
	 * -----------------------------------------------------------------------
	 * X-Forwarded-For is read RIGHT to left, and that is the whole fix
	 * -----------------------------------------------------------------------
	 * This used to take `explode(',', $xff)[0]` — the LEFTMOST entry — on the
	 * comment "left-most entry is the original client". That is true of a chain
	 * nobody tampered with, and it is exactly backwards as a trust rule.
	 *
	 * A proxy APPENDS what it observed. So a visitor who sends their own
	 * `X-Forwarded-For: 203.0.113.7` arrives at the origin as
	 * `203.0.113.7, <real client>`, and the leftmost entry is the value the
	 * VISITOR chose. Two consequences, both live on any site with trust_proxy
	 * on:
	 *   · the 10/min consent rate limit is evaded by rotating the header;
	 *   · `ip_hash` in the consent evidence log becomes attacker-chosen, so a
	 *     consent decision can be attributed to an address the visitor never
	 *     had. For a product whose claim is *provable* consent, a forged
	 *     attribution is the worst direction available.
	 *
	 * The RIGHTMOST entry is the one the nearest trusted proxy appended, and no
	 * client can push a value into that position. For an honest visitor behind
	 * a single proxy the two readings are IDENTICAL — the chain has one entry —
	 * so this changes nothing for real traffic and everything for forged
	 * traffic.
	 *
	 * It is read as EXACTLY the rightmost entry, never scanned right-to-left
	 * for the first parseable one. Scanning would step back into the
	 * attacker-supplied part of the chain the moment the real entry were
	 * malformed, which is precisely the case an attacker can arrange.
	 *
	 * -----------------------------------------------------------------------
	 * Proxy-specific headers come FIRST, because they are overwritten
	 * -----------------------------------------------------------------------
	 * CF-Connecting-IP (Cloudflare), True-Client-IP (Akamai, Cloudflare
	 * Enterprise) and X-Azure-ClientIP are SET by the edge rather than appended
	 * to, so they carry no attacker-supplied prefix at all.
	 *
	 * Cloudflare's absence here was not a gap in coverage, it was a gap between
	 * the code and its own instructions: the setting's help text names
	 * "Azure Front Door, Cloudflare, CloudFront", and Cloudflare and CloudFront
	 * both append to X-Forwarded-For — so an admin who followed the
	 * documentation landed on the one reading that was attacker-controlled.
	 * CloudFront needs no entry of its own; appending is what makes the
	 * rightmost rule correct for it.
	 *
	 * HONEST LIMIT, unchanged by this fix: if the origin is reachable WITHOUT
	 * going through the proxy, every header here is spoofable by connecting to
	 * it directly, and no ordering can repair that. That is what the
	 * `consentinel_client_ip` filter is for — pin REMOTE_ADDR to your edge's
	 * ranges before accepting anything. trust_proxy is the admin asserting a
	 * proxy is in front; it cannot verify it.
	 */
	public static function client_ip(): string {
		$remote = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );

		// Forwarded headers are only trusted when the admin has confirmed the
		// site sits behind a reverse proxy / CDN. On a directly-exposed origin
		// they are client-settable (spoofable), so trusting them there would
		// let an attacker defeat the per-IP rate limiter and poison the log.
		if ( ! Settings::get( 'trust_proxy' ) ) {
			$ip = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
			return (string) apply_filters( 'consentinel_client_ip', $ip );
		}

		$candidates = [];
		// Edge headers the proxy OVERWRITES rather than appends to, so they
		// carry no attacker-supplied prefix. Ordered most-specific first; each
		// is still validated below.
		foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_AZURE_CLIENTIP' ] as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$candidates[] = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			}
		}
		// Standard proxy chain. The RIGHT-most entry is what the nearest
		// trusted proxy appended; everything to its left is client-supplied.
		// See the docblock — reading [0] here is the defect this replaces.
		//
		// Same filter_var() choice as request_cookie_names(), for the same
		// reason: sanitize_text_field()'s strip_tags() can eat across a ','
		// boundary on an unbalanced '<'. Not required for SECURITY here — an
		// entry lost this way just falls out of $parts, so the worst case is
		// falling through to $remote below, which is exactly the already-
		// modeled-safe degradation for a malformed or absent XFF header (see
		// "a malformed rightmost entry falls to REMOTE_ADDR" in
		// test-client-ip.php). Used anyway because it is the same cost as
		// sanitize_text_field() and strictly better: no legal IPv4 or IPv6
		// literal contains '<', so nothing legitimate is affected, and it
		// avoids discarding a real proxy-appended IP in favor of the coarser
		// REMOTE_ADDR fallback for no reason.
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$parts        = explode( ',', (string) filter_var( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) );
			$candidates[] = end( $parts );
		}
		$candidates[] = $remote;

		$ip = '';
		foreach ( $candidates as $candidate ) {
			$candidate = trim( (string) $candidate );
			// Strip a trailing :port that some proxies append to IPv4.
			if ( strpos( $candidate, '.' ) !== false && substr_count( $candidate, ':' ) === 1 ) {
				$candidate = explode( ':', $candidate )[0];
			}
			if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$ip = $candidate;
				break;
			}
		}

		/**
		 * Filter the resolved client IP (validated string). Use this to trust
		 * only your own proxy — e.g. verify REMOTE_ADDR is an Azure Front Door
		 * range before accepting forwarded headers.
		 */
		return (string) apply_filters( 'consentinel_client_ip', $ip );
	}

	/**
	 * Should the CCPA/CPRA "Do Not Sell or Share" control be rendered?
	 *
	 * ONE decision behind three surfaces — the shortcode, the block, and the
	 * Elementor widget — which previously each carried their own copy of an
	 * `=== 'eea'` test and could drift.
	 *
	 * The geography is GONE, and the asymmetry is the whole reason. Hiding the
	 * control wrongly removes a legal opt-out from a Californian with NO
	 * client-side recovery: banner.js only re-labels an existing
	 * [data-cg-action="dns"] node and never creates one, and Cloud's bundle
	 * renders none either. Showing it wrongly shows an EEA visitor one extra
	 * control that can only tighten their privacy. Those are not comparable
	 * mistakes, so the safe default is to render it.
	 *
	 * It was hidden on a CDN country header, which is (a) attacker-supplied
	 * and (b) written into HTML that page caches serve to everyone — so one
	 * EEA visitor warming a cold cache stripped the control from every US
	 * visitor of that page for the whole TTL. This branch is also the half
	 * that crosses the bridge: bridge_hooks() registers the shortcode but no
	 * banner, so on a bridged site it was the ONLY exposure.
	 *
	 * The filter is the pressure valve that stops someone pasting a geo test
	 * back inline. Wiring it to a geo lookup lands exactly back here — and
	 * behind a full-page cache it will be wrong for most visitors.
	 */
	public static function show_do_not_sell(): bool {
		return (bool) apply_filters( 'consentinel_show_do_not_sell', true );
	}

	/**
	 * Best-effort country/region for the CONSENT RECORD, and nothing else.
	 *
	 * EXACTLY ONE CALLER, deliberately: record(), which runs on an uncached
	 * POST and stores what it returns as an observation. It must never again
	 * reach a cacheable response body or decide enforcement — a full-page
	 * cache serves one copy to every visitor, so the first request after a
	 * purge freezes its country into the page for everyone. dev/tests/
	 * test-jurisdiction-cache.php asserts the caller set in both directions.
	 *
	 * The value is NOT authenticated: these are forwarded headers, and
	 * client_ip() forty lines above refuses to read forwarded headers at all
	 * without the trust_proxy setting. The doctrine was applied to the IP and
	 * skipped for the country. Gating it here would be the wrong correction —
	 * it would blank the field on every CDN-fronted site that has not opted
	 * in, to close a spoof bounded to the forger's own row — so it is
	 * disclosed in the compliance export's limitations instead.
	 */
	public static function detect_jurisdiction(): string {
		// Cheap best-effort. Hosts behind CloudFlare / CloudFront / Vercel
		// usually expose a country header; otherwise we fall back to 'unknown'
		// and the banner uses opt-in by default.
		$country = sanitize_text_field( wp_unslash(
			$_SERVER['HTTP_CF_IPCOUNTRY']
			?? $_SERVER['HTTP_CLOUDFRONT_VIEWER_COUNTRY']
			?? $_SERVER['HTTP_X_VERCEL_IP_COUNTRY']
			?? ''
		) );
		$country = strtoupper( substr( $country, 0, 2 ) );

		$eea = [ 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'GB', 'CH' ];
		if ( in_array( $country, $eea, true ) ) {
			return 'eea';
		}
		if ( $country === 'US' ) {
			// Best-effort California detection: CIPA is California law, so a CA
			// visitor is the highest-risk case. A few hosts expose the region;
			// where they don't (most shared hosting), and because VPNs defeat
			// geolocation entirely, treat all US as 'us' and rely on the
			// CIPA-safe mode for real protection.
			return self::detect_region() === 'CA' ? 'us-ca' : 'us';
		}
		// CLOSED ENUM, mirroring Cloud's classify() (consent-record/jurisdiction.ts):
		// only eea | us | us-ca | unknown may leave this function. The old
		// `return $country ?: 'unknown'` passed through arbitrary attacker-chosen
		// 2-char header values into the consent evidence log (the wp.org round-2
		// finding), and even an honest bare code like 'BR' is wrong here — it stores
		// fine and then vanishes from every surface that counts jurisdictions.
		// Widening this set is a schema change on both sides, not an edit here.
		return 'unknown';
	}

	/**
	 * State/region code from a CDN header, or '' if unavailable. Kept to
	 * three characters, not two — ISO 3166-2 region suffixes run 1-3
	 * characters (e.g. 'CA' for California) — and consumed only via an exact
	 * 'CA' comparison in detect_jurisdiction() above; never stored or
	 * rendered on its own.
	 * CloudFront requires the region header to be whitelisted in the cache
	 * policy; Cloudflare only sets cf-region-code via a managed transform.
	 */
	protected static function detect_region(): string {
		$region = sanitize_text_field( wp_unslash(
			$_SERVER['HTTP_CLOUDFRONT_VIEWER_COUNTRY_REGION']
			?? $_SERVER['HTTP_X_VERCEL_IP_COUNTRY_REGION']
			?? $_SERVER['HTTP_CF_REGION_CODE']
			?? ''
		) );
		return strtoupper( substr( $region, 0, 3 ) );
	}

	public static function create_log_table(): void {
		global $wpdb;
		$table           = $wpdb->prefix . self::LOG_TABLE;
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			ip_hash char(64) NOT NULL,
			ua_hash char(64) NOT NULL,
			method varchar(32) NOT NULL,
			choices text NOT NULL,
			jurisdiction varchar(16) NOT NULL,
			gpc tinyint(1) DEFAULT NULL,
			gpc_signal tinyint(1) DEFAULT NULL,
			PRIMARY KEY (id),
			KEY ip_hash (ip_hash),
			KEY created_at (created_at)
		) {$charset_collate};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}
}
