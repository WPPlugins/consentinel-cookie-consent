<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scans the active theme, must-use plugins, and active plugins for known
 * tracker signatures. Stores the report in an option so the admin screen
 * does not re-scan on every load.
 *
 * The scan is intentionally bounded:
 *   - only .php, .js, .html files
 *   - skips files > 512KB
 *   - skips vendor / node_modules / .git directories
 */
class Scanner {

	const REPORT_KEY    = 'consentinel_scan_report';
	const LIMIT_BYTES   = 524288;
	const MAX_SCAN_URLS = 25; // home + operator-selected + WP-discovered pages; caps live-check fetch count/time

	// Wall-clock budget for the WHOLE run_live_check() loop, and the
	// per-URL wp_remote_get() timeout inside it. Chosen against a 30s
	// max_execution_time — the common stock-shared-hosting ceiling named
	// in the task, not the theoretical 25-URL worst case — because this
	// loop can run inside an ordinary VISITOR page load: WP-Cron is
	// pseudo-cron, so the weekly `consentinel_scan` event (which chains
	// this after the file-based source scan) fires on whichever request
	// happens to cross its schedule, and is bound by THAT request's
	// max_execution_time, not a separate one.
	//   - LIVE_CHECK_BUDGET_SECONDS = 20 leaves ~10s of headroom inside a
	//     30s ceiling for everything else sharing the request (WordPress
	//     bootstrap, the file scan when chained via Scanner::run(), the
	//     admin redirect). Setting it close to 30 would leave no margin.
	//   - LIVE_CHECK_URL_TIMEOUT = 4 (down from the old flat 8s) so one
	//     slow or hanging page can eat at most a fifth of the budget
	//     instead of potentially all of it — a single 8s stall used to be
	//     able to burn 8 of a 30s budget by itself.
	//   - LIVE_CHECK_HOME_TIMEOUT = 8 (final-review Finding 3) restores the
	//     OLD flat value, but ONLY for the home page — scan_target_urls()'s
	//     one always-first, unconditional target, and typically the page
	//     carrying the site's header/footer trackers. A home response that
	//     legitimately lands between 4s and 8s used to be fetched and
	//     matched under the old flat 8s timeout; under a flat 4s it now
	//     errors out and the trackers that only render there wrongly read as
	//     'dormant'. Giving home alone the old headroom fixes the single-page
	//     case; the run_live_check() total-failure guard (see there) is the
	//     backstop for the case where the WHOLE site, not just home, is slow
	//     — the two compose because they cover different scopes (one page vs.
	//     every page) rather than duplicating each other. Every OTHER page
	//     keeps the tight 4s: home is a special-cased exception, not a
	//     general loosening, so a slow non-home page still can't eat the
	//     budget on its own.
	/** Transient holding the in-flight live check's passthrough secret. */
	const PASSTHROUGH_KEY = 'consentinel_passthrough_secret';

	/**
	 * Secret lifetime. Comfortably longer than LIVE_CHECK_BUDGET_SECONDS so a
	 * slow final page still authenticates, short enough that a crashed run
	 * leaves no lasting bypass.
	 */
	const PASSTHROUGH_TTL = 60;

	const LIVE_CHECK_BUDGET_SECONDS = 20;
	const LIVE_CHECK_URL_TIMEOUT    = 4;
	const LIVE_CHECK_HOME_TIMEOUT   = 8;

	/**
	 * Most redirects one live-check fetch follows (the same 3 WordPress was
	 * given before fetch_own_page() took over), each checked first.
	 */
	const LIVE_CHECK_MAX_REDIRECTS = 3;

	/**
	 * Cron hook that runs run_live_check() out of band.
	 *
	 * Exists so a live check can be REQUESTED from a request that must not
	 * block on it. run_live_check() budgets LIVE_CHECK_BUDGET_SECONDS = 20
	 * with an 8s home timeout — on a host with max_execution_time = 30 that is
	 * a real fatal risk, and the callers that need it most are the severance
	 * paths (Bridge::unbridge(), Bridge::maybe_auto_revert()), i.e. the exact
	 * actions an operator reaches for when the bridge has already gone wrong.
	 *
	 * A single event at time() fires on the very next request, which for the
	 * Disconnect POST is its own redirect — so the "fresh detected list before
	 * visitors see it" guarantee survives with nothing blocking.
	 *
	 * A CONSTANT, not a literal, because the name lives in two files: here
	 * (scheduled by Bridge) and the add_action() in class-plugin.php. A typo
	 * across those two would mean the live check silently never runs on
	 * revert, which is precisely the kind of failure that errors nowhere.
	 */
	const LIVE_CHECK_HOOK = 'consentinel_live_check';

