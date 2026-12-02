<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Is the consent log actually recording consent?
 *
 * WHY THIS EXISTS. Until 0.2.74 every failure on the consent write path was
 * silent. The client sent a WordPress nonce that a cached page made stale, so
 * core answered 403 before our callback ran; the client never inspected the
 * response; and the server answered {ok:true} whether or not the row was
 * written. A site could serve a working banner, close it on every click, and
 * record nothing at all — and the Consent Log tab said "No consent has been
 * recorded yet", which is byte-identical to a site nobody has visited. The
 * write path is fixed; this class exists so that the next failure on it is
 * visible instead of silent.
 *
 * THE ORGANIZING RULE, and it decides every surface here: ONLY A SIGNAL AN
 * UNAUTHENTICATED THIRD PARTY CANNOT MANUFACTURE MAY RAISE AN ALARM. /record
 * is a public endpoint, so anyone with curl can produce a rejected origin or
 * a throttled request at will. Counting those in an admin notice would hand a
 * stranger a false-alarm generator pointed at the site owner. So refusals we
 * merely observe are diagnostics and are not surfaced at all; only conditions
 * our own code concludes — a write we attempted and
 * that failed, or a log whose rows cannot be telling us about different
 * visitors — interrupt anybody.
 *
 * SUCCESSES ARE NEVER COUNTED HERE. The healthy number is COUNT(*) on the
 * consent log itself, derived from the artifact rather than from a parallel
 * counter that could disagree with it. Only failures accumulate. That also
 * means the happy path performs zero option writes.
 *
 * NO AUTO-CLEAR ON SUCCESS, deliberately, and this is a lesson taken from the
 * sibling class rather than a preference. Asset_Version::receive_report()
 * deletes its stored report when a client claims the current version, which
 * means one anonymous POST silences it, and under partial staleness the
 * healthy visitors' honest reports continuously erase the stale visitors'
 * honest ones. Records here age out at READ time instead: same self-heal, no
 * attacker-triggerable write.
 *
 * HONEST LIMIT, stated because the gap is real and cannot be closed from
 * here: this can only see failures that REACH our code. A WAF, a security
 * plugin, or core itself rejecting /record above our callback is invisible to
 * it — nothing of ours runs. That is the residual path once the nonce header
 * is gone, and detecting it needs a request the site makes to itself, which
 * is deliberately not built here.
 */
class Consent_Health {

	/** Accumulated failure record. Only ever written on a failure. */
	const RECORD_OPTION = 'consentinel_consent_health';

	/** Per-site notice dismissal, keyed by plugin version like Asset_Version. */
	const DISMISSED_OPTION = 'consentinel_consent_health_dismissed';

	/** A stored failure older than this stops being reported. */
	const RECORD_TTL = 2592000; // 30 days.

	/**
	 * Rows needed before a single distinct ip_hash means anything. Below this
	 * a genuine low-traffic site trips the check for no reason.
	 */
	const COLLAPSE_MIN_ROWS = 50;

	/**
	 * Distinct user agents needed alongside a single ip_hash. Many browsers
	 * behind one address is the CDN-collapse signature, and a single flooder
	 * cannot forge it.
	 */
	const COLLAPSE_MIN_AGENTS = 3;

	/** Cache for the collapsed-address scan. See collapsed_ip(). */
	const COLLAPSE_CACHE = 'consentinel_consent_health_collapse';

	/** 12 hours: this detects a persistent configuration fault, not an event. */
	const COLLAPSE_CACHE_TTL = 43200;

