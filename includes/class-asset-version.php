<?php
namespace Consentinel;

// Immediately after the namespace, matching every other file in includes/, and
// NOT after the docblock below. wordpress.org's Plugin Check scans only the head
// of a file for this guard: with the docblock first it sat at line 54 and the
// check reported it missing outright (severity 6, ERROR), even though it was
// present and functioning. Every other include has it at line 4 and passes.
// Do not move it back down.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asset staleness detection.
 *
 * WHY THIS FILE EXISTS
 *
 * Consentinel's front-end assets can go stale in a visitor's browser or on a
 * CDN while the copy on disk is perfectly current. When that happens the
 * visitor runs old JavaScript against freshly-rendered HTML, and because the
 * two halves disagree about a contract rather than erroring, NOTHING reports
 * it: no console error, no failed request, no PHP warning.
 *
 * This is not theoretical. Two production sites served a pre-0.2.58 banner.js
 * for weeks — Cloudflare `max-age` of 30 days on one and a full YEAR on the
 * other — because a performance plugin stripped `?ver=` from every static
 * asset URL site-wide, freezing the cache key permanently. Their HTML rendered
 * the banner's × as data-cg-action="dismiss" while the cached JS predated the
 * `dismiss` branch, so the click matched no branch and fell through in
 * silence. The × simply did nothing, and it had been that way for weeks.
 *
 * Frontend::asset_ref() is the fix: a version-stamped path cannot be stripped.
 * This class is the GUARD — it catches the cases the fix cannot cover.
 *
 * THREE CONDITIONS, DELIBERATELY DISTINCT. They have different causes and
 * different remedies, so collapsing them into one "something is wrong" would
 * throw away the diagnosis:
 *
 *   unstaged — the release build never staged version-stamped copies, so
 *              assets are served at their plain path with `?ver=`. Detected
 *              server-side with a file_exists(); always accurate. This is the
 *              only condition under which the original bug can still occur.
 *
 *   stale    — staged copies exist but are OLDER than the source files, so
 *              enqueue() is serving a stale staged copy. Detected server-side
 *              by mtime. This hazard is created BY the staging mechanism and
 *              would otherwise be a new silent failure of exactly the kind
 *              being fixed.
 *
 *   mismatch — a visitor's browser reported running a banner.js whose version
 *              differs from the one PHP expects. Client-reported, because no
 *              server-side check can observe a CDN's cached copy.
 *
 * HONEST LIMIT, stated because it would otherwise be mistaken for coverage:
 * the `mismatch` report is emitted by banner.js, so a browser running a
 * banner.js from BEFORE this shipped will never send one. It protects against
 * future staleness; it cannot retroactively detect the incident that motivated
 * it. The `unstaged` check has no such limit — it is pure PHP.
 *
 * @package Consentinel
 */

class Asset_Version {

	/** Where a client-reported mismatch is recorded. */
	const REPORT_OPTION = 'consentinel_asset_version_report';

	/** Version for which the admin notice has been dismissed. */
	const DISMISSED_OPTION = 'consentinel_asset_version_dismissed';

	/**
	 * Site-wide throttle on accepting reports. Every report carries the same
	 * payload, so one per window is all the information there is — this bounds
	 * option writes regardless of traffic, and regardless of whether the
	 * client-side per-session guard is honoured.
	 */
	const REPORT_THROTTLE = 'consentinel_asset_version_seen';

	/**
	 * How long a mismatch report stays reportable without being seen again.
	 * 30 days, matching Consent_Health::RECORD_TTL. Reports are throttled to
	 * one per 15 minutes, so any site still serving a stale asset refreshes
	 * this long before it lapses.
	 */
	const REPORT_TTL = 2592000;

	/** Front-end assets whose staleness matters. */
	const TRACKED = [ 'assets/js/banner.js', 'assets/css/banner.css' ];

	public static function hooks(): void {
		add_action( 'admin_notices', [ __CLASS__, 'render_notice' ] );
		add_action( 'admin_init', [ __CLASS__, 'maybe_handle_dismiss' ] );
		add_filter( 'site_status_tests', [ __CLASS__, 'register_site_health_test' ] );
	}

	// ── REST: accept a mismatch report from banner.js ────────────────────────