	/**
	 * Post types excluded from discover_pages()'s candidate list because
	 * they are registered `public => true` by WordPress core or a plugin,
	 * but are template/definition records rather than a page a visitor ever
	 * browses to. This is the same criterion `attachment` was already
	 * excluded under (see discover_pages()'s docblock) — this constant just
	 * gives that criterion a name and a place to grow.
	 *
	 * Motivating case: a live scan of a WooCommerce + Elementor + JetEngine
	 * site returned 101 candidate URLs against the 25-URL cap, and slots
	 * went to `/?elementor_library=banner-728x90` and
	 * `/?jet-engine=cafe-item` — page-builder template records — while
	 * `/shop/checkout` and `/contact` were never scanned at all.
	 *
	 * Kept deliberately CONSERVATIVE: an uncertain type is left OUT, not
	 * guessed at (a broad heuristic like "any slug with a hyphen" would
	 * silently exclude a legitimate CPT with no way for an operator to
	 * notice pages just stopped being covered). Each entry:
	 *   - `attachment`         — WP core. An attachment page just renders
	 *     the active theme around a media file; near-zero marginal tracker
	 *     coverage.
	 *   - `elementor_library`  — Elementor. One post type backs saved
	 *     templates, headers/footers, popups, and theme-builder
	 *     archive/single templates alike (they differ by post META, not
	 *     post type) — none of them is a page a visitor navigates to
	 *     directly. Confirmed public via the real-scan evidence above.
	 *   - `jet-engine`         — JetEngine (Crocoblock). Listing Grid item
	 *     templates: markup for rendering a dynamic loop, not a stand-alone
	 *     page. Confirmed public via the real-scan evidence above.
	 *   - `jet-theme-core`     — JetThemeCore (Crocoblock). The same
	 *     header/footer/archive/single template role as Elementor's theme
	 *     builder, for JetEngine's own theme-builder addon.
	 *   - `jet-popup`          — JetPopup (Crocoblock). Popup definitions,
	 *     triggered by JS on top of another page; never visited as their
	 *     own URL.
	 *
	 * Deliberately NOT here: Elementor Pro's Landing Page post type
	 * (`e-landing-page`) is a page a visitor is meant to land on directly —
	 * unlike a template or popup definition, so it stays discoverable.
	 * Any other builder's template CPT this list doesn't yet name (Beaver
	 * Builder, Divi, Bricks, …) is left IN rather than guessed at; add it
	 * here only once its slug and its `public` registration are confirmed,
	 * with the same one-line justification as the entries above.
	 */
	const TEMPLATE_POST_TYPES = [
		'attachment',
		'elementor_library',
		'jet-engine',
		'jet-theme-core',
		'jet-popup',
	];

	/**
	 * Should the live check run at all right now? Gates the CHAINED call
	 * inside run() below — the single place it fires from both the weekly
	 * `consentinel_scan` cron and the admin "Scan + Verify" action, which
	 * both call Scanner::run() — rather than gating every caller of run()
	 * individually.
	 *
	 * While bridged + published (Bridge::frontend_locked()), the visitor-
	 * facing modal is built by boot_data() from Cloud's own blob (bridged-
	 * frontend spec §2.2), and Cloud's own crawl (the panel above the file
	 * scan on the Scan tab) is the actively-refreshed, authoritative answer
	 * to "did this tracker load" in that state — so refreshing this LOCAL
	 * report is redundant, not a second opinion worth keeping current.
	 *
	 * CORRECTION (2026-07-29): an earlier version of this comment claimed
	 * the live check "has no reader" and that removing the admin Scan tab's
	 * Status column (also 2026-07-29) was removing "the only place this
	 * report's live-check result was ever displayed." Both claims were
	 * false. Two OTHER consumers read this report UNCONDITIONALLY — neither
	 * checks Bridge::frontend_locked() — and are unaffected by that Status-
	 * column removal: The Scan tab's own "Last Live Check: … ago" summary
	 * paragraph (then class-admin.php's render_tab_scan(), now the Scan
	 * screen's summary from Admin_View::scan()) and
	 * Export::scan()'s `live_check_at_utc`/`pages_checked`/`pages_skipped`/
	 * `pages_errored` fields (the compliance-evidence export). Gating this
	 * method means BOTH of those go stale-by-design on a bridged site —
	 * frozen at whatever the last unlocked-window live check recorded. Do
	 * not restate "nobody reads the result" here: something does, it just
	 * doesn't get refreshed while bridged.
	 *
	 * BOTH are now ANNOTATED (2026-07-29 final fix wave), which is the
	 * mitigation, not a fix: the Scan tab's line names the pause and reports
	 * its figures in the past tense, and `Export::scan()` emits
	 * `live_check_paused` plus a note listing every frozen field (including
	 * `detected[].status` and `trackers[].detection_status`, which the
	 * earlier version of this note missed entirely). The data is still
	 * frozen — a reader can now tell that it is.
	 *
	 * class_exists() guards the cross-class read the way the other bridged
	 * branches do (Admin_Service::locked(), Admin_View::locked(),
	 * Export::scan()) — Scanner must not hard-depend on Bridge being loaded.
	 * Bridge missing, or unbridged, or bridged-but-unpublished all resolve
	 * to true: Only a bridged AND published site — the one state where
	 * Cloud's crawl, not this local report, is the tracker-status source of
	 * truth — resolves to false.
	 *
	 * It is resumed the moment the site reverts: see the immediate re-run
	 * in Bridge::unbridge() and Bridge::maybe_auto_revert().
	 */
	public static function should_run_live_check(): bool {
		if ( class_exists( '\\Consentinel\\Bridge' ) && \Consentinel\Bridge::frontend_locked() ) {
			return false;
		}
		return true;
	}