	public static function hooks(): void {
		add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );
		add_action( 'admin_init', [ __CLASS__, 'maybe_handle_dismiss' ] );
		add_filter( 'site_status_tests', [ __CLASS__, 'register_site_health_test' ] );
		// The action name is DERIVED, never written out, because WordPress
		// mangles the test id on its way to the browser and the mangling is
		// easy to get wrong — I got it wrong first (see below).
		add_action(
			'wp_ajax_' . self::async_action_name( self::OUTPUT_GATING_TEST ),
			[ __CLASS__, 'ajax_output_gating_site_health_test' ]
		);
	}

	/** Site Health test id for the output-gating check. */
	const OUTPUT_GATING_TEST = 'consentinel_output_gating';

	/**
	 * The AJAX action WordPress will actually dispatch for an async test id.
	 *
	 * ===========================================================================
	 * WHY THIS IS DERIVED RATHER THAN SPELLED OUT
	 * ===========================================================================
	 * wp-admin/js/site-health.js builds it as:
	 *
	 *     'action': 'health-check-' + this.test.replace( '_', '-' )
	 *
	 * `String.prototype.replace` with a STRING searchValue replaces only the
	 * FIRST occurrence. So `consentinel_output_gating` becomes
	 * `consentinel-output_gating` — one underscore hyphenated, the rest left
	 * alone — and the dispatched action is
	 * `health-check-consentinel-output_gating`.
	 *
	 * This shipped registered under `health-check-consentinel_output_gating`,
	 * which nothing dispatches. admin-ajax.php then wp_die('0', 400)s, and the
	 * failure is SILENT: site-health.js's failure path builds an issue with no
	 * `test` key, validateIssueData() requires one, so appendIssue() discards it
	 * and the screen simply completes with the row ABSENT. No spinner, no error,
	 * no row — which is precisely the silent-nothing this check exists to end.
	 *
	 * `preg_replace` with a limit of 1 mirrors the JS exactly. Verified against
	 * wp-admin/js/site-health.js in WordPress 7.1, and the same line exists in
	 * 6.4 and 6.8.
	 */
	public static function async_action_name( string $test_id ): string {
		return 'health-check-' . preg_replace( '/_/', '-', $test_id, 1 );
	}

	/** AJAX wrapper for the async Site Health test. */
	public static function ajax_output_gating_site_health_test(): void {
		check_ajax_referer( 'health-check-site-status' );
		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error( [], 403 );
		}
		wp_send_json_success( self::output_gating_site_health_test() );
	}

	/**
	 * Record that something on the write path failed.
	 *
	 * NEVER THROWS AND NEVER FAILS THE CALLER. It is called from inside
	 * Consent::record(), on the path whose reliability it exists to measure;
	 * telemetry that can break the thing it measures is worse than none.
	 */
	public static function note( string $kind ): void {
		try {
			$record = get_option( self::RECORD_OPTION );
			$record = is_array( $record ) ? $record : [];

			$counts                 = isset( $record['counts'] ) && is_array( $record['counts'] ) ? $record['counts'] : [];
			$counts[ $kind ]        = (int) ( $counts[ $kind ] ?? 0 ) + 1;
			$record['counts']       = $counts;
			$record['last_kind']    = $kind;
			$record['last_seen_at'] = time();

			update_option( self::RECORD_OPTION, $record, false );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- see the docblock: this must never surface to the consent write it is measuring.
			return;
		}
	}

	/**
	 * The interrupting condition, or null.
	 *
	 * Order matters: a write that failed is a harder fact than a collapsed
	 * address space, so it is reported first when both hold.
	 *
	 * @return array{kind: string, ...}|null
	 */
	public static function problem(): ?array {
		$record = get_option( self::RECORD_OPTION );
		$record = is_array( $record ) ? $record : [];

		$seen = (int) ( $record['last_seen_at'] ?? 0 );
		$age  = time() - $seen;

		// Age out at read time — see the class docblock on why this is not a
		// delete-on-success.
		if ( $seen > 0 && $age <= self::RECORD_TTL ) {
			$failed = (int) ( $record['counts']['write_failed'] ?? 0 );
			if ( $failed > 0 ) {
				return [
					'kind'  => 'write_failed',
					'count' => $failed,
					'since' => $seen,
				];
			}
		}

		$collapsed = self::collapsed_ip();
		if ( $collapsed ) {
			return $collapsed;
		}

		return null;
	}

	/**
	 * Is every row in the log carrying the same ip_hash while plainly coming
	 * from different browsers?
	 *
	 * That is what a CDN in front of a site with trust_proxy off produces:
	 * REMOTE_ADDR is the edge node, so the per-visitor discriminating value in
	 * every consent record becomes a constant, and the whole site shares one
	 * rate-limit bucket. Nothing errors. The operator's evidence log is full
	 * of rows that cannot be told apart.
	 *
	 * The user-agent floor is what makes this unforgeable: one flooder can
	 * fill the table with a single ip_hash, but not with many distinct
	 * ua_hashes at the same time.
	 */
	protected static function collapsed_ip(): ?array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}

		// CACHED, and the caching is not optional. problem() is called from
		// render_notice(), which is hooked to admin_notices — so it runs on
		// EVERY wp-admin page load. The query below is two COUNT(DISTINCT)
		// aggregates over 30 days of the consent log; the created_at index
		// narrows the range but the distinct counts still read every row in
		// it, which on a busy site with 24-month retention is tens of
		// thousands. Three scans per admin page view is how a privacy plugin
		// earns a reputation for making wp-admin slow, and gets deactivated.
		//
		// A 12-hour window is right because the condition is a persistent
		// CONFIGURATION fault — a CDN in front with trust_proxy off — not an
		// event. It does not need to be noticed within minutes, and it will
		// not resolve on its own between page loads.
		//
		// The NEGATIVE result is cached too, as a sentinel rather than as
		// `false`: a healthy site is the common case, and caching only the
		// positive would leave exactly those sites re-running the scan on
		// every page load, which is the case this exists to protect.
		$cached = get_transient( self::COLLAPSE_CACHE );
		if ( 'none' === $cached ) {
			return null;
		}
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$table = $wpdb->prefix . Consent::LOG_TABLE;
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS rows_total, COUNT(DISTINCT ip_hash) AS ips, COUNT(DISTINCT ua_hash) AS agents FROM %i WHERE created_at > (UTC_TIMESTAMP() - INTERVAL %d DAY)',
				$table,
				30
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			// Deliberately NOT cached: a failed query is not evidence of
			// health, and caching it would suppress the check for 12 hours on
			// the strength of an error.
			return null;
		}

		$rows_total = (int) ( $row['rows_total'] ?? 0 );
		$ips        = (int) ( $row['ips'] ?? 0 );
		$agents     = (int) ( $row['agents'] ?? 0 );

		$collapsed = ( $rows_total >= self::COLLAPSE_MIN_ROWS )
			&& ( 1 === $ips )
			&& ( $agents > self::COLLAPSE_MIN_AGENTS );

		if ( ! $collapsed ) {
			set_transient( self::COLLAPSE_CACHE, 'none', self::COLLAPSE_CACHE_TTL );
			return null;
		}

		$result = [
			'kind'   => 'collapsed_ip',
			'rows'   => $rows_total,
			'agents' => $agents,
		];
		set_transient( self::COLLAPSE_CACHE, $result, self::COLLAPSE_CACHE_TTL );
		return $result;
	}

	/**
	 * ONE source of copy for all three read surfaces.
	 *
	 * The Cloud side shipped two independent verdict-label maps and they
	 * drifted, so a legal artifact kept an older claim than the dashboard.
	 * Both surfaces — the admin notice and the Site Health row — render from here.
	 *
	 * @return array{title: string, body: string, severity: string}
	 */
	public static function describe( array $problem ): array {
		$kind = (string) ( $problem['kind'] ?? '' );

		if ( 'write_failed' === $kind ) {
			$count = max( 1, (int) ( $problem['count'] ?? 0 ) );
			$since = (int) ( $problem['since'] ?? 0 );

			// WHY THE DATE IS HERE, AND WHY THE TITLE IS PAST TENSE.
			//
			// This surface used to state a bare count. problem() has always
			// computed `since` and passed it in; describe() simply never read
			// it — so a single failure from weeks ago was indistinguishable
			// from an outage in progress, and the title asserted in the
			// PRESENT TENSE that records "are not being saved", which the
			// stored record cannot support. It observes failures; it never
			// observes successes, so it cannot know the present state.
			//
			// This is not hypothetical. On 2026-09-24 the notice on
			// walfab.net was escalated as a live incident and took four
			// rounds of production measurement to explain: the one failed
			// write had happened on 8 September, under the PREVIOUS plugin
			// version, with 1,224 successful writes on either side of it. The
			// count alone cannot carry that. The date can, and it was sitting
			// in the record the whole time.
			//
			// SEVERITY IS DELIBERATELY NOT DOWNGRADED BY AGE. Calling an old
			// failure less urgent is exactly the claim this class has no
			// evidence for — successes are never counted here (see the class
			// docblock), so "probably fine now" is unsupported. The date lets
			// the operator judge; the code does not judge for them.
			$when = $since > 0
				? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $since )
				: '';

			if ( '' !== $when ) {
				$headline = sprintf(
					/* translators: 1: number of failed consent writes. 2: date and time of the most recent failure. */
					_n(
						'%1$d attempt to write a consent record failed, on %2$s.',
						'%1$d attempts to write a consent record failed, most recently on %2$s.',
						$count,
						'consentinel-cookie-consent'
					),
					$count,
					$when
				);
			} else {
				// A record with no usable timestamp says nothing about WHEN.
				// Printing the epoch would fabricate a date on a surface the
				// operator reads as evidence, which is worse than omitting
				// one — the same rule that keeps a NULL gpc_signal from
				// rendering as a false.
				$headline = sprintf(
					/* translators: %d: number of failed consent writes. */
					_n(
						'%d attempt to write a consent record failed.',
						'%d attempts to write a consent record failed.',
						$count,
						'consentinel-cookie-consent'
					),
					$count
				);
			}

			$detail = $count > 1
				? __( 'Visitors saw the banner work normally, but their choice was not stored. One visitor can produce several attempts, because the banner retries a failed save — so this is a count of attempts, not of people. Check that the consent log table exists and that the database user can write to it.', 'consentinel-cookie-consent' )
				: __( 'The visitor saw the banner work normally, but their choice was not stored. Check that the consent log table exists and that the database user can write to it.', 'consentinel-cookie-consent' );

			return [
				'title'    => _n(
					'A consent record could not be saved.',
					'Consent records could not be saved.',
					$count,
					'consentinel-cookie-consent'
				),
				'body'     => $headline . ' ' . $detail,
				'severity' => 'error',
			];
		}

		if ( 'collapsed_ip' === $kind ) {
			return [
				'title'    => __( 'Every consent record is being stored against the same address.', 'consentinel-cookie-consent' ),
				'body'     => __( 'Consent records from many different browsers all carry an identical visitor hash, which is what happens when a CDN or reverse proxy sits in front of this site and Consentinel is reading the edge server\'s address instead of the visitor\'s. Records are still being written, but they cannot be told apart from one another, and every visitor shares one rate limit. Turn on "Site is behind a proxy or CDN" in Consentinel settings to fix it.', 'consentinel-cookie-consent' ),
				'severity' => 'warning',
			];
		}

		return [
			'title'    => __( 'Consent recording needs attention.', 'consentinel-cookie-consent' ),
			'body'     => __( 'Consentinel found a problem with the consent log.', 'consentinel-cookie-consent' ),
			'severity' => 'warning',
		];
	}

	/**
	 * The notice as plain-text data, or null exactly when render_notice()
	 * prints nothing (no capability, no problem, or dismissed for this version).
	 * Strings are translated but NOT escaped; escaping happens once, at the echo.
	 *
	 * @return array{id:string,tone:string,title:string,body:string,actions:array}|null
	 */
	public static function notice( ?string $base_url = null ): ?array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		$problem = self::problem();
		if ( ! $problem ) {
			return null;
		}

		if ( get_option( self::DISMISSED_OPTION ) === CONSENTINEL_VERSION ) {
			return null;
		}

		$copy    = self::describe( $problem );
		// A plain URL, not wp_nonce_url(): That returns it HTML-escaped
		// (&amp;), which the admin app would use literally as the link, so
		// the dismissal and its nonce arrived as `amp;…` and nothing was
		// dismissed. Every printed copy is escaped where it is printed.
		$dismiss = add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'consentinel_dismiss_consent_health' ),
			null === $base_url ? add_query_arg( 'consentinel_dismiss_consent_health', '1' ) : add_query_arg( 'consentinel_dismiss_consent_health', '1', $base_url )
		);

		return [
			'id'      => 'consent_health',
			'tone'    => 'error' === $copy['severity'] ? 'error' : 'warning',
			'title'   => $copy['title'],
			'body'    => $copy['body'],
			'actions' => [
				[
					'label'  => __( 'Dismiss until the next update', 'consentinel-cookie-consent' ),
					'url'    => $dismiss,
					'method' => 'get',
					'fields' => [],
				],
			],
		];
	}

	public static function render_notice(): void {
		$notice = self::notice();
		if ( null === $notice ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s"><p><strong>%2$s</strong> %3$s</p><p><a href="%4$s">%5$s</a></p></div>',
			esc_attr( $notice['tone'] ),
			esc_html( $notice['title'] ),
			esc_html( $notice['body'] ),
			esc_url( $notice['actions'][0]['url'] ),
			esc_html( $notice['actions'][0]['label'] )
		);
	}

	public static function maybe_handle_dismiss(): void {
		if ( ! isset( $_GET['consentinel_dismiss_consent_health'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked on the next line, once we know this request is the dismissal.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'consentinel_dismiss_consent_health' );
		update_option( self::DISMISSED_OPTION, CONSENTINEL_VERSION, false );
	}

	public static function register_site_health_test( $tests ): array {
		$tests = is_array( $tests ) ? $tests : [];

		$tests['direct']['consentinel_consent_health'] = [
			'label' => __( 'Consentinel consent recording', 'consentinel-cookie-consent' ),
			'test'  => [ __CLASS__, 'site_health_test' ],
		];

		// ASYNC, unlike the one above, because it makes an HTTP request to this
		// site. A direct test runs inside the Site Health page load, so a slow
		// or hanging home page would stall the whole screen.
		//
		// `async_direct_test` is REQUIRED, not optional garnish. The weekly
		// wp_site_health_scheduled_check posts to admin-ajax.php with
		// `'action' => $test['test']` — the BARE id, with no `health-check-`
		// prefix at all (class-wp-site-health.php:3423) — so the cron path can
		// never reach an AJAX handler under any name. It checks
		// async_direct_test FIRST (:3401) and calls it in-process instead,
		// which is why every core async test supplies one. Without it the cron
		// records "A test is unavailable" every week, permanently, in the
		// Dashboard Site Health widget with no row on the screen to explain it.
		$tests['async'][ self::OUTPUT_GATING_TEST ] = [
			'label'             => __( 'Consentinel server-side tag gating', 'consentinel-cookie-consent' ),
			'test'              => self::OUTPUT_GATING_TEST,
			'has_rest'          => false,
			'async_direct_test' => [ __CLASS__, 'output_gating_site_health_test' ],
		];

		return $tests;
	}

	/**
	 * @return array Site Health result array.
	 */
	public static function site_health_test(): array {
		$problem = self::problem();
		$badge   = [
			'label' => __( 'Privacy', 'consentinel-cookie-consent' ),
			'color' => 'blue',
		];

		if ( ! $problem ) {
			// NOT "consent decisions are being recorded". This check observes
			// FAILURES; seeing none is not the same as seeing successes, and on
			// a bridged site it observes nothing at all — Cloud's bundle posts
			// to Cloud and Consent::record() is never reached, so a green row
			// here would keep asserting local health on a day Cloud's API was
			// down. The label states what was actually observed.
			//
			// Same treatment Export::scan() already gives the paused live check
			// (class-export.php: live_check_paused): name the pause, do not let
			// a frozen surface read as a current measurement.
			$bridged = class_exists( '\\Consentinel\\Bridge' ) && Bridge::frontend_locked();

			return [
				'label'       => __( 'No failed consent writes recorded', 'consentinel-cookie-consent' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html(
					$bridged
						? __( 'Consentinel has not recorded a failed consent write. This site is connected to Consentinel Cloud, which records consent itself — so this check covers only the local consent log, which is expected to stay empty while connected. Whether visitors\' consent is being recorded is shown in Consentinel Cloud, not here.', 'consentinel-cookie-consent' )
						// NOT "and consent records are distinguishable from one
						// another". collapsed_ip() returns null from THREE
						// states, and only one of them is a measurement:
						// the address check ran and found variety; there were
						// too few rows to look at all (under COLLAPSE_MIN_ROWS);
						// or its query FAILED. Asserting distinguishability
						// covers all three, so a brand-new site with nine
						// records and a site whose query errored both get told
						// their records are distinguishable — which nothing
						// established. Absent must not become false.
						: __( 'Consentinel has not recorded a failed consent write. This only sees requests that reach Consentinel: a firewall or security plugin rejecting the consent endpoint before Consentinel runs would not appear here, and a site with very few records yet has not been checked for whether every record carries the same visitor address.', 'consentinel-cookie-consent' )
				) . '</p>',
				'test'        => 'consentinel_consent_health',
			];
		}

		$copy = self::describe( $problem );

		return [
			'label'       => $copy['title'],
			'status'      => 'error' === $copy['severity'] ? 'critical' : 'recommended',
			'badge'       => $badge,
			'description' => '<p>' . esc_html( $copy['body'] ) . '</p>',
			'test'        => 'consentinel_consent_health',
		];
	}

	/**
	 * Site Health: did the output-buffer rewrite reach a real response?
	 *
	 * WHY THIS EXISTS. Output-buffer gating is the only mechanism that can gate
	 * a tag a plugin echoes straight into wp_head — Beehive's gtag loader is
	 * the live example, and `script_loader_tag` structurally cannot see it.
	 * `ob_start` runs at `template_redirect` priority 0, and Hummingbird was
	 * MEASURED storing post-rewrite HTML on bizproweb.net, cold and cached.
	 *
	 * That is ONE cache stack, and the caveat must not be generalised from it.
	 * A cache capturing output earlier in the request, or a server-level cache
	 * populated while the setting was off, still serves UNGATED html. Nothing
	 * detected that. This does.
	 *
	 * THE CLAIM THIS ROW MAY AND MAY NOT MAKE. A verified marker proves the
	 * rewrite reached the response WE fetched from the home page — fetched the
	 * way a visitor fetches it, with no cache-busting parameter, so a cache
	 * serving pre-rewrite html shows up as a miss rather than being stepped
	 * around. It does NOT prove every page is gated, that the cache will not
	 * later serve a different copy, or that any particular tracker is blocked.
	 * And a cache that bypasses for cookieless or loopback requests can still
	 * hand us a fresh render, so this is evidence about one response and not a
	 * guarantee about every visitor. The copy says exactly that.
	 *
	 * @return array Site Health result array.
	 */
	public static function output_gating_site_health_test(): array {
		$badge = [
			'label' => __( 'Privacy', 'consentinel-cookie-consent' ),
			'color' => 'blue',
		];
		$status = Frontend::ob_marker_status();

		if ( 'off' === $status ) {
			return [
				'label'       => __( 'Server-side tag gating is off', 'consentinel-cookie-consent' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Output-buffer gating is turned off, which is the default. Scripts added with wp_enqueue_script are still gated; tags a plugin prints directly into the page header are not. Nothing is broken — this row simply has nothing to verify.', 'consentinel-cookie-consent' ) . '</p>',
				'test'        => self::OUTPUT_GATING_TEST,
			];
		}

		if ( 'blocking-off' === $status ) {
			// Distinct from BOTH 'off' and 'not-in-cache'. Naming a cache as the
			// cause here would send the operator to purge caches forever for a
			// condition a cache cannot produce.
			return [
				'label'       => __( 'Server-side tag gating cannot run while blocking is off', 'consentinel-cookie-consent' ),
				'status'      => 'recommended',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Output-buffer gating is switched on, but tracker blocking is switched off — so nothing is gated and this check has nothing to verify. Turn on blocking if you want tags printed directly into the page header to be gated. This is not a caching problem and clearing caches will not change it.', 'consentinel-cookie-consent' ) . '</p>',
				'test'        => self::OUTPUT_GATING_TEST,
			];
		}

		if ( 'verified' === $status ) {
			return [
				'label'       => __( 'Server-side tag gating reached the page we checked', 'consentinel-cookie-consent' ),
				'status'      => 'good',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Consentinel fetched this site\'s home page the way a visitor would and found its own marker, so what was served had passed through the rewrite. This covers the one response we fetched: it does not prove every page is gated, nor that a cache will not later serve a different copy. A cache that skips caching for requests like ours can also hand us a freshly built page, so treat this as evidence rather than a guarantee.', 'consentinel-cookie-consent' ) . '</p>',
				'test'        => self::OUTPUT_GATING_TEST,
			];
		}

		if ( 'unknown' === $status ) {
			// NOT a pass and NOT a failure. Reporting either would be a claim
			// about something we could not look at.
			return [
				'label'       => __( 'Could not check server-side tag gating', 'consentinel-cookie-consent' ),
				'status'      => 'recommended',
				'badge'       => $badge,
				'description' => '<p>' . esc_html__( 'Consentinel could not fetch this site\'s home page to check, so this is neither a pass nor a failure. A firewall, a password-protected site, or a host that blocks a site from requesting itself will all produce this.', 'consentinel-cookie-consent' ) . '</p>',
				'test'        => self::OUTPUT_GATING_TEST,
			];
		}

		return [
			'label'       => __( 'Server-side tag gating is not reaching visitors', 'consentinel-cookie-consent' ),
			'status'      => 'critical',
			'badge'       => $badge,
			'description' => '<p>' . esc_html__( 'Output-buffer gating is turned on, but a fetch of this site\'s home page came back without Consentinel\'s marker — so what is being served did not pass through the rewrite, and tags printed directly into the page header are not being gated for the visitors receiving that copy. The usual cause is a page cache that captured the page before Consentinel runs, or one populated while this setting was off; clearing the site and CDN caches is the usual fix. It can also be an HTML minifier stripping comments from the finished page, in which case gating is working and only this check is blind — if purging caches does not clear this, check for a minifier before assuming the worst.', 'consentinel-cookie-consent' ) . '</p>',
			'test'        => self::OUTPUT_GATING_TEST,
		];
	}
}