	public static function register_routes(): void {
		register_rest_route(
			Consent::REST_NAMESPACE,
			'/asset-version',
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'receive_report' ],
				// Public and unauthenticated ON PURPOSE — see the class docblock
				// and wp-consentinel#9. The condition this route detects (a CDN or
				// browser serving a stale copy of a current file) is observable
				// ONLY from an anonymous visitor's browser, so no permission check
				// can gate it without breaking the feature. What bounds the input
				// is the args layer below, not authentication.
				'permission_callback' => '__return_true',
				'args'                => [
					'loaded' => [
						'type'              => 'string',
						'required'          => true,
						// Rejecting here returns WordPress's standard
						// rest_invalid_param 400 BEFORE receive_report() runs, so
						// the route registration itself — read by a reviewer, not
						// traced into the callback — demonstrates the input is
						// bounded to a version-shaped string.
						'validate_callback' => [ __CLASS__, 'validate_reported_version' ],
						'sanitize_callback' => [ __CLASS__, 'sanitize_version' ],
					],
				],
			]
		);
	}

	/**
	 * REST args validate_callback for the reported version.
	 *
	 * Reuses sanitize_version() rather than restating its rules — two copies of
	 * a validation rule drift, and the drift is silent. is_string() is checked
	 * first and explicitly: `?loaded[]=x` makes the REST param an array, and
	 * this plugin has already shipped one array-injection warning bug from
	 * exactly that shape (casting an array to string in the query-string case,
	 * wp-consentinel 0.2.72-era). sanitize_version()'s own `(string)`-typed
	 * parameter would coerce an array with a warning rather than reject it, so
	 * the type check has to happen here, before that call.
	 *
	 * @param mixed $value Raw request param.
	 * @return bool
	 */
	public static function validate_reported_version( $value ): bool {
		return is_string( $value ) && '' !== self::sanitize_version( $value );
	}

	/**
	 * Record that a visitor's browser is running an unexpected banner.js.
	 *
	 * The endpoint is public — visitors are anonymous — so the reported value
	 * is UNTRUSTED CLIENT INPUT and is treated as such. It is validated to a
	 * bounded shape before it can reach the database, mirroring how the Cloud
	 * side validates the plugin version header a customer's site chooses.
	 * Without that, a scary admin notice would be a free-form injection point
	 * for anyone who can POST.
	 *
	 * Always returns 200 with a body naming what happened. Diagnostics must not
	 * teach a probe anything useful, and must never look like a site error.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function receive_report( \WP_REST_Request $req ) {
		// Same-origin only. Reuses Consent's check rather than restating it:
		// two copies of a security check drift, and the drift is silent.
		if ( ! Consent::origin_matches() ) {
			return new \WP_Error( 'consentinel_bad_origin', __( 'Invalid origin', 'consentinel-cookie-consent' ), [ 'status' => 403 ] );
		}

		// KNOWN, DOCUMENTED, NOT FIXED — the throttle is also a SUPPRESSION
		// vector, and that is the sharper half of wp-consentinel#9.
		//
		// This gate runs before the version comparison, and the transient is
		// SET only on the mismatch branch below. So once any mismatch is
		// accepted — genuine or forged — every report for the next 15 minutes
		// is discarded as 'throttled'. Anyone re-POSTing a bogus version on a
		// timer therefore does two things at once: pins their own false value
		// in the stored report, and starves the genuine reports that would
		// have replaced it.
		//
		// Left as-is deliberately. The throttle exists to stop a busy site
		// writing an option on every page view, and every fix considered
		// (per-reporter keys, a counter, corroboration thresholds) adds
		// IP-derived state to a privacy plugin for asset diagnostics — a cost
		// this does not earn. The copy in describe() is written so a pinned
		// false value misleads as little as possible, which is a mitigation
		// and not a closure.
		if ( get_transient( self::REPORT_THROTTLE ) ) {
			return new \WP_REST_Response( [ 'status' => 'throttled' ], 200 );
		}

		// Belt over the args-layer braces in register_routes(), not redundant
		// with them: this line is what keeps receive_report() correct for any
		// caller that reaches it outside REST dispatch (a future admin-ajax
		// shim, a direct unit-test call), where validate_callback never runs.
		$loaded   = self::sanitize_version( (string) $req->get_param( 'loaded' ) );
		$expected = CONSENTINEL_VERSION;

		// Unreachable via REST now that 'loaded' has a validate_callback — a
		// garbage value is refused with a standard 400 rest_invalid_param
		// before this method is even called. Left in as defense for direct
		// callers, same reasoning as the sanitize_version() call above it.
		if ( '' === $loaded ) {
			return new \WP_REST_Response( [ 'status' => 'ignored' ], 200 );
		}

		// PLAUSIBILITY, not just shape — and this is what bounds an anonymous
		// caller to reporting something that could actually be true.
		//
		// sanitize_version() only asserts the SHAPE of a version string, so
		// `9999.9999` and `0.0.0.1` pass it as readily as `0.2.79`. But a
		// genuine report can only ever name a version whose staged asset
		// directory still resolves: a cached page requests
		// `assets/js/<version>/banner.js`, and if that 404s then banner.js
		// never loads and therefore never reports anything at all. Versions
		// outside the compat window are exactly that case — verified live, an
		// out-of-window path returns 404 while the in-window ones return 200.
		//
		// So a reported version with no staged copy on disk is provably not a
		// real browser's, and refusing it costs one stat() and no per-reporter
		// state. What remains available to an anonymous caller is a report
		// naming one of the few genuinely staged predecessors — which is
		// indistinguishable from a true report, because it may well BE one, and
		// surfacing exactly that is what this endpoint is for.
		//
		// 200 `ignored`, never 4xx: the route's contract is that a probe learns
		// nothing from the status. Note this leaks nothing anyway — which
		// versions are staged is already public, since the asset paths
		// themselves answer 200 or 404 to anyone who asks.
		$staged = Frontend::staged_path( 'assets/js/banner.js', $loaded );
		if ( '' === $staged || ! file_exists( CONSENTINEL_DIR . $staged ) ) {
			return new \WP_REST_Response( [ 'status' => 'ignored' ], 200 );
		}

		// Agreement is not a mismatch, and it is NOT proof that the condition
		// has cleared either. This branch used to delete the stored report,
		// which had two failure modes:
		//
		//   · Anyone could silence the alarm. The route is anonymous and
		//     origin_matches() passes plain curl (it returns true when Origin
		//     AND Referer are both absent), so one POST claiming the current
		//     version erased a real mismatch. The throttle above does not
		//     protect it — the throttle is only SET on the mismatch branch and
		//     expires in 15 minutes.
		//   · No attacker needed. Under PARTIAL cache staleness — some edge
		//     nodes or browsers holding an old asset while others hold the
		//     current one, which is the normal shape of this failure rather
		//     than an edge case — the current-asset visitors' honest reports
		//     continuously erased the stale-asset visitors' honest ones. The
		//     notice appeared and vanished, and settled on hidden in exactly
		//     the mixed case that most needs it.
		//
		// The report now ages out at READ time instead (see problem()): same
		// self-heal, and no write a stranger can trigger ON THIS BRANCH.
		// Consent_Health follows the same rule and says so.
		//
		// SCOPE THAT CLAIM PRECISELY, because the mismatch branch below is a
		// different story: it DOES update_option() on an anonymous request, so
		// a stranger can still MANUFACTURE an alarm (bounded to a version-
		// shaped string, throttled to one write per 15 minutes site-wide, and
		// self-healing after REPORT_TTL). That is the mirror image of the
		// defect fixed here and is in tension with this project's rule that
		// only a condition an unauthenticated third party CANNOT manufacture
		// may raise an alarm.
		//
		// It is accepted rather than solved, and the reason is structural: the
		// staleness this class exists to catch is a CDN or browser serving an
		// old copy of a current file, which no server-side check can observe.
		// The signal has to come from the client. A nonce cannot authenticate
		// it either — that is precisely the 0.2.74 defect, where a credential
		// baked into cached HTML outlived its own validity window.
		if ( $loaded === $expected ) {
			return new \WP_REST_Response( [ 'status' => 'current' ], 200 );
		}

		set_transient( self::REPORT_THROTTLE, 1, 15 * MINUTE_IN_SECONDS );

		update_option(
			self::REPORT_OPTION,
			[
				'loaded'   => $loaded,
				'expected' => $expected,
				'at'       => time(),
			],
			false
		);

		return new \WP_REST_Response( [ 'status' => 'recorded' ], 200 );
	}

	/**
	 * Bound an untrusted version string to a plausible plugin version.
	 *
	 * Deliberately strict: two to four dot-separated numeric parts, nothing
	 * else, 24 characters maximum. Returns '' for anything else rather than
	 * attempting to salvage it — a partially-cleaned value rendered in an
	 * admin notice is exactly the outcome to avoid, and a value we cannot
	 * parse tells us nothing worth storing anyway.
	 *
	 * @param string $raw Untrusted value.
	 * @return string Validated version, or '' when unusable.
	 */
	public static function sanitize_version( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > 24 ) {
			return '';
		}
		if ( ! preg_match( '/^[0-9]{1,4}(\.[0-9]{1,4}){1,3}$/', $raw ) ) {
			return '';
		}
		return $raw;
	}

	// ── Server-side staging state ───────────────────────────────────────────

	/**
	 * Whether the release build staged current version-stamped assets.
	 *
	 * @param string|null $version Version to check; defaults to the running one.
	 * @param string|null $dir     Filesystem base; defaults to CONSENTINEL_DIR.
	 * @return array{state:string,assets:array<int,string>} One of `ok`,
	 *         `unstaged`, `stale`, with the offending relative paths.
	 */
	public static function staged_state( ?string $version = null, ?string $dir = null ): array {
		$version = $version ?? CONSENTINEL_VERSION;
		$dir     = $dir ?? CONSENTINEL_DIR;

		$missing = [];
		$stale   = [];

		foreach ( self::TRACKED as $relative ) {
			$staged = Frontend::staged_path( $relative, $version );
			if ( '' === $staged || ! file_exists( $dir . $staged ) ) {
				$missing[] = $relative;
				continue;
			}
			// The staged copy is what visitors receive, so a staged copy older
			// than its source means enqueue() is serving stale bytes — the same
			// class of failure as a stale CDN copy, introduced by the staging
			// mechanism itself. Caught here so it cannot ship unnoticed.
			$source_mtime = @filemtime( $dir . $relative );   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing source is not this check's concern; it degrades to "not stale".
			$staged_mtime = @filemtime( $dir . $staged );     // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- same.
			if ( $source_mtime && $staged_mtime && $source_mtime > $staged_mtime ) {
				$stale[] = $relative;
			}
		}

		// Stale outranks unstaged: a wrong file being served is worse than a
		// correct file served at a cacheable URL.
		if ( $stale ) {
			return [
				'state'  => 'stale',
				'assets' => $stale,
			];
		}
		if ( $missing ) {
			return [
				'state'  => 'unstaged',
				'assets' => $missing,
			];
		}
		return [
			'state'  => 'ok',
			'assets' => [],
		];
	}

	/**
	 * The single problem worth reporting right now, or null when there is none.
	 *
	 * Composed from two halves that differ in PROVENANCE, and the split is the
	 * point — see client_report_problem() and staged_problem(). Site Health
	 * calls this and surfaces either; the admin notice deliberately calls only
	 * staged_problem().
	 *
	 * @return array{kind:string,loaded?:string,expected:string,assets?:array<int,string>}|null
	 */
	public static function problem(): ?array {
		return self::client_report_problem() ?? self::staged_problem();
	}

	/**
	 * The half of problem() that comes from an ANONYMOUS CLIENT.
	 *
	 * Split out so render_notice() can decline it while Site Health keeps it.
	 * `/asset-version` is public and unauthenticated by necessity — the
	 * staleness it detects (a CDN or browser serving an old copy of a file that
	 * is current on disk) is observable only from a visitor's own browser, so
	 * no server-side check and no credential can gate it; see receive_report().
	 *
	 * The consequence is that anyone with curl can raise this condition at
	 * will. That is why it no longer reaches `admin_notices`: an intrusive,
	 * error-severity dashboard interruption is not something a stranger should
	 * be able to trigger. Site Health is the right home — it is behind
	 * `view_site_health_checks`, it is a place an operator goes to look rather
	 * than one they are interrupted by, and the finding stays durable there.
	 *
	 * @return array{kind:string,loaded:string,expected:string,at:int}|null
	 */
	public static function client_report_problem(): ?array {
		$report = get_option( self::REPORT_OPTION );

		// A report is only meaningful against the release it was made about.
		// After an upgrade the stored `expected` no longer matches, so the
		// report describes a version nobody is running: discard it rather than
		// showing a notice about the past.
		// Ageing replaces the delete-on-success that used to live in
		// receive_report(). A mismatch is a CONDITION, not an event: every
		// visitor still running a stale asset refreshes `at`, so silence for
		// this long means caches have turned over. The window is deliberately
		// generous — a lingering notice is an annoyance, while one that
		// disappears while visitors run a broken banner is the defect this
		// whole class exists to catch.
		$fresh = is_array( $report )
			&& isset( $report['at'] )
			&& ( time() - (int) $report['at'] ) <= self::REPORT_TTL;

		if (
			$fresh
			&& isset( $report['loaded'], $report['expected'] )
			&& CONSENTINEL_VERSION === $report['expected']
		) {
			return [
				'kind'     => 'mismatch',
				'loaded'   => (string) $report['loaded'],
				'expected' => (string) $report['expected'],
				// Passed through so the copy can DATE the report. It is
				// diagnostic context and nothing more: `at` advances under a
				// genuine partial-staleness condition AND under anyone
				// re-POSTing on a timer, so it separates a drive-by curl from
				// everything else and must never be described as a way to tell
				// a real report from a forged one.
				'at'       => (int) $report['at'],
			];
		}

		return null;
	}

	/**
	 * The half of problem() the plugin concluded FOR ITSELF, from this server.
	 *
	 * Pure PHP against the filesystem: no request input reaches it and no
	 * third party can provoke it. That is what makes it eligible for an admin
	 * notice under the plugin's own rule — only a condition our own code
	 * concluded, which an unauthenticated stranger cannot manufacture, may
	 * interrupt an operator.
	 *
	 * @return array{kind:string,expected:string,assets:array<int,string>}|null
	 */
	public static function staged_problem(): ?array {
		$staged = self::staged_state();
		if ( 'stale' === $staged['state'] ) {
			return [
				'kind'     => 'stale',
				'expected' => CONSENTINEL_VERSION,
				'assets'   => $staged['assets'],
			];
		}
		if ( 'unstaged' === $staged['state'] ) {
			// A symlinked development checkout is legitimately unstaged, and
			// nagging about it every admin page load trains operators to ignore
			// the notice that matters. Production is where a frozen cache key
			// actually costs something.
			if ( 'production' !== self::environment() ) {
				return null;
			}
			return [
				'kind'     => 'unstaged',
				'expected' => CONSENTINEL_VERSION,
				'assets'   => $staged['assets'],
			];
		}

		return null;
	}

	/** wp_get_environment_type() landed in WP 5.5; this plugin supports 6.8+. */
	protected static function environment(): string {
		return function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
	}

	// ── Admin notice ────────────────────────────────────────────────────────

	/**
	 * Human-readable notice text for a problem.
	 *
	 * Separate from rendering so tests can pin the copy without a WP_Screen,
	 * and so the Site Health row and the notice cannot describe the same
	 * condition differently.
	 *
	 * @param array $problem As returned by problem().
	 * @return array{title:string,body:string,severity:string}
	 */
	public static function describe( array $problem ): array {
		$cache_advice = __( 'Purge your CDN and page cache. If a performance plugin removes query strings from static resources, that setting keeps the stale file alive indefinitely — it does not measurably improve load times, and it disables cache-busting for every plugin on this site.', 'consentinel-cookie-consent' );

		switch ( $problem['kind'] ) {
			case 'mismatch':
				// EVERY CLAUSE HERE DESCRIBES A REPORT OR A CONDITIONAL, never a
				// conclusion. The old title said "Visitors ARE running an
				// outdated Consentinel banner script" — a statement of fact
				// derived from a single POST to a public, unauthenticated
				// endpoint that anyone with curl can send (see receive_report()).
				//
				// Three things it deliberately does NOT say:
				//   · that visitors ARE running an old script — one report is
				//     not a fleet;
				//   · that the reported version is OLDER — sanitize_version()
				//     accepts up to four numeric parts and nothing in the
				//     mismatch branch establishes direction;
				//   · HOW MANY browsers reported — update_option() overwrites a
				//     single record, so there is no counter, and no wording can
				//     invent one.
				//
				// Severity stays `error`: severity encodes CONSEQUENCE, not
				// confidence. If the versions really do differ, banner controls
				// fail silently — that is serious whatever the report's
				// provenance. The uncertainty belongs in the sentence, not in
				// the status field, where every automated consumer reads it.
				$reported_at = isset( $problem['at'] ) ? (int) $problem['at'] : 0;
				$age_line    = $reported_at > 0
					? ' ' . sprintf(
						/* translators: %s: human-readable time difference, e.g. "3 hours". */
						__( 'Last reported %s ago.', 'consentinel-cookie-consent' ),
						human_time_diff( $reported_at, time() )
					)
					: '';
				// THE REPORTED VERSION IS NOT RENDERED, and its absence is the
				// point rather than an omission. `loaded` arrives from an
				// anonymous POST, so printing it lets a stranger choose text an
				// administrator reads. It is bounded to a numeric version shape
				// and escaped at output, so this was never an injection — but
				// "an unauthenticated client controls what the admin screen
				// says" is the shape WordPress.org's round-2 review objected to,
				// and it costs nothing to remove.
				//
				// Nothing diagnostic is lost that an operator can act on: the
				// remedy is to purge caches whatever version was reported, and
				// the value was never trustworthy enough to act on directly.
				// It is still STORED by receive_report(), so the record of what
				// was reported survives for anyone reading the option; it is
				// only never displayed. problem() still carries it through, so
				// this is a rendering decision and not a data change.
				return [
					'severity' => 'error',
					'title'    => __( 'A browser reported an unexpected Consentinel banner script.', 'consentinel-cookie-consent' ),
					'body'     => sprintf(
						/* translators: %s: the banner.js version this site serves. */
						__( 'This site serves banner.js version %s, and a browser reported running a different one. If the two genuinely differ, controls on the consent banner can silently stop working.', 'consentinel-cookie-consent' ),
						$problem['expected']
					) . $age_line . ' ' . __( 'This report comes from a public endpoint any client can post to, so treat it as a lead rather than a measurement.', 'consentinel-cookie-consent' ) . ' ' . $cache_advice,
				];

			case 'stale':
				// Singular and plural are written out rather than sharing one
				// string. Only one asset is affected about half the time in
				// practice, and "the copies staged … are older" reads as a bug
				// report about the notice when it names a single file. This was
				// caught by rendering it against a real install, not by any test:
				// the assertions check that the path and the remedy are NAMED,
				// which a grammatically wrong sentence satisfies perfectly.
				$stale_assets = (array) $problem['assets'];
				return [
					'severity' => 'error',
					'title'    => __( 'Consentinel is serving out-of-date staged assets.', 'consentinel-cookie-consent' ),
					'body'     => (
						1 === count( $stale_assets )
							? sprintf(
								/* translators: 1: version, 2: asset path. */
								__( 'The version-stamped copy staged for %1$s is older than its source file (%2$s), so visitors receive stale code.', 'consentinel-cookie-consent' ),
								$problem['expected'],
								$stale_assets[0]
							)
							: sprintf(
								/* translators: 1: version, 2: comma-separated asset paths. */
								__( 'The version-stamped copies staged for %1$s are older than their source files (%2$s), so visitors receive stale code.', 'consentinel-cookie-consent' ),
								$problem['expected'],
								implode( ', ', $stale_assets )
							)
					) . ' ' . __( 'Re-run dev/bin/stage-assets.php and rebuild the release.', 'consentinel-cookie-consent' ),
				];

			case 'unstaged':
			default:
				$unstaged_assets = (array) $problem['assets'];
				return [
					'severity' => 'warning',
					'title'    => __( 'Consentinel assets are not version-stamped.', 'consentinel-cookie-consent' ),
					'body'     => (
						1 === count( $unstaged_assets )
							? sprintf(
								/* translators: %s: asset path. */
								__( '%s is being served without a version in its path, so cache-busting depends on a ?ver= query string.', 'consentinel-cookie-consent' ),
								$unstaged_assets[0]
							)
							: sprintf(
								/* translators: %s: comma-separated asset paths. */
								__( '%s are being served without a version in their paths, so cache-busting depends on a ?ver= query string.', 'consentinel-cookie-consent' ),
								implode( ', ', $unstaged_assets )
							)
					) . ' ' . sprintf(
						/* translators: %s: version. */
						__( 'If anything on this site strips query strings from static resources, visitors can keep receiving an outdated banner script indefinitely. This build was packaged without staged copies for %s.', 'consentinel-cookie-consent' ),
						$problem['expected']
					),
				];
		}
	}

	/**
	 * The notice as plain-text data, or null exactly when render_notice() prints
	 * nothing. Strings are translated but NOT escaped.
	 *
	 * @return array{id:string,tone:string,title:string,body:string,actions:array}|null
	 */
	public static function notice( ?string $base_url = null ): ?array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		// staged_problem(), NOT problem(). A client-reported mismatch is raised
		// by an anonymous POST anyone can send, so it must not be able to put
		// an error-severity interruption on an operator's dashboard; it
		// surfaces in Site Health instead. See client_report_problem().
		//
		// CALLING THE HALF, NOT FILTERING THE WHOLE, IS THE LOAD-BEARING PART.
		// problem() returns the mismatch in PREFERENCE to a staged fault, so
		// `$p = problem(); if ( 'mismatch' === $p['kind'] ) return;` would let
		// a forged report MASK a real `stale`/`unstaged` condition — one POST
		// silencing the notice this class exists to raise. Asking for the
		// staged half directly cannot express that bug.
		$problem = self::staged_problem();
		if ( ! $problem ) {
			return null;
		}

		// Dismissal is per version: a new release re-raises the notice, because
		// whether the condition still holds is a fresh question after an
		// upgrade. Site Health keeps the durable record either way, so
		// dismissing hides the nag without hiding the finding.
		if ( get_option( self::DISMISSED_OPTION ) === CONSENTINEL_VERSION ) {
			return null;
		}

		$copy    = self::describe( $problem );
		// A plain URL, not wp_nonce_url(), which escapes it: See
		// Consent_Health::notice().
		$dismiss = add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'consentinel_dismiss_asset_version' ),
			null === $base_url ? add_query_arg( 'consentinel_dismiss_asset_version', '1' ) : add_query_arg( 'consentinel_dismiss_asset_version', '1', $base_url )
		);

		return [
			'id'      => 'asset_version',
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
		if ( ! isset( $_GET['consentinel_dismiss_asset_version'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'consentinel_dismiss_asset_version' );

		update_option( self::DISMISSED_OPTION, CONSENTINEL_VERSION, false );

		wp_safe_redirect(
			remove_query_arg( [ 'consentinel_dismiss_asset_version', '_wpnonce' ] )
		);
		exit;
	}

	// ── Site Health ─────────────────────────────────────────────────────────

	/**
	 * A dismissed notice must not remove the finding, and a site nobody logs
	 * into must still be able to surface it. Site Health is the durable
	 * surface; the notice is the interruption.
	 *
	 * @param array $tests Registered tests.
	 * @return array
	 */
	public static function register_site_health_test( $tests ): array {
		$tests                            = is_array( $tests ) ? $tests : [];
		$tests['direct']['consentinel_asset_version'] = [
			'label' => __( 'Consentinel consent banner assets', 'consentinel-cookie-consent' ),
			'test'  => [ __CLASS__, 'site_health_test' ],
		];
		return $tests;
	}

	/**
	 * @return array Site Health result array.
	 */
	public static function site_health_test(): array {
		$problem = self::problem();

		if ( ! $problem ) {
			// NOT "visitors are receiving …". This row observes two things: the
			// version-stamped copies ON THIS SERVER, and the absence of any
			// browser report. Neither is a statement about what a visitor's
			// browser actually holds — that is the whole point of this class,
			// since no server-side check can see a CDN's copy.
			//
			// Worse, the silence is not even complete evidence of no reports: a
			// browser running a pre-0.2.71 banner.js never reports at all, so
			// the exact population this exists to catch is the one least able
			// to appear here.
			//
			// This is the same correction already applied to Consent_Health's
			// "Consent decisions are being recorded" row: seeing no failures is
			// not seeing successes. Stating the limit is what makes the green
			// row worth having.
			return [
				'label'       => __( 'Consentinel banner assets are staged and current on this server', 'consentinel-cookie-consent' ),
				'status'      => 'good',
				'badge'       => [
					'label' => __( 'Privacy', 'consentinel-cookie-consent' ),
					'color' => 'blue',
				],
				'description' => '<p>' . esc_html__( 'The version-stamped banner script on this server is present and no older than its source, and no browser has reported running a different version. This checks the files on this server: it cannot see what a CDN or a visitor\'s browser has cached, and a browser running a very old script does not report at all.', 'consentinel-cookie-consent' ) . '</p>',
				'test'        => 'consentinel_asset_version',
			];
		}

		$copy = self::describe( $problem );

		return [
			'label'       => $copy['title'],
			'status'      => 'error' === $copy['severity'] ? 'critical' : 'recommended',
			'badge'       => [
				'label' => __( 'Privacy', 'consentinel-cookie-consent' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html( $copy['body'] ) . '</p>',
			'actions'     => '',
			'test'        => 'consentinel_asset_version',
		];
	}
}