	public static function run(): array {
		$catalog = consentinel_tracker_catalog();
		$paths   = self::scan_paths();
		$hits    = [];

		foreach ( $paths as $root => $meta ) {
			if ( ! is_dir( $root ) ) {
				continue;
			}
			$iter = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
					[ __CLASS__, 'filter_node' ]
				)
			);
			foreach ( $iter as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}
				if ( $file->getSize() > self::LIMIT_BYTES ) {
					continue;
				}
				$ext = strtolower( $file->getExtension() );
				if ( ! in_array( $ext, [ 'php', 'js', 'html', 'htm' ], true ) ) {
					continue;
				}
				// A file that cannot be read must be SKIPPED, never treated as
				// an empty file that "contains no trackers" — that would
				// silently turn a read failure into a false all-clear.
				// is_readable() catches the common case (permissions, a file
				// removed between the directory listing and the read) without
				// a suppression operator; the false === $contents check stays
				// as a second guard for the read itself, which can still fail
				// after is_readable() passes (e.g. a race, or an unreadable
				// stream wrapper) and must be skipped the same way.
				if ( ! is_readable( $file->getPathname() ) ) {
					continue;
				}
				// This call site is reached from run()'s two callers — the
				// Scan screen's scan button, through POST
				// consentinel/v1/admin/scan with mode 'full'
				// (Admin_Rest::run_scan()), which answers with a JSON body,
				// and the weekly `consentinel_scan` cron action
				// (class-plugin.php), whose output nobody reads. The
				// screen's "Re-verify only" (mode 'live') calls
				// run_live_check() instead, a different method that does not
				// contain this read at all. is_readable() above already
				// catches the common failure (permissions, a file removed
				// since the directory listing) with an explicit check rather
				// than a suppression operator, so the narrow gap left here is
				// a TOCTOU race: the file becomes unreadable in the moments
				// between that check and this read (deleted, permissions
				// changed, a flaky stream wrapper). On the REST path, with
				// display_errors on, an unsuppressed E_WARNING from THIS call
				// is printed into the response ahead of the JSON body, so the
				// app cannot parse it and reports a failed scan although the
				// scan ran and stored its report — worse than a suppressed
				// read, on a path the explicit check above has already
				// narrowed to a genuine race. `@` is scoped to this one call,
				// not the whole read path.
				$contents = @file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- narrow TOCTOU guard after the explicit is_readable() check just above; see the comment.
				if ( false === $contents ) {
					continue;
				}
				foreach ( $catalog as $tracker ) {
					foreach ( $tracker['patterns'] as $pattern ) {
						if ( preg_match( '#' . $pattern . '#i', $contents ) ) {
							$hits[ $tracker['id'] ]['tracker']     = $tracker;
							$hits[ $tracker['id'] ]['locations'][] = [
								'source' => $meta['label'],
								'file'   => str_replace( WP_CONTENT_DIR, '', $file->getPathname() ),
								'kind'   => $meta['kind'],
								'slug'   => $meta['slug'],
							];
							break; // one match per tracker per file is enough
						}
					}
				}
			}
		}

		$report = [
			'generated' => time(),
			'hits'      => array_values( $hits ),
		];
		update_option( self::REPORT_KEY, $report, false );

		// Chain a live check immediately after every source scan so the
		// status chips stay in sync without requiring two separate clicks
		// (or two separate cron entries) — unless should_run_live_check()
		// says it has no reader right now (bridged + published; see that
		// method's docblock).
		if ( self::should_run_live_check() ) {
			self::run_live_check();
		}

		return self::get_report();
	}

	public static function get_report(): array {
		$defaults = [
			'generated'          => 0,
			'hits'               => [],
			'live_checked'       => 0,
			'live_hits'          => [],
			'live_locations'     => [], // tracker_id => [ page labels where it loaded ]
			'live_pages_scanned' => 0,
			'live_errors'        => [], // [ [ 'url' => label, 'error' => msg ], … ]
			'live_skipped'       => [], // page labels not reached because LIVE_CHECK_BUDGET_SECONDS ran out
			'live_truncated'     => 0,  // candidate URLs that never became scan targets — MAX_SCAN_URLS was already full
		];
		$report   = get_option( self::REPORT_KEY, null );
		if ( ! is_array( $report ) ) {
			return $defaults;
		}
		return $report + $defaults;
	}

	/**
	 * Fetch each configured page server-side and check which catalog patterns
	 * actually appear in the rendered HTML. This is the difference between
	 * "the tracker code exists in a plugin file" (Scanner::run) and "the
	 * tracker actually loads when a visitor opens the page".
	 *
	 * Targets come from scan_target_urls(): the home page, then any
	 * operator-listed same-site URLs (Settings 'scan_urls'), then WordPress-
	 * discovered published pages/posts/CPTs — so page-specific trackers (a
	 * checkout pixel, a contact-form reCAPTCHA, a tracker on the 16 blog
	 * posts nobody manually listed) get caught too, not just whatever loads
	 * on the home page. Each fetch bypasses our own blocker via a query flag
	 * the Frontend honors on loopback requests.
	 *
	 * The loop is bounded by a total wall-clock budget
	 * (LIVE_CHECK_BUDGET_SECONDS), checked before every fetch, because this
	 * can run from an in-request admin POST *or* from WP-Cron — which is
	 * pseudo-cron and therefore shares an ordinary visitor request's
	 * max_execution_time. A target the budget doesn't reach is recorded in
	 * the returned report's `live_skipped`, never silently dropped: an
	 * unrecorded skip is the exact "nobody looked" failure mode this method
	 * exists to fix, just moved from the target list to the fetch loop.
	 *
	 * NOTE: this reads server-rendered HTML only; it does not execute JS, so
	 * GTM/client-injected tags remain invisible regardless of page count.
	 */
	public static function run_live_check(): array {
		$report  = self::get_report();
		$catalog = consentinel_tracker_catalog();

		$truncated_count = 0;
		$targets         = self::scan_target_urls( $truncated_count );
		$locations       = []; // tracker_id => [ page label, … ]
		$errors          = [];
		$skipped         = []; // page labels never fetched — budget ran out first
		$scanned         = 0;

		$deadline = microtime( true ) + self::LIVE_CHECK_BUDGET_SECONDS;

		// Prove to the front end that these fetches really are ours.
		//
		// The passthrough used to be admitted on a loopback REMOTE_ADDR alone,
		// which is not a secret and not a property of the requester: where PHP
		// sits behind a same-host proxy (Cloudflare Tunnel is the live case)
		// EVERY visitor presents 127.0.0.1, so appending the query string turned
		// off blocking for anyone who typed it. And in the ordinary case the
		// check failed the other way — these fetches go to the site's PUBLIC
		// hostname, so REMOTE_ADDR is the server's own public IP and the
		// passthrough never applied at all.
		//
		// A minted secret is a property of the REQUESTER, so it answers both.
		$secret = self::mint_passthrough_secret();

		// Best-effort: raise the request's own execution ceiling so
		// LIVE_CHECK_BUDGET_SECONDS above — not the host's default
		// max_execution_time — is what actually stops the loop. This is
		// pure insurance, not a requirement: the deadline check already
		// makes the loop stop itself well inside a 30s host ceiling, and if
		// the host's ceiling is hit anyway, PHP kills the request before
		// update_option() below runs, so the previous report is retained
		// rather than half-written. Safe either way.
		//
		// function_exists() — not @ — is the correct guard here: hosts
		// that disable set_time_limit() via disable_functions do so at the
		// engine level, so the function is simply absent rather than merely
		// warning, and function_exists() is false for it. Calling it only
		// when it exists still runs to completion on such a host exactly as
		// before, since the deadline check above is what actually bounds
		// the loop.
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( (int) self::LIVE_CHECK_BUDGET_SECONDS + 10 );
		}

		$target_index = 0;
		foreach ( $targets as $label => $url ) {
			// scan_target_urls() always places home at index 0, unconditionally
			// — see that method's docblock. LIVE_CHECK_HOME_TIMEOUT applies to
			// exactly that one position, regardless of what its label happens
			// to be (a plain-permalinks site's home page is still index 0 even
			// though url_label() doesn't call it "Home" in every locale setup).
			$timeout = ( $target_index === 0 ) ? self::LIVE_CHECK_HOME_TIMEOUT : self::LIVE_CHECK_URL_TIMEOUT;
			++$target_index;

			if ( microtime( true ) >= $deadline ) {
				$skipped[] = $label;
				continue;
			}

			$fetch = add_query_arg( 'consentinel_passthrough', $secret, $url );
			$res   = self::fetch_own_page(
				$fetch,
				[
					'timeout'     => $timeout,
					// TLS verification stays ON in production. It was
					// unconditionally false ("local/dev sites with self-signed
					// certs"), which meant a MITM between this server and its
					// own public hostname could feed arbitrary HTML into the
					// scan — and the scan feeds the compliance-evidence export,
					// so poisoned input would flow into a litigation artifact.
					// Self-signed local certs still work: set
					// WP_ENVIRONMENT_TYPE to 'local' or 'development'
					// (wp_get_environment_type() defaults to 'production' when
					// unset, so an unconfigured live site verifies). A dev
					// site that hasn't set it will see the fetch fail with an
					// SSL error, reported per-URL in the scan's own error
					// list — loud, not silent.
					'sslverify'   => ! in_array( wp_get_environment_type(), [ 'local', 'development' ], true ),
					'user-agent'  => 'Consentinel/' . CONSENTINEL_VERSION . ' (live-check)',
				]
			);

			if ( is_wp_error( $res ) ) {
				$errors[] = [
					'url'   => $label,
					'error' => $res->get_error_message(),
				];
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( $code >= 400 ) {
				$errors[] = [
					'url'   => $label,
					'error' => 'HTTP ' . $code,
				];
				continue;
			}

			++$scanned;
			$body = self::strip_own_output( (string) wp_remote_retrieve_body( $res ) );
			foreach ( $catalog as $tracker ) {
				foreach ( $tracker['patterns'] as $pattern ) {
					if ( preg_match( '#' . $pattern . '#i', $body ) ) {
						$locations[ $tracker['id'] ][] = $label;
						break; // one match per tracker per page is enough
					}
				}
			}
		}

		// A tracker can be injected from the database — Elementor Custom Code, a
		// header/footer snippet plugin, GTM — rather than from a theme/plugin
		// file, so the source scan (which reads files) never sees it. The live
		// check reads rendered HTML and does. Fold those discoveries into the
		// report's hits: without this they never appear in the scan table, so
		// the admin can neither see them nor set a blocking mode, even though
		// the blocker enforces the category default on them regardless.
		if ( ! isset( $report['hits'] ) || ! is_array( $report['hits'] ) ) {
			$report['hits'] = [];
		}
		$by_id = [];
		foreach ( $catalog as $tracker ) {
			$by_id[ $tracker['id'] ] = $tracker;
		}
		// `$report['hits']` is a numerically-indexed list — Scanner::run() stores
		// it via array_values() — so presence must be tested against each entry's
		// tracker id, NOT by array key. The previous code tested `$report['hits'][
		// $tracker_id ]` (a string key that never exists in a numeric list), so
		// the guard never matched and every live-detected tracker that was ALSO
		// found in a source file was appended a second time — duplicating it in
		// both the scan table and the visitor modal, which each iterate hits.
		$existing_ids = [];
		foreach ( $report['hits'] as $hit ) {
			if ( isset( $hit['tracker']['id'] ) ) {
				$existing_ids[ $hit['tracker']['id'] ] = true;
			}
		}
		foreach ( $locations as $tracker_id => $_pages ) {
			if ( isset( $existing_ids[ $tracker_id ] ) || ! isset( $by_id[ $tracker_id ] ) ) {
				continue;
			}
			$report['hits'][]            = [
				'tracker'   => $by_id[ $tracker_id ],
				'locations' => [
					[
						'source' => __( 'Rendered HTML (not in theme/plugin files)', 'consentinel-cookie-consent' ),
						'file'   => '',
						'kind'   => 'rendered-html',
						'slug'   => null,
					],
				],
			];
			$existing_ids[ $tracker_id ] = true;
		}

		// Final-review Finding 2: a run where every attempted fetch failed
		// (e.g. a loopback deadlock on single-worker shared hosting — far
		// more likely now that a run can attempt up to MAX_SCAN_URLS fetches
		// instead of one) must NOT stamp live_checked or overwrite
		// live_hits/live_locations/live_pages_scanned. Doing so unconditionally
		// (the old behavior) would make status_for() report every tracker as
		// a PROVEN 'dormant' from zero evidence — worse than not knowing.
		// Leaving those four fields untouched means: on a site's first-ever
		// live check, live_checked stays its default falsy 0 and status_for()
		// correctly reports 'unverified' (true — nothing has ever been
		// confirmed, one way or the other); on a re-run after an earlier
		// success, the PRIOR known-good state survives a transient failure
		// instead of being clobbered by it. The diagnostic fields
		// (errors/skipped/truncated) still update on every run regardless, so
		// the failure itself is never hidden — see pages_errored in
		// Export::scan().
		$total_failure = ( $scanned === 0 && count( $errors ) > 0 );

		if ( ! $total_failure ) {
			$report['live_checked']       = time();
			$report['live_hits']          = array_keys( $locations );
			$report['live_locations']     = $locations;
			$report['live_pages_scanned'] = $scanned;
		}
		$report['live_errors']    = $errors;
		$report['live_skipped']   = $skipped;
		$report['live_truncated'] = $truncated_count;
		unset( $report['live_error'] ); // superseded by live_errors
		update_option( self::REPORT_KEY, $report, false );
		self::clear_passthrough_secret();
		return $report;
	}

	/**
	 * Mint the one-run secret that lets the live check see an unblocked page.
	 *
	 * Stored in a short transient rather than an option: if the run dies
	 * mid-loop (a host ceiling below LIVE_CHECK_BUDGET_SECONDS kills the
	 * request before the clear below runs) the secret expires by itself
	 * instead of staying valid forever.
	 */
	protected static function mint_passthrough_secret(): string {
		// random_bytes(), not wp_generate_password(): this is a credential, and
		// wp_generate_password() draws on wp_rand(), which is not documented as
		// cryptographically secure. random_bytes() throws rather than returning
		// weak output if the system has no secure source — the right direction
		// for a value that gates enforcement.
		$secret = bin2hex( random_bytes( 32 ) );
		set_transient( self::PASSTHROUGH_KEY, $secret, self::PASSTHROUGH_TTL );
		return $secret;
	}

	protected static function clear_passthrough_secret(): void {
		delete_transient( self::PASSTHROUGH_KEY );
	}

	/**
	 * Does $candidate match the secret minted by a live check in flight?
	 *
	 * hash_equals(), not ===, because the comparison is against an attacker-
	 * supplied value. Returns false whenever no run is in flight, which is
	 * the normal state and therefore the normal answer.
	 */
	public static function passthrough_secret_matches( string $candidate ): bool {
		if ( '' === $candidate ) {
			return false;
		}
		// is_string() is load-bearing, not defensive noise: get_transient()
		// returns FALSE when no run is in flight, and hash_equals() is typed
		// string-string, so passing it through would TypeError on the front
		// end of every page carrying the query string.
		//
		// There is deliberately NO separate `'' === $expected` check. It reads
		// like a necessary guard against hash_equals('', '') returning true,
		// and it cannot ever change the outcome: an empty candidate is already
		// refused above, and any non-empty candidate fails against an empty
		// expected anyway. Mutation testing surfaced it as an equivalent
		// mutant — a guard no test can pin is a guard nobody can trust.
		$expected = get_transient( self::PASSTHROUGH_KEY );
		if ( ! is_string( $expected ) ) {
			return false;
		}
		return hash_equals( $expected, $candidate );
	}

	/**
	 * Ordered map of [ page label => absolute URL ] to live-check, built
	 * from three sources in PRIORITY order, deduped and capped at
	 * MAX_SCAN_URLS:
	 *   1. the home page — always included, always first, added directly
	 *      and unconditionally (it does not go through the capped/deduped
	 *      $add() path at all, so it can never be pushed out or skipped no
	 *      matter what the other two sources contain);
	 *   2. operator-configured same-site URLs (Settings 'scan_urls') — an
	 *      operator who explicitly named their checkout page must never
	 *      lose it to twenty auto-discovered blog posts, so these are added
	 *      before anything WordPress discovers on its own;
	 *   3. WordPress-discovered published pages/posts/CPTs (discover_pages())
	 *      — fills whatever room remains under the cap, so a real crawl
	 *      finding a tracker on 16 pages the operator never listed (the
	 *      motivating bug for this method) is actually reachable.
	 *
	 * The same-host guard (is_same_host()) is applied to EVERY source that
	 * isn't the home page itself — both #2 and #3 — so it can't diverge by
	 * source; it is a defense against turning the live check into a
	 * server-side request forge (SSRF), not just an operator-input filter.
	 *
	 * DEDUPE AND THE CAP ARE KEYED ON THE NORMALIZED URL, NEVER ON THE
	 * DISPLAY LABEL. This used to be keyed on url_label($url), which
	 * collapses any two URLs that render the same label — most severely on
	 * a plain-permalinks site, where EVERY discovered post URL is
	 * `?p=N` (path "/"), so url_label() called every one of them "Home":
	 * each discovered post overwrote the last, the real home page's own
	 * entry was clobbered too, and because the label-keyed map never grew
	 * past 1 the cap never engaged — so all 100 discovered rows silently
	 * churned through the loop while only ever fetching one URL. A second,
	 * quieter version of the same bug: two operator URLs differing only by
	 * query string (`/shop?cat=1`, `/shop?cat=2`) share a label too, so one
	 * silently overwrote the other and consumed no cap slot. Both are fixed
	 * structurally by never letting the label participate in identity: the
	 * ordered/deduped/capped list below is a plain sequential list of URLs,
	 * and label_targets() derives the final label map from it as a strictly
	 * separate, later pass — a label collision can no longer erase a URL.
	 *
	 * TRUNCATION IS COUNTED, NOT SILENT (final-review Finding 1). On any site
	 * with more than MAX_SCAN_URLS eligible URLs, some never become targets
	 * at all — before this, $add() just returned and nothing recorded that a
	 * page was dropped, so a >24-published-URL site (most of them) had pages
	 * vanish from coverage with zero trace, and the evidence export
	 * affirmatively claimed complete coverage into the bargain. The optional
	 * by-ref $truncated_count out-parameter carries the count of candidate
	 * URLs $add() rejected purely because the cap was already full.
	 *
	 * $add() checks the DUPLICATE test before the CAP test, deliberately —
	 * the reverse of the old order. A URL that's already a target was never
	 * going to consume a slot even with room to spare, so once the cap is
	 * full, a duplicate arriving afterward must be recognized as "already
	 * covered" and skipped WITHOUT incrementing the truncated count; checking
	 * the cap first (as before) would make that duplicate indistinguishable
	 * from a genuinely dropped page. This is a distinct concept from
	 * `live_skipped` in run_live_check(): a truncated URL never became a
	 * scan target in the first place (this method), a skipped URL WAS a
	 * target but the wall-clock budget ran out before it was fetched (that
	 * method) — "never attempted" versus "ran out of time."
	 */
	protected static function scan_target_urls( int &$truncated_count = 0 ): array {
		$home      = home_url( '/' );
		$home_host = wp_parse_url( $home, PHP_URL_HOST );

		$ordered   = []; // sequential list of accepted URLs, in priority order
		$seen      = []; // normalized URL => true; the only gate against a duplicate URL
		$truncated = 0;  // candidate URLs rejected because the cap was already full

		$add = static function ( string $url ) use ( &$ordered, &$seen, &$truncated ): void {
			$key = untrailingslashit( $url );
			if ( isset( $seen[ $key ] ) ) {
				return; // already a target — not a truncation, just a fold
			}
			if ( count( $ordered ) >= self::MAX_SCAN_URLS ) {
				++$truncated;
				return;
			}
			$seen[ $key ] = true;
			$ordered[]    = $url;
		};

		// 1. Home page — explicit and unconditional, bypasses $add() so
		// neither the cap nor a coincidental collision can ever drop it.
		$seen[ untrailingslashit( $home ) ] = true;
		$ordered[]                          = $home;

		// 2. Operator-configured URLs.
		foreach ( (array) Settings::get( 'scan_urls' ) as $u ) {
			$u = esc_url_raw( (string) $u );
			if ( ! $u || ! self::is_same_host( $u, $home_host ) ) {
				continue;
			}
			$add( $u );
		}

		// 3. WordPress-discovered published pages/posts/CPTs.
		foreach ( self::discover_pages() as $u ) {
			if ( ! self::is_same_host( $u, $home_host ) ) {
				continue;
			}
			$add( $u );
		}

		$truncated_count = $truncated;
		return self::label_targets( $ordered );
	}

	/**
	 * Turns a deduped/capped, priority-ordered list of URLs into the final
	 * [ label => url ] map, disambiguating any raw url_label() collisions
	 * so the map key space can never lose a URL the way scan_target_urls()
	 * used to. url_label() already makes most real collisions distinct (it
	 * includes the query string), but this pass is the structural backstop:
	 * ANY residual collision — including one url_label() can't see, such as
	 * two URLs differing only by a fragment — gets a " (2)", " (3)", …
	 * suffix on every entry after the first instead of overwriting it.
	 */
	protected static function label_targets( array $urls ): array {
		$raw = [];
		foreach ( $urls as $url ) {
			$raw[] = self::url_label( $url );
		}
		$counts = array_count_values( $raw );

		$out = [];
		$n   = [];
		foreach ( $urls as $i => $url ) {
			$label = $raw[ $i ];
			if ( $counts[ $label ] > 1 ) {
				$n[ $label ] = ( $n[ $label ] ?? 0 ) + 1;
				// Leave the first occurrence of a colliding label bare; only
				// the 2nd, 3rd, … get a numeric suffix — so the common case
				// (one page owns the plain label, a rare collision trails
				// behind it) doesn't renumber the page that would otherwise
				// have had a perfectly good unique label on its own.
				if ( $n[ $label ] > 1 ) {
					$label = $label . ' (' . $n[ $label ] . ')';
				}
			}
			$out[ $label ] = $url;
		}
		return $out;
	}

	/**
	 * Fetch one of this site's own pages, following redirects only while they
	 * stay on this site.
	 *
	 * Every live-check target passes is_same_host() before it is fetched. The
	 * fetch used to follow up to three redirects by itself, and nothing
	 * checked where they led: A page on this site that redirected elsewhere
	 * made the server request that address, including one only the server
	 * can reach, such as a private network address or a cloud provider's
	 * metadata service. So WordPress's own redirect following is turned off
	 * here, and each Location is resolved and put through the same
	 * is_same_host() guard before it is requested. What is checked is exactly
	 * what is fetched next.
	 *
	 * @param string      $url       A URL that already passed is_same_host().
	 * @param array       $args      wp_remote_get() arguments; `redirection` is
	 *                               always replaced with 0.
	 * @param string|null $home_host Defaults to the home_url() host.
	 * @return array|\WP_Error The final response, or a WP_Error when a redirect
	 *                         leaves the site or the chain is too long.
	 */
	public static function fetch_own_page( string $url, array $args, ?string $home_host = null ) {
		$args['redirection'] = 0;
		for ( $hops = 0; ; ++$hops ) {
			$res = wp_remote_get( $url, $args );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( $code < 300 || $code >= 400 ) {
				return $res;
			}
			$location = wp_remote_retrieve_header( $res, 'location' );
			if ( is_array( $location ) ) {
				$location = (string) reset( $location );
			}
			if ( ! is_string( $location ) || '' === $location ) {
				return $res; // A redirect with nowhere to go: hand it back as is.
			}
			$next = \WP_Http::make_absolute_url( $location, $url );
			if ( ! is_string( $next ) || ! self::is_same_host( $next, $home_host ) ) {
				$host = is_string( $next ) ? wp_parse_url( $next, PHP_URL_HOST ) : null;
				return new \WP_Error(
					'consentinel_offsite_redirect',
					sprintf(
						/* translators: %s: the host name the page redirected to. */
						__( 'Redirected to another site (%s), so it was not checked.', 'consentinel-cookie-consent' ),
						is_string( $host ) && '' !== $host ? $host : __( 'an unreadable address', 'consentinel-cookie-consent' )
					)
				);
			}
			if ( $hops >= self::LIVE_CHECK_MAX_REDIRECTS ) {
				return new \WP_Error(
					'consentinel_too_many_redirects',
					__( 'Too many redirects, so it was not checked.', 'consentinel-cookie-consent' )
				);
			}
			$url = $next;
		}
	}

	/**
	 * Whether $url's host matches $home_host (defaults to the current
	 * home_url() host). The single implementation of the same-site guard —
	 * previously duplicated between the admin's sanitize_scan_urls() (now
	 * Admin_Service::sanitize_scan_urls()) and this class's own
	 * scan_target_urls(), which could silently drift apart. Public so
	 * Admin_Service can call it too instead of keeping its own copy.
	 */
	public static function is_same_host( string $url, ?string $home_host = null ): bool {
		if ( $home_host === null ) {
			$home_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && $host !== '' && $host === $home_host;
	}

	/**
	 * Published post/page/custom-post-type permalinks known to WordPress
	 * core — used to fill scan_target_urls() beyond the home page and
	 * whatever the operator explicitly typed in. Mirrors the query behind
	 * Admin_Service::discover_pages() (which feeds the Scan screen's page
	 * picker) but is a separate implementation on purpose: That one lists
	 * pages and posts for a person to choose from, capped for the screen,
	 * while this one builds the live check's own target list and runs from
	 * run_live_check(), which also fires from WP-Cron with no admin context
	 * at all. (The separation first rested on Admin being instantiated only
	 * when is_admin(); Admin_Service is loaded everywhere, so that reason no
	 * longer applies, but the two lists still serve different jobs.)
	 * Extends `post_type` beyond page/post to every public custom post type
	 * (a WooCommerce product page, for instance) so a tracker that only
	 * lives there is reachable.
	 *
	 * `TEMPLATE_POST_TYPES` (see that constant) is excluded from the
	 * public-post-types result: each entry is registered `public => true`
	 * but is a template/definition record, not a page a visitor browses to
	 * — starting with WP core's own `attachment`, and extended to known
	 * page-builder post types below. Left in, `orderby => title` also puts
	 * these alphabetically ahead of real content (a filename like
	 * "0001.jpg", or an Elementor template titled "Banner"), spending the
	 * MAX_SCAN_URLS budget on them before the site's actual posts/pages. If
	 * excluding them leaves nothing (a site with no public post types
	 * beyond what this list excludes — not expected in practice), fall back
	 * to the same page/post defensive default as an empty result.
	 *
	 * PRIORITY, NOT ONE ALPHABETICAL SWEEP. `page`/`post` are queried and
	 * appended in their OWN get_posts() call, strictly before a second call
	 * for every remaining public post type — rather than one call across
	 * every type with WordPress sorting the mixed result alphabetically by
	 * title. Excluding known template types above removes the worst
	 * offenders outright; this ordering pass is what protects against every
	 * OTHER public post type — known or not, including a legitimate one
	 * this method does not and should not exclude (a WooCommerce catalog,
	 * say) — still being able to alphabetically outrank a site's own
	 * pages/posts for the scan's limited slots. Two get_posts() calls
	 * (rather than one call plus a PHP-side re-sort of the results) so each
	 * group gets its own full posts_per_page allowance: a site with more
	 * than 100 total published items across all types can't have its real
	 * pages/posts crowded out of the buffer by a large other-type catalog,
	 * because that catalog is fetched in a separate query the page/post
	 * fetch never has to share.
	 */
	protected static function discover_pages(): array {
		$post_types = get_post_types( [ 'public' => true ], 'names' );
		if ( ! is_array( $post_types ) || empty( $post_types ) ) {
			$post_types = [ 'page', 'post' ]; // defensive; should not happen on a real site
		}
		$post_types = array_values( array_diff( $post_types, self::TEMPLATE_POST_TYPES ) );
		if ( empty( $post_types ) ) {
			$post_types = [ 'page', 'post' ]; // defensive: nothing left after excluding templates
		}

		// Split into priority order: page/post first, then whatever other
		// public post types remain. array_intersect()/array_diff() against
		// the literal [ 'page', 'post' ] order (not $post_types' order)
		// fixes the priority query's own post_type order regardless of how
		// get_post_types() happened to return them.
		$priority_types = array_values( array_intersect( [ 'page', 'post' ], $post_types ) );
		$other_types    = array_values( array_diff( $post_types, [ 'page', 'post' ] ) );

		$out = [];
		foreach ( [ $priority_types, $other_types ] as $types ) {
			if ( empty( $types ) ) {
				continue; // e.g. no other public post types beyond page/post
			}
			// No `suppress_filters` — see discover_pages() in class-admin-service.php:
			// get_posts() already defaults it to true, so dropping the explicit
			// `true` clears the VIPMinimum error without changing coverage.
			$posts = get_posts(
				[
					'post_type'      => $types,
					'post_status'    => 'publish',
					'posts_per_page' => 100,
					'orderby'        => 'title',
					'order'          => 'ASC',
					'no_found_rows'  => true,
				]
			);
			foreach ( (array) $posts as $p ) {
				$url = get_permalink( $p );
				if ( $url ) {
					$out[] = $url;
				}
			}
		}
		return $out;
	}

	/**
	 * A human label for $url: the path, with the query string appended when
	 * present. The query string matters, not just the path — on a
	 * plain-permalinks site every post URL is `/?p=N` (path "/"), and an
	 * operator can legitimately list `/shop?cat=1` and `/shop?cat=2` as two
	 * different pages. Without the query, both those cases produce the same
	 * label for genuinely different URLs. "Home" is reserved for the
	 * literal root with no query — a real visit to "/" — so it can never be
	 * claimed by a query-string URL that merely happens to share that path.
	 */
	protected static function url_label( string $url ): string {
		$path  = wp_parse_url( $url, PHP_URL_PATH );
		$path  = ( is_string( $path ) && $path !== '' && $path !== '/' )
			? untrailingslashit( $path )
			: '';
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		if ( is_string( $query ) && $query !== '' ) {
			return ( $path === '' ? '/' : $path ) . '?' . $query;
		}

		return $path === '' ? __( 'Home', 'consentinel-cookie-consent' ) : $path;
	}

	/**
	 * Remove Consentinel's own inline scripts from fetched HTML before
	 * pattern matching. The blocker script embeds bare tracker domains
	 * (static.hotjar.com, analytics.tiktok.com, js.hs-scripts.com, …) for its
	 * client-side soft-block warning; the localized data script carries
	 * tracker names. Without stripping these, the live check matches our own
	 * output and falsely reports those trackers as "Active".
	 *
	 * Matches any <script> whose id starts with "consentinel" — covers the
	 * blocker (id="consentinel-blocker") and the enqueued script's inline
	 * data (id="consentinel-js-extra" / "-before"). Non-greedy, so each
	 * script block is removed individually without swallowing later markup.
	 */
	protected static function strip_own_output( string $html ): string {
		$stripped = preg_replace(
			'#<script\b[^>]*\bid=(["\'])consentinel[^"\']*\1[^>]*>.*?</script>#is',
			'',
			$html
		);
		return is_string( $stripped ) ? $stripped : $html;
	}

	/**
	 * Three-state status for a tracker the source scan already detected.
	 *   active   — present in source AND verified loading on the home page
	 *   dormant  — present in source but NOT loading (live check ran, didn't find it)
	 *   unverified — present in source, live check has never been run
	 */
	public static function status_for( string $tracker_id ): string {
		$report = self::get_report();
		if ( empty( $report['live_checked'] ) ) {
			return 'unverified';
		}
		return in_array( $tracker_id, (array) $report['live_hits'], true ) ? 'active' : 'dormant';
	}

	public static function filter_node( $current ): bool {
		$name = $current->getFilename();
		if ( in_array( $name, [ 'node_modules', 'vendor', '.git', 'tests', 'test' ], true ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Ordered map of [ absolute directory path => location metadata ] to
	 * scan. Each entry carries the existing translated `label` — rendered
	 * as-is by the admin scan table and the evidence export, unchanged —
	 * plus two machine-readable fields a future feature (telling Cloud
	 * which plugin a tracker was found in) needs and translated text can
	 * never safely provide, since `label` is built with __()/sprintf() and
	 * is therefore translated on non-English sites:
	 *   - `kind`: one of plugin | network-plugin | theme | child-theme |
	 *     mu-plugins. (A sixth kind, `rendered-html`, is added by
	 *     run_live_check() for its synthetic, file-less location.)
	 *   - `slug`: the plugin folder slug for plugin/network-plugin kinds,
	 *     null for every other kind.
	 */
	protected static function scan_paths(): array {
		$paths = [
			get_template_directory()   => [
				'label' => __( 'Active theme', 'consentinel-cookie-consent' ),
				'kind'  => 'theme',
				'slug'  => null,
			],
			get_stylesheet_directory() => [
				'label' => __( 'Child theme', 'consentinel-cookie-consent' ),
				'kind'  => 'child-theme',
				'slug'  => null,
			],
			WPMU_PLUGIN_DIR            => [
				'label' => __( 'Must-use plugins', 'consentinel-cookie-consent' ),
				'kind'  => 'mu-plugins',
				'slug'  => null,
			],
		];
		// Never scan our own plugin — its tracker catalog contains every
		// pattern by definition, which would make every tracker self-match.
		$self = dirname( plugin_basename( CONSENTINEL_FILE ) );

		// Active plugins on this site.
		$active = (array) get_option( 'active_plugins', [] );
		foreach ( $active as $rel ) {
			$folder = dirname( $rel );
			if ( $folder === $self ) {
				continue;
			}
			$dir           = WP_PLUGIN_DIR . '/' . $folder;
			$paths[ $dir ] = [
				/* translators: %s: plugin directory name. */
				'label' => sprintf( __( 'Plugin: %s', 'consentinel-cookie-consent' ), $folder ),
				'kind'  => 'plugin',
				'slug'  => self::plugin_slug( $folder ),
			];
		}

		// On multisite, network-activated plugins run on every subsite but
		// don't appear in this site's active_plugins option — include them so
		// per-site scans aren't blind to network-level trackers.
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', [] );
			foreach ( array_keys( $network ) as $rel ) {
				$folder = dirname( $rel );
				if ( $folder === $self ) {
					continue;
				}
				$dir           = WP_PLUGIN_DIR . '/' . $folder;
				$paths[ $dir ] = [
					/* translators: %s: plugin directory name. */
					'label' => sprintf( __( 'Network plugin: %s', 'consentinel-cookie-consent' ), $folder ),
					'kind'  => 'network-plugin',
					'slug'  => self::plugin_slug( $folder ),
				];
			}
		}

		// array_unique() worked directly on the old scalar label strings.
		// Now that each value is an array it would stringify to "Array" for
		// every element and silently collapse everything into the first
		// entry, so dedupe on the label text ourselves — same
		// first-occurrence-wins semantics array_unique() had.
		$seen    = [];
		$deduped = [];
		foreach ( $paths as $root => $meta ) {
			if ( isset( $seen[ $meta['label'] ] ) ) {
				continue;
			}
			$seen[ $meta['label'] ] = true;
			$deduped[ $root ]       = $meta;
		}
		return $deduped;
	}

	/**
	 * The plugin folder slug for a relative plugin file path's dirname(),
	 * e.g. "akismet/akismet.php" → "akismet". A single-file plugin (e.g.
	 * "hello.php") has no folder — dirname() returns '.' — so there is
	 * nothing to attribute a tracker to: return null rather than inventing
	 * a slug. Recording "." would eventually tell an operator to go
	 * disable a plugin named ".".
	 */
	protected static function plugin_slug( string $folder ): ?string {
		return ( $folder === '' || $folder === '.' ) ? null : $folder;
	}
}
