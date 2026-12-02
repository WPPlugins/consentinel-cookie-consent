<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Frontend {

	/** Memoized block_rules() — script_loader_tag fires once per enqueued script. */
	protected ?array $rules_cache = null;

	/**
	 * Handle for Cloud's bundle.
	 *
	 * The `consentinel` PREFIX is load-bearing, not cosmetic:
	 * gate_enqueued_script() self-excludes on `strpos( $handle, 'consentinel' )
	 * === 0`. Rename this to anything else and the plugin gates its own bundle
	 * to `type="text/plain"` — which strands every tracker it gated, because
	 * the bundle is the only thing that ever restores them.
	 */
	const BUNDLE_HANDLE = 'consentinel-cloud-bundle';

	/**
	 * Element ids for the three inline scripts printed into <head>.
	 *
	 * Constants, not literals, because they are load-bearing in three places
	 * that must agree: the tags themselves, pin_inline_attrs()'s allowlist
	 * (which keeps them free of async/defer), and Scanner::strip_own_output(),
	 * whose regex matches `id="consentinel…"` so the live check does not detect
	 * the plugin's own markup as a tracker. All three keep the `consentinel`
	 * prefix for that last reason.
	 */
	const CONSENT_MODE_ID = 'consentinel-consent-mode';
	const BLOCK_RULES_ID  = 'consentinel-block-rules';
	const BLOCKER_ID      = 'consentinel-blocker';
	const EMBED_TEXT_ID   = 'consentinel-embed-text';

	/** The ids pin_inline_attrs() defends. Ours only — never another plugin's. */
	const INLINE_SCRIPT_IDS = [ self::CONSENT_MODE_ID, self::BLOCK_RULES_ID, self::EMBED_TEXT_ID, self::BLOCKER_ID ];

	public function hooks(): void {
		// Bridged frontend (spec 2026-07-24-bridged-frontend-design.md §1):
		// a validated PUBLISHED Cloud config switches this site to the Cloud
		// bundle — one banner, one blocker, Cloud's. Empty config (unbridged,
		// or bridged-but-unpublished) takes the local path below, unchanged —
		// the registration pin in dev/tests/test-frontend-bridge.php enforces
		// byte-identical registration for that case.
		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) && [] !== Bridge::config() ) {
			$this->bridge_hooks();
			return;
		}
		// PHP_INT_MAX so this is the last word on the inline tags' attributes,
		// after any "defer parsing of JavaScript" plugin has had its say.
		// Registered BEFORE the emissions below, because both fire inside
		// wp_head and a filter added later would not apply to them.
		add_filter( 'wp_inline_script_attributes', [ $this, 'pin_inline_attrs' ], PHP_INT_MAX );
		add_action( 'wp_head', [ $this, 'inject_consent_mode' ], 0 ); // before GTM/gtag and the blocker
		add_action( 'wp_head', [ $this, 'inject_blocker' ], 1 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		// Server-side gating of ENQUEUED tracker scripts. The browser never
		// fetches a <script type="text/plain">, so unlike the client-side
		// blocker this stops the loader request itself — the one thing a
		// MutationObserver structurally cannot win (it is delivered as a
		// microtask, after the parser has already started the fetch).
		add_filter( 'script_loader_tag', [ $this, 'gate_enqueued_script' ], 10, 3 );
		// Stylesheet-delivered trackers (font/icon CDNs) and the resource hints
		// that contact them before any stylesheet loads. Neither is reachable by
		// the client-side blocker on ANY platform — the CSS pipeline has no JS
		// interception point — so this is server-side or nowhere. `always` mode
		// only for stylesheets; see gate_enqueued_style()'s docblock.
		add_filter( 'style_loader_tag', [ $this, 'gate_enqueued_style' ], 10, 3 );
		// PHP_INT_MAX, not 10 — see filter_resource_hints()'s docblock. Core
		// seeds the preconnect relation EMPTY, so every entry arrives from some
		// other plugin's callback; running at 10 filtered a list those plugins
		// had not contributed to yet.
		add_filter( 'wp_resource_hints', [ $this, 'filter_resource_hints' ], PHP_INT_MAX, 2 );
		// Step 2 (opt-in): the same gating applied to the whole rendered page,
		// for tracker tags PRINTED directly rather than enqueued. Priority 0 so
		// our buffer is the outermost one and its callback therefore sees the
		// final HTML, after any inner buffer has had its say.
		add_action( 'template_redirect', [ $this, 'start_output_gating' ], 0 );
		add_action( 'wp_footer', [ $this, 'render_banner' ], 99 );
		add_shortcode( 'consentinel_preferences', [ $this, 'preferences_shortcode' ] );
		add_shortcode( 'consentinel_do_not_sell', [ $this, 'dns_shortcode' ] );
		add_shortcode( 'consentinel_withdraw', [ $this, 'withdraw_shortcode' ] );
	}

	/**
	 * Bridged registration set. The bundle owns banner UI, client-side
	 * blocking, Consent Mode, and consent recording; the plugin keeps the two
	 * things only a server can do — first-position snippet emission and
	 * server-side tag gating (script_loader_tag + optional output buffer),
	 * now fed by Cloud's published blockRules (see block_rules()).
	 * Shortcodes stay: their data-cg-action buttons are handled by the
	 * bundle's document-level listener, unchanged markup.
	 */
	protected function bridge_hooks(): void {
		add_action( 'wp_head', [ $this, 'inject_bridge_snippet' ], 0 );
		add_filter( 'script_loader_tag', [ $this, 'gate_enqueued_script' ], 10, 3 );
		// Same reasoning as the local set, and it matters MORE here: on a bridged
		// site the restorer is Cloud's bundle, which has no <link> handling
		// either, so `always` remains the only safe stylesheet mode.
		add_filter( 'style_loader_tag', [ $this, 'gate_enqueued_style' ], 10, 3 );
		// PHP_INT_MAX for the same reason as the local set, and it is the live
		// case that exposed the defect: slistudios.com is bridged.
		add_filter( 'wp_resource_hints', [ $this, 'filter_resource_hints' ], PHP_INT_MAX, 2 );
		add_action( 'template_redirect', [ $this, 'start_output_gating' ], 0 );
		add_shortcode( 'consentinel_preferences', [ $this, 'preferences_shortcode' ] );
		add_shortcode( 'consentinel_do_not_sell', [ $this, 'dns_shortcode' ] );
		add_shortcode( 'consentinel_withdraw', [ $this, 'withdraw_shortcode' ] );
		// Optimizer opt-outs (bridge design "Snippet emission"): the inline
		// data-* attributes cover Rocket Loader + Hummingbird; these filters
		// cover WP Rocket's delay/exclude lists and LiteSpeed. Matched on the
		// stable /bundles/s/cs_ URL fragment.
		add_filter( 'rocket_delay_js_exclusions', [ $this, 'optimizer_exclusions' ] );
		add_filter( 'rocket_exclude_js', [ $this, 'optimizer_exclusions' ] );
		add_filter( 'litespeed_optimize_js_excludes', [ $this, 'optimizer_exclusions' ] );
		// PHP_INT_MAX so these run AFTER every other filter on the tag and the
		// src — including gate_enqueued_script() at 10. See their docblocks:
		// both close a hole that only exists because the bundle is now an
		// enqueued handle rather than an echoed string.
		add_filter( 'script_loader_tag', [ $this, 'pin_bundle_tag' ], PHP_INT_MAX, 2 );
		add_filter( 'script_loader_src', [ $this, 'pin_bundle_src' ], PHP_INT_MAX, 2 );
	}

	/**
	 * The Cloud bundle — FIRST SYNCHRONOUS SCRIPT on the page.
	 *
	 * ===========================================================================
	 * WHAT IS FIXED HERE, AND WHAT IS NOT
	 * ===========================================================================
	 * FIXED, and it is the product claim: this tag is emitted at `wp_head`
	 * priority 0, ahead of everything. The bundle patches
	 * fetch/XHR/sendBeacon/createElement before any tracker can run, and
	 * anything above it is unblocked. Do not reorder it, do not move it to the
	 * footer, and never give it `async` or `defer`.
	 *
	 * NOT fixed, and this changed in 0.2.77: HOW the tag is produced. It used
	 * to be an `echo` of a string literal, and this docblock used to say
	 * enqueueing was "not negotiable". That reasoning was sound but incomplete
	 * — it described `wp_enqueue_script()` plus core's default printing, which
	 * does not run until `wp_print_head_scripts` at `wp_head` priority 9, where
	 * any plugin printing at 1-8 would land above us.
	 *
	 * `wp_print_scripts( $handle )` is not that path. It prints a named handle
	 * IMMEDIATELY, wherever it is called — so calling it here emits the tag at
	 * the same byte position the echo did, through core's WP_Scripts machinery
	 * instead of a string. WordPress.org's review flagged the echoed tag under
	 * the "use wp_enqueue commands" guideline (2026-08-24); this satisfies it
	 * without conceding a single byte of position.
	 *
	 * Once printed, WP_Scripts marks the handle done, so wp_print_head_scripts
	 * at priority 9 does not emit it a second time.
	 *
	 * Registering INSIDE this callback is deliberate: the `wp_enqueue_scripts`
	 * action fires at `wp_head` priority 1, i.e. AFTER us, so registration
	 * cannot live there. wp_scripts() instantiates WP_Scripts lazily and the
	 * _doing_it_wrong guard fires only before `init`, which `wp_head` is long
	 * past.
	 *
	 * $ver is null, NOT false. null prints no `?ver=` at all; false prints
	 * core's default version. The bundle URL already carries a per-publish
	 * content hash in its path, and a query string would hand back exactly the
	 * stale-cache problem Asset_Version exists to solve.
	 *
	 * The three optimizer opt-out attributes (Cloudflare Rocket Loader, WP
	 * Rocket, Hummingbird) are re-added by pin_bundle_tag(), which also strips
	 * async/defer if another plugin's filter added them — see its docblock.
	 */
	public function inject_bridge_snippet(): void {
		$config = Bridge::config();
		if ( empty( $config['bundleUrl'] ) || ! is_string( $config['bundleUrl'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- $ver is null DELIBERATELY. The sniff's concern is browser caching of a stale script; this URL is Cloud's and already carries a per-publish content hash in its PATH, so it is a new URL on every publish and cannot go stale. Appending ?ver= would instead bust that CDN cache on every unrelated plugin update, and is stripped outright by the query-string-removing "optimizers" this plugin already works around.
		wp_register_script( self::BUNDLE_HANDLE, $config['bundleUrl'], [], null, false );
		wp_enqueue_script( self::BUNDLE_HANDLE );
		wp_print_scripts( self::BUNDLE_HANDLE );
	}

	/**
	 * Re-add the optimizer opt-outs, and refuse async/defer on the bundle.
	 *
	 * ===========================================================================
	 * THIS IS STRICTLY STRONGER THAN THE ECHO IT REPLACES
	 * ===========================================================================
	 * The echoed tag carried `data-cfasync="false" data-no-defer
	 * data-no-minify` inline and had NO defence against `script_loader_tag` —
	 * it simply was not reachable through it. An enqueued handle is, and
	 * "defer parsing of JavaScript" plugins (Async JavaScript, Perfmatters, and
	 * several others) hook exactly that filter to add `defer` or `async` to
	 * handles by name. Either attribute on this tag ends the
	 * first-synchronous-script guarantee silently: the banner still appears,
	 * and trackers that ran before the bundle loaded were never blocked.
	 *
	 * So this runs at PHP_INT_MAX — after every other filter — and strips them.
	 *
	 * NEVER SUBSTRING-MATCH async/defer. The plugin's own opt-out attribute is
	 * literally named `data-no-defer`, and `\bdefer\b` matches it because the
	 * hyphen is a word boundary. That trap already cost a release: it made
	 * html_check report `defer` on correctly-installed bridged sites and flag
	 * them as CIPA-exposed. Match attribute NAMES, anchored on the whitespace
	 * that must precede an attribute.
	 *
	 * @param string $tag    The full <script> tag.
	 * @param string $handle Script handle being filtered.
	 * @return string
	 */
	public function pin_bundle_tag( $tag, $handle ) {
		if ( self::BUNDLE_HANDLE !== $handle || ! is_string( $tag ) || '' === $tag ) {
			return $tag;
		}
		$tag = self::strip_async_defer( $tag );
		foreach ( [ 'data-cfasync="false"', 'data-no-defer', 'data-no-minify' ] as $attr ) {
			$name = explode( '=', $attr, 2 )[0];
			if ( ! preg_match( '#\s' . preg_quote( $name, '#' ) . '(?=[\s/>=])#i', $tag ) ) {
				$tag = (string) preg_replace( '#<script\b#i', '<script ' . $attr, $tag, 1 );
			}
		}
		return $tag;
	}

	/**
	 * Remove `async` and `defer` ATTRIBUTES from a script tag.
	 *
	 * Two passes, and the split between them is the whole point.
	 *
	 * The VALUED form (`defer="defer"`) is safe to strip across the whole tag:
	 * a bare word sitting inside some other attribute's value is never followed
	 * by `=` and a quoted string.
	 *
	 * The BARE form (`defer`) is not. `<script data-x="a defer b">` contains
	 * whitespace-then-`defer`-then-whitespace inside a VALUE, and a naive strip
	 * silently corrupts that attribute. So the tag is split on quoted segments
	 * and only the parts between them are rewritten.
	 *
	 * `data-no-defer` survives both passes because the character before `defer`
	 * is a hyphen, not whitespace — which is the entire reason this matches
	 * attribute names anchored on leading whitespace rather than using `\b`.
	 * `\bdefer\b` DOES match `data-no-defer`, and that already shipped once.
	 */
	protected static function strip_async_defer( string $tag ): string {
		$tag = (string) preg_replace(
			'#\s+(?:async|defer)\s*=\s*("[^"]*"|\'[^\']*\')#i',
			'',
			$tag
		);

		$parts = preg_split( '#("[^"]*"|\'[^\']*\')#', $tag, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $tag; // Never leave the tag half-processed on a preg failure.
		}
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				continue; // Odd indices are the captured quoted values.
			}
			$parts[ $i ] = (string) preg_replace( '#\s+(?:async|defer)(?=[\s/>]|$)#i', '', $part );
		}
		return implode( '', $parts );
	}

	/**
	 * Pin the bundle's src back to the paired Cloud config.
	 *
	 * `script_loader_src` is the other filter an enqueued handle newly passes
	 * through, and a rewrite here is the worst failure in the plugin: a mangled
	 * URL means NO banner and NO blocking, with nothing erroring anywhere. The
	 * realistic risk is low — optimizers combine same-origin local files and
	 * this is an absolute cross-origin URL — but "low risk, silent, total" is
	 * the exact profile this codebase keeps getting caught by, so it is closed
	 * rather than argued about.
	 *
	 * @param string $src    Script source URL.
	 * @param string $handle Script handle being filtered.
	 * @return string
	 */
	public function pin_bundle_src( $src, $handle ) {
		if ( self::BUNDLE_HANDLE !== $handle ) {
			return $src;
		}
		$config = Bridge::config();
		if ( empty( $config['bundleUrl'] ) || ! is_string( $config['bundleUrl'] ) ) {
			return $src;
		}
		return $config['bundleUrl'];
	}

	/** Exclusion-list filter shared by every optimizer that takes one. */
	public function optimizer_exclusions( $list ): array {
		$list   = is_array( $list ) ? $list : [];
		$list[] = '/bundles/s/cs_';
		return $list;
	}

	/**
	 * Resolve a front-end asset to a URL whose CACHE KEY changes with the
	 * plugin version, without relying on a `?ver=` query string.
	 *
	 * WHY THIS EXISTS. WordPress busts asset caches with `?ver=`, and a great
	 * many "performance" plugins strip query strings from static resources —
	 * advice inherited from proxies that once refused to cache such URLs. The
	 * stripping is site-wide and affects every plugin on the site, ours
	 * included. Once stripped, `…/assets/js/banner.js` is a PERMANENT cache
	 * key: a CDN or browser copy taken before an update is served forever, so
	 * a visitor runs old JavaScript against freshly-rendered HTML.
	 *
	 * That is not hypothetical and it is not cosmetic. Two live sites served a
	 * pre-0.2.58 banner.js for weeks under Cloudflare `max-age` of 30 days and
	 * ONE YEAR respectively. Their HTML rendered the banner's × as
	 * data-cg-action="dismiss" (correct, post-A8), while the cached JS predated
	 * the `dismiss` branch — so the click matched no branch in the delegated
	 * handler and fell through in silence. The × did nothing, on a control
	 * whose entire job is to let a visitor close the banner. No console error,
	 * no failed request, nothing for an operator to notice.
	 *
	 * A version-stamped PATH cannot be stripped, so the release build stages a
	 * copy at `assets/<type>/<version>/<file>` and this returns that URL when
	 * it exists. A browser cannot hold a stale copy of a URL that did not
	 * exist before the release.
	 *
	 * FAILURE DIRECTION IS DELIBERATE. When the staged copy is absent — a git
	 * checkout, a symlinked dev install, a zip built without running
	 * `dev/bin/stage-assets.php` — this falls back to the unversioned path
	 * WITH `?ver=`, i.e. exactly today's behaviour. It degrades to the old bug,
	 * never to a 404, because a 404 here means no banner and no blocking at
	 * all: far worse than the problem being fixed. Asset_Version surfaces the
	 * fallback in wp-admin so it cannot go unnoticed.
	 *
	 * @param string $relative Plugin-relative asset path, e.g. `assets/js/banner.js`.
	 * @param string $version  Version to stamp into the path.
	 * @param string $dir      Filesystem base (CONSENTINEL_DIR in production).
	 * @param string $url      URL base (CONSENTINEL_URL in production).
	 * @return array{0:string,1:string|null} URL, and the $ver argument to pass
	 *                                       to wp_enqueue_*: null when the path
	 *                                       already carries the version.
	 */
	public static function asset_ref( string $relative, string $version, string $dir, string $url ): array {
		$staged = self::staged_path( $relative, $version );

		// Injected so tests can point at a fixture tree instead of writing
		// into the plugin during a test run.
		if ( '' !== $staged && file_exists( $dir . $staged ) ) {
			// NOT false. wp_enqueue_script()'s $ver treats null as "add no
			// version" and false as "add WordPress's own version" — passing
			// false here would append `?ver=6.x` to a URL that already carries
			// the version, re-introducing a query string for no benefit.
			return [ $url . $staged, null ];
		}

		return [ $url . $relative, $version ];
	}

	/**
	 * Where the release build stages a version-stamped copy of an asset.
	 * `assets/js/banner.js` → `assets/js/<version>/banner.js`.
	 *
	 * Returns '' for anything that is not a plain file under a single
	 * subdirectory of `assets/`, so a caller cannot smuggle traversal or an
	 * absolute path into an enqueued URL. Shared with dev/bin/stage-assets.php
	 * through the test suite, which asserts both agree.
	 *
	 * @param string $relative Plugin-relative asset path.
	 * @param string $version  Version to stamp into the path.
	 * @return string Plugin-relative staged path, or '' when $relative is not stageable.
	 */
	public static function staged_path( string $relative, string $version ): string {
		// The version is interpolated directly, with no pattern to constrain
		// it, so it is checked separately. A separator here would escape the
		// assets tree entirely.
		if ( '' === $version || strpos( $version, '/' ) !== false || strpos( $version, '\\' ) !== false ) {
			return '';
		}

		// Both segments must START with an alphanumeric. That is what rejects
		// `.` and `..` as a filename — and it is the whole reason this is a
		// pattern rather than a strpos() check for "..": `assets/js/.` contains
		// no "..", so a substring guard passes it through and the result names a
		// DIRECTORY. An earlier revision had exactly that hole, and its
		// traversal tests did not catch it because the inputs they used
		// (`assets/js/../../evil.js`, an embedded null byte) carry extra slashes
		// or out-of-class bytes and so were already refused by the pattern —
		// the guard being tested was never the thing doing the work. Mutation
		// testing found it; the fixtures below now distinguish it.
		if ( ! preg_match( '#^assets/([a-z0-9][a-z0-9_-]*)/([a-z0-9][a-z0-9._-]*)$#', $relative, $m ) ) {
			return '';
		}

		return 'assets/' . $m[1] . '/' . $version . '/' . $m[2];
	}

	public function enqueue(): void {
		// No banner markup is rendered in a builder canvas, so its script and
		// stylesheet have nothing to act on. Loading them anyway would put the
		// banner's CSS into the editor, where it can affect the layout being
		// designed.
		if ( self::is_builder_editor() ) {
			return;
		}

		list( $css_url, $css_ver ) = self::asset_ref(
			'assets/css/banner.css',
			CONSENTINEL_VERSION,
			CONSENTINEL_DIR,
			CONSENTINEL_URL
		);
		wp_enqueue_style( 'consentinel', $css_url, [], $css_ver );

		list( $js_url, $js_ver ) = self::asset_ref(
			'assets/js/banner.js',
			CONSENTINEL_VERSION,
			CONSENTINEL_DIR,
			CONSENTINEL_URL
		);
		wp_enqueue_script( 'consentinel', $js_url, [], $js_ver, true );

		wp_localize_script( 'consentinel', 'ConsentinelData', $this->boot_data() );
	}

	/**
	 * The blocker is inlined at the very top of <head> so it runs before any
	 * third-party scripts try to register themselves. It rewrites
	 * <script type="text/plain" data-consent="<category>"> into real scripts
	 * once a matching consent is recorded, and intercepts the network paths a
	 * tracker uses — dynamically-created script src, fetch, XMLHttpRequest,
	 * navigator.sendBeacon and Image pixels, with a MutationObserver backstop —
	 * so non-consented categories can't transmit.
	 *
	 * Note: it does NOT patch document.cookie; it only reads it to resolve the
	 * current consent state. Cookies already written by a tracker are not
	 * removed when consent is withdrawn.
	 */
	/**
	 * Google Consent Mode v2. Emitted as early as possible in <head> — before
	 * GTM / gtag.js load — so Google receives a consent state from the first
	 * tag call. Defaults every ad/analytics bucket to "denied" (only
	 * security_storage granted); banner.js fires the matching `consent update`
	 * once a choice is applied. Runs independently of auto_block. See
	 * pushConsentMode() in banner.js for the category → bucket mapping.
	 */
	public function inject_consent_mode(): void {
		if ( empty( Settings::get( 'google_consent_mode' ) ) ) {
			return;
		}
		$js = "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}\n"
			. "gtag('consent','default',{ad_storage:'denied',analytics_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',functionality_storage:'denied',personalization_storage:'denied',security_storage:'granted',wait_for_update:500});\n"
			. "gtag('set','ads_data_redaction',true);";
		wp_print_inline_script_tag( $js, [ 'id' => self::CONSENT_MODE_ID ] );
	}

	/**
	 * Is blocking active for THIS request?
	 *
	 * Extracted so `inject_blocker()` and `gate_enqueued_script()` can never
	 * disagree, because disagreement in one direction is destructive: the
	 * server-side gate rewrites a tracker to `type="text/plain"`, and the ONLY
	 * thing that ever turns it back into a running script is the client-side
	 * blocker's activate(). Gate without injecting the blocker and the tracker
	 * is dead permanently — not blocked-until-consent, just dead. The reverse
	 * (inject but don't gate) is merely the pre-existing behaviour.
	 *
	 * Live-check passthrough: the admin-triggered scanner fetches the site's
	 * own pages to verify which trackers actually render. Skipping blocking for
	 * those requests lets it see what an opted-in visitor would see. Admitted
	 * only against a secret the scanner minted for the run in flight — see
	 * scanner_passthrough_authorized().
	 */
	protected function blocking_active(): bool {
		if ( empty( Settings::get( 'auto_block' ) ) ) {
			return false;
		}
		if ( $this->scanner_passthrough_authorized() ) {
			// THIS RESPONSE MUST NEVER BE CACHED, and the need is NEW as of
			// 0.2.74. Before the secret, the passthrough never actually fired
			// in production (the live check fetches the site's public
			// hostname, so REMOTE_ADDR was never loopback) — so no unblocked
			// response was ever generated. Now it genuinely fires, and
			// run_live_check() requests up to 25 of the site's own URLs with
			// all five enforcement paths OFF, carrying whatever cache headers
			// the site normally sends. bizproweb.net sends max-age=604800.
			//
			// A cache that keys on the full URL stores those under a
			// single-use secret nobody will request again, which is harmless.
			// A cache that strips or ignores query strings stores an UNBLOCKED
			// page under the clean URL and serves it to real visitors — every
			// tracker firing pre-consent, site-wide, silently, for as long as
			// the TTL. That is the product's core failure, caused by its own
			// scanner, so it is not left to the caching layer to get right.
			//
			// This is NOT the DONOTCACHEPAGE/Vary pattern that
			// test-jurisdiction-cache.php forbids. That one keyed cacheability
			// on an ATTACKER-SUPPLIED header, handing any stranger the power
			// to make every URL uncacheable. This fires only for a request
			// that has already proven it holds a 256-bit secret this server
			// minted seconds ago, so no visitor can trigger it at all.
			nocache_headers();
			return false;
		}
		// Builder editing canvas. Enforcement there protects nobody — the canvas
		// is served only to a logged-in user who can edit posts, never to a
		// visitor — while actively breaking the editor: a catalog tracker
		// delivered as an embed is gated like any other, and `gmaps` matches the
		// `output=embed` URL Elementor's Google Maps widget generates, so the
		// widget previewed as blocked in the very editor used to place it.
		//
		// THIS IS THE RIGHT PLACE FOR IT, and the only one. Every enforcement
		// path in this class routes through here — inject_blocker(),
		// gate_enqueued_script(), gate_enqueued_style(), the resource-hint
		// filter, and the output-buffer rewrite — so adding the check to the call
		// sites instead would be five copies of one decision, and the copies
		// would drift. It also matches the passthrough above exactly in shape: a
		// per-request bypass, admitted only behind a trust check that a visitor
		// cannot satisfy (loopback IP there, edit_posts capability here).
		//
		// ACCEPTED CONSEQUENCE, stated because it is a real behaviour change and
		// not only a fix: trackers now load normally in the canvas, so an
		// operator's own Elementor sessions can register in their analytics. That
		// is a data-quality annoyance in their own property, not third-party
		// exposure, and it is the direct cost of having embeds render while
		// editing. The live page is untouched.
		if ( self::is_builder_editor() ) {
			return false;
		}
		return true;
	}

	public function inject_blocker(): void {
		if ( ! $this->blocking_active() ) {
			return;
		}
		// Domain-based blocking rules are inlined just before the blocker so
		// it can enforce them immediately (it runs before banner.js localizes
		// its data). The blocker reads window.ConsentinelBlockRules.
		//
		// THIS USED TO CARRY THE PLUGIN'S LAST EscapeOutput SUPPRESSION, and
		// the reason it no longer needs one is worth keeping: the payload is
		// handed to a core API instead of echoed, so there is no unescaped
		// output for the sniff to see.
		//
		// esc_* REMAINS THE WRONG TOOL HERE, which is why the fix was to change
		// the emission rather than to wrap the value. esc_html()/esc_js()
		// neutralize <, >, &, ", ' inside a string being interpolated into
		// markup. $rules is not that: it is a JSON document from
		// wp_json_encode() with JSON_HEX_TAG|AMP|QUOT|APOS, so every one of
		// those characters is ALREADY a \uXXXX escape at the JSON layer.
		// Escaping it a second time re-encodes those escapes and hands the
		// blocker a string that is no longer valid JSON —
		// `window.ConsentinelBlockRules = <corrupt>` throws, the assignment
		// never completes, and every domain-block rule on the site silently
		// stops enforcing. wp_print_inline_script_tag() does not touch the
		// body, so the payload arrives intact.
		//
		// What makes the value safe is the ENCODING, and the encoding alone:
		// JSON_HEX_TAG|AMP|QUOT|APOS make it tag-safe by construction — it
		// cannot contain a literal `<`, `&`, `"` or `'` that could close the
		// surrounding <script> early — whatever the content turns out to be.
		//
		// THAT DISTINCTION MATTERS, because an earlier version of this comment
		// also claimed the CONTENT was safe by provenance: "catalog-derived and
		// validated, never user-authored or request-derived." That is false on
		// a bridged site. block_rules() returns Cloud's published `blockRules`
		// VERBATIM (see its own branch below), so the content is authored on a
		// remote server, not from the local catalog. It is structurally
		// validated there — id/category/domains type-checked, every domain
		// strval'd — and the JSON flags carry the encoding safety on their own,
		// so the conclusion was right and the reasoning was not. Do not
		// reintroduce a provenance argument here; the flags are the guarantee.
		$rules = wp_json_encode( $this->block_rules(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS );
		wp_print_inline_script_tag( 'window.ConsentinelBlockRules=' . $rules . ';', [ 'id' => self::BLOCK_RULES_ID ] );
		// The blocked-embed placeholder's text. Its OWN tag, deliberately: The
		// block-rules tag is parsed as `ConsentinelBlockRules=<json>;` by tests
		// and by anyone debugging a live page, and a second assignment in the
		// same body turns that payload into something no longer JSON. Same
		// encoding guarantee as the rules above.
		$embed = wp_json_encode( $this->embed_placeholder_text(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS );
		wp_print_inline_script_tag( 'window.ConsentinelEmbedText=' . $embed . ';', [ 'id' => self::EMBED_TEXT_ID ] );
		// STILL INLINE, and that part is not negotiable: the blocker must run
		// before any tracker, and an external script adds a round trip an
		// optimizer can defer. What changed is the EMISSION — core's own
		// inline-script API instead of echo + readfile, which is what
		// WordPress.org's guidance asks for and what removes the last two
		// suppressions on this path.
		//
		// file_get_contents(), not readfile(), because the API takes a string.
		// It reads exactly one fixed path shipped inside this plugin —
		// CONSENTINEL_DIR . 'assets/js/blocker.js', no request input, no user
		// input, no variable segment — so there is nothing for WP_Filesystem
		// to abstract and nothing for a hostile input to steer.
		//
		// FAILS OPEN TO NOTHING, DELIBERATELY. If the read fails, no blocker
		// tag is printed at all. That is the correct direction: an empty
		// <script> would leave the page looking gated while nothing enforced,
		// and gate_enqueued_script() rewrites trackers to type="text/plain"
		// that ONLY the blocker restores — so emitting a broken blocker kills
		// those trackers permanently instead of blocking them until consent.
		$blocker = file_get_contents( CONSENTINEL_DIR . 'assets/js/blocker.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fixed path inside this plugin's own install; no request input and no variable path segment, so there is nothing for WP_Filesystem to abstract.
		if ( is_string( $blocker ) && '' !== $blocker ) {
			wp_print_inline_script_tag( $blocker, [ 'id' => self::BLOCKER_ID ] );
		}
	}

	/**
	 * Keep the three inline consent scripts synchronous and executable.
	 *
	 * WHY THIS EXISTS AT ALL. Converting the echoes to
	 * wp_print_inline_script_tag() — the core API the WordPress.org review asks
	 * for — newly routes their attributes through `wp_inline_script_attributes`,
	 * which is exactly where "defer parsing of JavaScript" plugins operate. A
	 * deferred or `text/plain`-typed blocker is blocking silently OFF: the
	 * banner still renders, and every tracker that ran first was never gated.
	 * The echoed tags were not reachable through that filter; these are, so the
	 * hole has to be closed in the same change that opens it.
	 *
	 * This mirrors pin_bundle_tag() exactly — last word at PHP_INT_MAX, scoped
	 * to our own ids so no other plugin's inline script is touched.
	 *
	 * `type` is unset rather than forced: core re-adds `text/javascript` only
	 * when the theme lacks html5 script support, which is harmless, while a
	 * filter rewriting it to `text/plain` is not.
	 *
	 * @param array $attributes Attributes for the inline script tag.
	 * @return array
	 */
	public function pin_inline_attrs( $attributes ): array {
		$attributes = is_array( $attributes ) ? $attributes : [];
		if ( ! in_array( $attributes['id'] ?? '', self::INLINE_SCRIPT_IDS, true ) ) {
			return $attributes;
		}
		unset( $attributes['defer'], $attributes['async'], $attributes['type'] );
		return $attributes;
	}

	/**
	 * Is this request the live-check scanner, provably?
	 *
	 * WHAT THIS REPLACED, AND WHY. The passthrough used to be admitted on
	 * `REMOTE_ADDR` being 127.0.0.1 or ::1. That is not a secret and it is not
	 * a property of the requester — it is a property of the network path — so
	 * it failed in both directions at once:
	 *
	 *   · TOO PERMISSIVE. Where PHP sits behind a same-host reverse proxy,
	 *     every visitor presents a loopback address. Cloudflare Tunnel is the
	 *     live case (cloudflared dials the origin over 127.0.0.1 and does not
	 *     rewrite REMOTE_ADDR); hand-rolled Varnish or nginx in front of Apache
	 *     without mod_remoteip is the classic one. On those sites appending
	 *     `?consentinel_passthrough=1` turned off the blocker injection, both
	 *     enqueue gates, the resource-hint filter and the output buffer — for
	 *     an unauthenticated stranger, by typing, with nothing logged. The
	 *     banner still rendered and consent still recorded, so the page looked
	 *     correct in a browser, in wp-admin, and in the consent log.
	 *   · TOO STRICT. In the ordinary case the live check fetches this site's
	 *     PUBLIC hostname, so REMOTE_ADDR is the server's own public IP and the
	 *     passthrough never applied — the scanner had been reading gated HTML.
	 *
	 * A minted secret answers both, because it is a property of the requester.
	 * The sibling branch below (is_builder_editor) already worked this way,
	 * gating on an `edit_posts` capability no visitor can satisfy; this brings
	 * the passthrough up to the same standard the comment there already
	 * claimed for it.
	 *
	 * Fails CLOSED: no run in flight, no transient, empty or mismatched value
	 * all mean blocking stays ON.
	 */
	protected function scanner_passthrough_authorized(): bool {
		// is_string() BEFORE anything reads the value. `?consentinel_passthrough[]=x`
		// makes this an array, and sanitize_key() on an array is a TypeError on
		// PHP 8 — a fatal on every front-end request, produced by an
		// unauthenticated stranger typing a URL. (The previous shape cast to
		// string instead, which emitted an "Array to string conversion" warning;
		// on an install with display_errors on that is OUTPUT, from
		// template_redirect priority 0, i.e. before headers.) Either way the
		// type check has to come first, so it is a condition here rather than a
		// separate read.
		if ( ! isset( $_GET['consentinel_passthrough'] ) || ! is_string( $_GET['consentinel_passthrough'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the value IS the credential, compared with hash_equals() against a server-minted secret below; a nonce would be a second, weaker check.
			return false;
		}

		// SANITIZED AT THE READ, and lossless for a real secret — the previous
		// comment here claimed "sanitizing would alter the bytes being
		// compared", which was false for this sanitizer and this secret.
		// Scanner::mint_passthrough_secret() produces bin2hex( random_bytes( 32 ) ),
		// i.e. 64 characters of [0-9a-f]; sanitize_key() lowercases and keeps
		// [a-z0-9_-], so a valid secret round-trips byte-for-byte.
		//
		// STATED PRECISELY, BECAUSE THE OBVIOUS HALF-TRUTH IS TEMPTING:
		// sanitizing cannot turn a match into a MISS, but it CAN turn a miss
		// into a MATCH — sanitize_key() lowercases, so `?…=<SECRET IN CAPS>`
		// is accepted, and it strips, so a secret with punctuation spliced
		// through it is stripped back down to the secret and accepted too.
		// The accepted input set is therefore wider than the minted alphabet.
		//
		// That widening is ACCEPTED, and here is why it costs nothing: every
		// accepted variant still requires the attacker to supply all 64 correct
		// hex nibbles. Case freedom on the six letters a–f does not reduce the
		// 16^64 they have to guess, and the secret is per-run and expires in 60
		// seconds. Anyone who can produce a variant already holds the secret,
		// and holding it is the whole win. Narrowing the set back would mean
		// comparing the RAW value against its own sanitized form, which
		// reintroduces exactly the unsanitized read this change removed, to
		// defend against nothing.
		//
		// dev/tests/test-passthrough-auth.php §6 asserts all of it, including
		// the two laundering cases — recorded as deliberate behavior so the
		// next reader does not discover them by accident.
		$candidate = sanitize_key( wp_unslash( $_GET['consentinel_passthrough'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see the credential note above.

		if ( '' === $candidate ) {
			return false;
		}

		return Scanner::passthrough_secret_matches( $candidate );
	}

	/**
	 * Rewrite an enqueued tracker's <script> tag to `type="text/plain"` so the
	 * browser never fetches or executes it, tagging it for the blocker's
	 * existing activation path to restore on consent.
	 *
	 * WHY THIS EXISTS. The client-side blocker patches document.createElement,
	 * fetch, XHR, sendBeacon and Image — everything a tracker does from
	 * JavaScript. It cannot stop the browser fetching a <script src> that is
	 * already in the HTML: the parser starts that request inside the same task
	 * that inserts the element, and the MutationObserver backstop is a
	 * microtask, so it arrives after the request is already in flight. It wins
	 * the race to prevent EXECUTION and loses the race to prevent the REQUEST.
	 * Rewriting the tag before it is ever sent wins both, because a non-
	 * executable type means the browser never requests the file at all.
	 *
	 * SCOPE: enqueued scripts only (wp_enqueue_script — recognisable in the
	 * output by `id="<handle>-js"`). Tags a plugin prints directly into wp_head
	 * — Beehive's gtag loader is the live example on both founding sites — do
	 * NOT pass through this filter and need the output-buffer rewrite, which is
	 * deliberately not built yet. Cloudflare's edge injections (/cdn-cgi/) are
	 * added after PHP finishes and are unreachable from here by construction.
	 *
	 * PARITY: matching mirrors ruleForUrl() in assets/js/blocker.js exactly —
	 * plain substring containment against the same catalog domains, from the
	 * same block_rules() the blocker is handed. Not host parsing: if the two
	 * used different matching, a tracker could be gated by one layer and not
	 * the other, which is the blocker-parity failure this shares a rule set to
	 * avoid. block_rules() already drops `never` mode, so anything it returns
	 * is meant to be enforced.
	 */
	public function gate_enqueued_script( $tag, $handle, $src ) {
		if ( ! is_string( $tag ) || ! is_string( $src ) || $src === '' ) {
			return $tag;
		}
		if ( is_admin() || ! $this->blocking_active() ) {
			return $tag;
		}
		// Never gate our own assets — banner.js is what restores everything
		// else, so neutralizing it would strand every gated tracker forever.
		if ( is_string( $handle ) && strpos( $handle, 'consentinel' ) === 0 ) {
			return $tag;
		}
		// Already inert (another plugin's gating, or a second pass over the
		// same tag). Re-tagging could overwrite someone else's data-consent.
		if ( preg_match( '#type\s*=\s*(["\'])\s*text/plain\s*\1#i', $tag ) ) {
			return $tag;
		}

		$rule = $this->rule_for_url( $src );
		if ( $rule === null ) {
			return $tag;
		}
		return $this->neutralize_script_tag( $tag, $rule );
	}

	/**
	 * Relations that cause the browser to open a connection before anything is
	 * actually needed. `prerender` and friends are deliberately absent — we only
	 * touch hints whose pre-consent side effect is contacting the vendor.
	 */
	const CONNECTING_HINTS = [ 'dns-prefetch', 'preconnect', 'prefetch', 'preload' ];

	/**
	 * Drop resource hints pointing at a tracker we gate.
	 *
	 * A `preconnect` or `dns-prefetch` to a font CDN leaks the visitor's IP to
	 * that vendor BEFORE the stylesheet is even requested, so gating the tag
	 * alone would not stop it. Measured on slistudios.com 2026-07-30: hints to
	 * both `fonts.googleapis.com` and `fonts.gstatic.com` sat in the head while
	 * the site's config said to block those trackers.
	 *
	 * Applies to ANY ruled tracker, `until` as well as `always`, and never
	 * restores the hint. That is deliberate and needs no restore path: a hint is
	 * a performance optimization, not functionality — dropping it costs a few ms
	 * on the post-consent load and removes a pre-consent transmission. There is
	 * nothing to promote, so unlike a gated tag this cannot strand anything.
	 *
	 * WP passes each entry as either a bare URL string or an array with an
	 * 'href' key; both shapes are handled, and the result is reindexed because
	 * the caller treats it as a list.
	 *
	 * REGISTERED AT PHP_INT_MAX, AND THE PRIORITY IS THE WHOLE FIX. 0.2.61
	 * registered this at the default 10 and shipped a hole: measured on
	 * slistudios.com 2026-07-30, four RULED hosts were still contacted
	 * pre-consent via `<link rel="preconnect">` — fonts.googleapis.com,
	 * fonts.gstatic.com, cdn.pagesense.io, static.cloudflareinsights.com.
	 *
	 * The callback was fine; the same page proved it. Core seeds
	 * `'dns-prefetch' => wp_dependencies_unique_hosts()`, so the enqueued style
	 * host fonts.googleapis.com was necessarily in that array — and it was
	 * correctly REMOVED, while never-mode use.typekit.net was correctly KEPT.
	 *
	 * But core seeds `'preconnect' => array()` — EMPTY. Every preconnect entry
	 * therefore arrives from some other plugin's `wp_resource_hints` callback,
	 * and a callback at priority 10 runs before them and filters a list they
	 * have not contributed to yet. Core then prints what we were never shown.
	 * (The serialization corroborates two suppliers: core emits array-form
	 * entries href-first and string entries rel-first, and on that page every
	 * dns-prefetch was rel-first while every preconnect was href-first.)
	 *
	 * TWO THINGS THIS STILL DOES NOT REACH, both pinned in
	 * dev/tests/test-resource-hint-priority.php group 5 so they are not mistaken
	 * for coverage: a contributor that also registers at PHP_INT_MAX *after* us
	 * (WP breaks ties by registration order), and a plugin that prints
	 * `<link rel="preconnect">` directly into wp_head without using the filter
	 * at all. The second is the same emission-mechanism gap that separates
	 * script_loader_tag from the output buffer, and it is output-buffer
	 * territory, not a priority question.
	 */
	public function filter_resource_hints( $urls, $relation_type ) {
		if ( ! is_array( $urls ) || is_admin() || ! $this->blocking_active() ) {
			return $urls;
		}
		if ( ! in_array( (string) $relation_type, self::CONNECTING_HINTS, true ) ) {
			return $urls;
		}
		$kept = [];
		foreach ( $urls as $entry ) {
			$href = is_array( $entry ) ? ( $entry['href'] ?? '' ) : $entry;
			// Protocol-relative hints ('//host') are the common WP form; give
			// rule_for_url() a substring it can match either way.
			if ( is_string( $href ) && '' !== $href && $this->rule_for_url( $href ) !== null ) {
				continue;
			}
			$kept[] = $entry;
		}
		return array_values( $kept );
	}

	/**
	 * Gate an enqueued STYLESHEET — `always` mode only, by hard necessity.
	 *
	 * The gap this closes: a font or icon CDN normally arrives as
	 * `<link rel="stylesheet">`, which the browser's CSS pipeline fetches. That
	 * pipeline touches none of the JS network APIs blocker.js patches, and the
	 * MutationObserver only sees post-parse inserts — so a stylesheet already in
	 * the HTML is fetched with no JS interception point anywhere. Client-side
	 * blocking cannot reach it on ANY platform. `style_loader_tag` can, because
	 * it runs before the bytes leave PHP.
	 *
	 * WHY ONLY `always`, AND WHY THIS RESTRICTION IS LOAD-BEARING. Restoring a
	 * gated tag on consent is blocker.js's job, and blocker.js has no <link>
	 * handling — neither does Cloud's bundle, which is what restores things on a
	 * bridged site. Gating an `until`-mode stylesheet would therefore park it
	 * with nothing able to un-park it: the font would be permanently dead after
	 * consent, which is strictly worse than ungated. That is exactly the hazard
	 * block_rules() already names for a rule missing a category. `always` is
	 * safe because "never load" has nothing to restore by definition.
	 *
	 * Dropping the tag outright rather than parking it is the same reasoning:
	 * there is no promotion path, so a parked tag would be dead weight carrying
	 * a misleading data-attribute.
	 *
	 * To extend this to `until` mode, add <link> restore logic to BOTH
	 * blocker.js and packages/blocker in the Cloud repo first — and note the
	 * Cloud half needs a bundle rebuild plus a republish of every bridged site.
	 * See PLATFORM-LIMITS.md "NOT SOLVED — stylesheet-delivered assets".
	 *
	 * @param string $tag    The full <link> tag.
	 * @param string $handle Style handle.
	 * @param string $href   Stylesheet URL.
	 */
	public function gate_enqueued_style( $tag, $handle, $href ) {
		if ( ! is_string( $tag ) || ! is_string( $href ) || '' === $href ) {
			return $tag;
		}
		if ( is_admin() || ! $this->blocking_active() ) {
			return $tag;
		}
		// Never gate our own styles.
		if ( is_string( $handle ) && strpos( $handle, 'consentinel' ) === 0 ) {
			return $tag;
		}
		$rule = $this->rule_for_url( $href );
		if ( $rule === null ) {
			return $tag;
		}
		// The boundary. Anything recoverable is left alone — see the docblock.
		if ( ( $rule['mode'] ?? '' ) !== 'always' ) {
			return $tag;
		}
		return '';
	}

	/**
	 * Should the output buffer be installed for THIS request?
	 *
	 * `blocking_active()` is the first condition for the same reason it gates
	 * the enqueued-script filter: a gated tag is restored ONLY by the blocker's
	 * activate(), so rewriting without injecting the blocker kills the tracker
	 * permanently instead of gating it.
	 */
	protected function output_gating_active(): bool {
		if ( ! $this->blocking_active() ) {
			return false;
		}
		if ( empty( Settings::get( 'output_buffer_gating' ) ) ) {
			return false;
		}
		if ( is_admin() || is_feed() ) {
			return false;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return false;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Did the output-buffer rewrite reach the response a visitor receives?
	 *
	 * Returns one of:
	 *   'off'          — the setting is disabled; nothing to verify.
	 *   'verified'     — a fresh fetch of the home page carries OB_MARKER.
	 *   'not-in-cache' — the page came back WITHOUT the marker. Something is
	 *                    serving HTML that our rewrite never touched, which on
	 *                    a site with printed tracker tags means they are live.
	 *   'unknown'      — the fetch failed. NOT a pass and NOT a failure; we
	 *                    could not look.
	 *
	 * The three-way split is the point. Collapsing 'unknown' into either
	 * outcome is the failure this whole class of check exists to avoid: a
	 * network blip reported as verification, or as an alarm.
	 *
	 * NO PASSTHROUGH ON THIS REQUEST, deliberately. The live-check scanner
	 * sends `?consentinel_passthrough=<secret>`, which turns every enforcement
	 * path OFF so it can see raw tracker tags. That is exactly wrong here: this
	 * asks whether a NORMAL visitor's response is gated, so it must be a normal
	 * request.
	 *
	 * AND NO CACHE-BUSTING PARAMETER EITHER — that was the first version of
	 * this, justified with "asking the cache for a page it already holds is the
	 * one thing that cannot answer the question." That reasoning was exactly
	 * backwards, and it defeated the check.
	 *
	 * `add_query_arg('consentinel_ob_probe', time(), …)` produces a URL nobody
	 * has ever requested. Every cache that keys on the full URL — nginx
	 * fastcgi_cache, Varnish, WP Rocket, W3TC, LiteSpeed, most CDNs — treats
	 * that as a miss or a bypass, so the marker found came from a FRESH PHP
	 * render. The concrete failure: an operator turns gating on for a site
	 * whose full-page cache was populated hours earlier while it was off. Every
	 * visitor receives the cached, UNGATED html with the printed gtag loader
	 * firing pre-consent — and the probe, missing the cache, renders fresh,
	 * finds the marker, and reports "verified". Green in precisely the
	 * situation this row exists to catch.
	 *
	 * So the request is now made the way a visitor makes it, and the marker's
	 * absence means what it should: whatever is being SERVED did not go through
	 * the rewrite.
	 *
	 * HONEST LIMIT: a cache that bypasses for cookieless or loopback requests
	 * will still hand this a fresh render, so a `verified` result is evidence
	 * about the response WE received and not a guarantee about every visitor.
	 * The copy says so rather than claiming more.
	 */
	public static function ob_marker_status(): string {
		if ( ! Settings::get( 'output_buffer_gating' ) ) {
			return 'off';
		}
		// AND blocking must be on, or nothing emits the marker in the first
		// place and its absence means something completely different.
		//
		// output_gating_active() requires blocking_active() BEFORE it looks at
		// this setting, and blocking_active() is false when `auto_block` is
		// off. Checking only the setting produced a false CAUSE: with tracker
		// blocking switched off, gating is "on", the marker is never stamped,
		// and the row told the operator a cache was serving pre-rewrite html
		// and to purge it — a remedy that could never work, pointed at a
		// problem that did not exist.
		if ( empty( Settings::get( 'auto_block' ) ) ) {
			return 'blocking-off';
		}
		$url = home_url( '/' );
		$res = wp_remote_get(
			$url,
			[
				'timeout'     => 10,
				'redirection' => 2,
				// Same filter core uses for its own local requests
				// (https_local_ssl_verify, default false), so a site that
				// wants verification on can turn it on in one place rather
				// than once per plugin.
				//
				// The prefix sniff flags this because plugin-INVOKED hooks are
				// supposed to carry the plugin's prefix. That rule is about
				// hooks a plugin INVENTS; this is a WordPress CORE filter, and
				// applying it under our own name would be the actual defect —
				// a site that has already configured core's local-request TLS
				// behaviour would find this request silently ignoring it.
				//
				// Suppression is ON THE LINE, not standing above it: a
				// standalone phpcs:ignore covers exactly one following line, so
				// any insertion between the two silently moves it. Learned the
				// hard way on the tracker blocklist, same release.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied deliberately; see above.
			]
		);
		if ( is_wp_error( $res ) || (int) wp_remote_retrieve_response_code( $res ) !== 200 ) {
			return 'unknown';
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( $body === '' ) {
			return 'unknown';
		}
		return strpos( $body, self::OB_MARKER ) !== false ? 'verified' : 'not-in-cache';
	}

	/**
	 * `ob_get_level()` at the moment we opened our own buffer; 0 when we hold
	 * none — which is also the state on WordPress 6.9+, where core holds it.
	 */
	protected int $ob_level = 0;

	/**
	 * Start the whole-page rewrite.
	 *
	 * ===========================================================================
	 * TWO PATHS, BECAUSE THE PLUGIN SUPPORTS WORDPRESS 6.0
	 * ===========================================================================
	 * WE OPEN OUR OWN BUFFER ON EVERY SUPPORTED VERSION, and 0.2.77's delegation
	 * to WordPress 6.9's `wp_template_enhancement_output_buffer` filter is GONE.
	 * Do not reintroduce it.
	 *
	 * That filter is documented by core as something a plugin must not rely on.
	 * wp-includes/template.php in 7.1: "This filter is a progressive enhancement
	 * intended for applications such as optimizing markup to improve frontend
	 * page load performance. Sites must not depend on this filter applying since
	 * they may opt to stream the responses instead." Server-side tag gating is
	 * not a progressive enhancement — it either runs or a tracker's loader
	 * reaches the network — so depending on that filter was using the API
	 * against its own stated contract.
	 *
	 * IT FAILED IN PRODUCTION, WHICH IS HOW THIS WAS FOUND. Core only opens its
	 * buffer from `wp_before_include_template`, and on a site whose template is
	 * included outside core's template-loader.php that action never fires. The
	 * filter was registered, core opened nothing, gate_buffered_html() never
	 * ran, and gating was silently off: banner fine, blocker fine, admin screen
	 * fine, nothing errored, and printed tracker tags went out ungated.
	 * Diagnosed on a live WordPress 7.1 site with no page cache and no minifier
	 * — `wp_template_enhancement_output_buffer_started` never fired while
	 * has_filter() was true. Latent since 0.2.77 on any 6.9+ site of that shape.
	 *
	 * The Site Health row (Frontend::ob_marker_status) is what surfaced it, and
	 * stays regardless of mechanism: no purge and no buffer strategy can cover
	 * a host-level cache, so the check remains the only backstop.
	 *
	 * THE REVIEW FINDING THIS ANSWERS WAS NEVER "do not use ob_start" — it was
	 * that ours was UNPAIRED (WordPress.org, 2026-08-24). That is fixed and
	 * stays fixed: end_output_gating() closes it explicitly on `shutdown` at
	 * PHP_INT_MAX, and identifies the top-of-stack buffer via ob_get_status()
	 * rather than assuming it is ours.
	 * WordPress.org's review flagged the unpaired ob_start() (2026-08-24) and
	 * it was right to: leaving a buffer open for the rest of the request means
	 * the stack unwinds by PHP's automatic flush rather than by anything this
	 * plugin controls.
	 *
	 * Priority 0 on `template_redirect` so our buffer is the OUTERMOST one and
	 * its callback therefore sees the final HTML, after any inner buffer has
	 * had its say. That is unchanged.
	 */
	public function start_output_gating(): void {
		if ( ! $this->output_gating_active() ) {
			return;
		}
		ob_start( [ $this, 'gate_buffered_html' ] );
		$this->ob_level = ob_get_level();
		add_action( 'shutdown', [ $this, 'end_output_gating' ], PHP_INT_MAX );
	}

	/**
	 * Close the buffer start_output_gating() opened — ours, and only ours.
	 *
	 * PHP_INT_MAX on `shutdown`, NOT priority 0. Running early would flush
	 * buffers another component opened INSIDE ours and intends to close in its
	 * own shutdown handler; running last means everyone else has already
	 * unwound and whatever is left at our level is ours.
	 *
	 * The top-of-stack buffer is IDENTIFIED, never assumed. PHP reports a
	 * method callback as `Consentinel\Frontend::gate_buffered_html` in
	 * ob_get_status()['name'] — measured, not recalled. If anything else is on
	 * top we return and leave the stack exactly as we found it, which is
	 * byte-for-byte the behaviour that shipped before this method existed. A
	 * blind ob_end_flush() loop would flush someone else's buffer, and the
	 * damage from that is unbounded.
	 */
	public function end_output_gating(): void {
		$level          = $this->ob_level;
		$this->ob_level = 0;
		if ( $level < 1 ) {
			return;
		}
		$ours = get_class( $this ) . '::gate_buffered_html';
		while ( ob_get_level() >= $level ) {
			$status = ob_get_status();
			if ( ! is_array( $status ) || ( $status['name'] ?? '' ) !== $ours ) {
				return;
			}
			if ( ! ob_end_flush() ) {
				return;
			}
		}
	}

	/**
	 * Marker proving the output-buffer rewrite reached the response body.
	 *
	 * ===========================================================================
	 * THE HOLE THIS CLOSES
	 * ===========================================================================
	 * `ob_start` runs at `template_redirect` priority 0, and Hummingbird was
	 * MEASURED storing post-rewrite HTML on bizproweb.net, cold and cached. That
	 * is ONE stack. A cache capturing output earlier in the request, or a
	 * server-level cache populated while this setting was off, still serves
	 * UNGATED html — and until now nothing anywhere detected it.
	 *
	 * Absence of this marker on an HTML page, while output-buffer gating is on,
	 * means the rewrite did not run on what the visitor received. Site Health
	 * checks for it (Frontend::ob_marker_status()).
	 *
	 * CONSTANT, and carrying no version, no timestamp and nothing visitor-
	 * specific. It goes into a cacheable response, so it is bound by the rule
	 * that nothing in one may outlive the cache or vary by visitor — a version
	 * stamp here would go stale inside a week-long HTML cache and start
	 * reporting a problem that does not exist.
	 */
	/**
	 * The marker is an ATTRIBUTE, not an HTML comment, and that is the whole
	 * point of it.
	 *
	 * It was `<!--consentinel-ob-->` until 0.2.80. A comment is the one thing
	 * every HTML minifier removes by design, so the witness was erased on
	 * exactly the performance-optimised sites most likely to have the caching
	 * problem it exists to detect — the check cried wolf precisely where it
	 * mattered most.
	 *
	 * MEASURED, NOT REASONED. On a live site the row read "gating is not
	 * reaching visitors" while the rewrite had demonstrably run: both printed
	 * Google tag loaders came back `type="text/plain" data-consentinel-gated`,
	 * including Beehive's — the exact case this feature exists for. The page
	 * carried ZERO HTML comments in 441 KB. Gating was fine; the marker had
	 * been minified away.
	 *
	 * Minifiers strip comments and collapse whitespace. They do not strip
	 * attributes, because an attribute can change rendering or behaviour and a
	 * comment cannot. So the witness moves onto the `<html>` element.
	 */
	const OB_MARKER = 'data-consentinel-ob';

	/**
	 * Mark the response once, on the <html> element.
	 *
	 * Idempotent: a buffer already carrying the attribute (a nested or
	 * re-entered handler) is returned untouched, so the marker can never be
	 * evidence of running twice.
	 *
	 * Falls back to appending a comment when there is no <html> tag to mark —
	 * a fragment or a non-standard document. That fallback is minifiable and
	 * therefore weaker, which is exactly why it is the fallback: an unmarked
	 * response is worse than a weakly marked one, and ob_marker_status()
	 * accepts either form.
	 */
	protected static function stamp_ob_marker( string $html ): string {
		if ( strpos( $html, self::OB_MARKER ) !== false ) {
			return $html;
		}

		// Match the opening <html> tag only — never `<html` inside a comment,
		// a script string, or a stray `<htmlsomething>`. The character class
		// after `html` is what stops the latter.
		if ( preg_match( '/<html(?=[\s>])[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$tag = $m[0][0];
			$at  = $m[0][1];
			// Insert before the closing `>`, preserving a self-closing slash if
			// some generator emitted one.
			$insert_at = $at + strlen( $tag ) - 1;
			if ( substr( $tag, -2, 1 ) === '/' ) {
				--$insert_at;
			}
			return substr( $html, 0, $insert_at ) . ' ' . self::OB_MARKER . substr( $html, $insert_at );
		}

		return $html . '<!--' . self::OB_MARKER . '-->';
	}

	/**
	 * Rewrite gated tracker <script src> tags across the whole page.
	 *
	 * This is the half `script_loader_tag` cannot reach. A tag only passes
	 * through that filter if it was registered with wp_enqueue_script(); one a
	 * plugin echoes straight into wp_head never does. Beehive's gtag loader is
	 * the live example, and on bizproweb.net it sits on the same page as an
	 * enqueued gtag for the SAME property — one gated by step 1, one not.
	 *
	 * Deliberately conservative: every branch returns the tag UNCHANGED unless
	 * it is certain, and the whole callback returns the original buffer if the
	 * regex fails. The failure mode of being too cautious is the pre-existing
	 * behaviour (client-side blocking still applies); the failure mode of being
	 * too aggressive is a broken page, so they are not symmetric.
	 *
	 * NOT idempotent by accident — idempotent by MARKER: a tag already carrying
	 * `data-consentinel-gated` is left alone, so step 1's output passing through
	 * here is a no-op rather than a double rewrite.
	 */
	public function gate_buffered_html( $html ) {
		if ( ! is_string( $html ) || $html === '' ) {
			return $html;
		}
		// Not an HTML document at all — the buffer also wraps JSON/XML/binary
		// responses on some routes.
		if ( stripos( $html, '<html' ) === false && stripos( $html, '<!doctype' ) === false ) {
			return $html;
		}

		// Stamp the marker BEFORE the no-scripts exit, so its absence means one
		// thing only: this rewrite did not run on the response the visitor got.
		// Emitting it only when a tag was actually rewritten would make a page
		// with nothing to gate indistinguishable from a page served from a
		// cache that captured output before us.
		$html = self::stamp_ob_marker( $html );

		if ( stripos( $html, '<script' ) === false ) {
			return $html;
		}

		$out = preg_replace_callback(
			'#<script\b([^>]*)>#i',
			function ( array $m ): string {
				$attrs = $m[1];
				// Step 1 already gated this one.
				if ( stripos( $attrs, 'data-consentinel-gated' ) !== false ) {
					return $m[0];
				}
				// Already inert — someone else's gating, or our own manual
				// text/plain tagging path. Re-tagging could overwrite their
				// data-consent and change which category restores it.
				if ( preg_match( '#\stype\s*=\s*(["\'])\s*text/plain\s*\1#i', $attrs ) ) {
					return $m[0];
				}
				// No src: an inline script. Nothing to gate, and critically this
				// is what protects our own inline blocker and the block-rules
				// payload — which contains every tracker domain as DATA and
				// would otherwise be a tempting false positive.
				if ( ! preg_match( '#\ssrc\s*=\s*(["\'])(.*?)\1#i', $attrs, $src_m ) ) {
					return $m[0];
				}
				// Entity-decode before matching: WordPress escapes & as &#038;
				// in printed markup, so a raw compare would see a different
				// string than the browser resolves. Domain matching is
				// unaffected, but decoding keeps this honest for any future
				// rule that looks past the host.
				$src  = html_entity_decode( $src_m[2], ENT_QUOTES );
				$rule = $this->rule_for_url( $src );
				if ( $rule === null ) {
					return $m[0];
				}
				return $this->neutralize_script_tag( $m[0], $rule );
			},
			$html
		);

		// null means the regex engine bailed (backtrack/recursion limit on a
		// pathological page). Returning the untouched buffer is the only safe
		// answer: a partially-rewritten document is worse than an ungated one.
		return is_string( $out ) ? $out : $html;
	}

	/** Mirrors ruleForUrl() in assets/js/blocker.js — substring, first match wins. */
	protected function rule_for_url( string $url ): ?array {
		if ( $this->rules_cache === null ) {
			$this->rules_cache = $this->block_rules();
		}
		foreach ( $this->rules_cache as $rule ) {
			foreach ( $rule['domains'] as $domain ) {
				if ( $domain !== '' && strpos( $url, $domain ) !== false ) {
					return $rule;
				}
			}
		}
		return null;
	}

	/**
	 * `mode` decides whether the script is recoverable, and the difference is
	 * carried by the PRESENCE of data-consent, not by its value: blocker.js
	 * activates `script[type="text/plain"][data-consent="<cat>"]`, so a tag
	 * with no data-consent attribute matches no category and can never be
	 * restored. That is exactly right for mode `always` ("always block"), and
	 * emitting a category there would silently downgrade it to
	 * block-until-consent.
	 *
	 * The replacement is built in a callback rather than a replacement string
	 * so attribute values can never be reinterpreted as backreferences.
	 * `[^>]*` assumes no unencoded `>` inside an attribute value, which holds
	 * for WordPress-generated script tags.
	 */
	protected function neutralize_script_tag( string $tag, array $rule ): string {
		$out = preg_replace_callback(
			'#<script\b([^>]*)>#i',
			static function ( array $m ) use ( $rule ): string {
				$attrs  = preg_replace( '#\stype\s*=\s*(["\'])[^"\']*\1#i', '', $m[1] );
				$attrs  = rtrim( (string) $attrs );
				$attrs .= ' type="text/plain"';
				$attrs .= ' data-consentinel-gated="' . esc_attr( $rule['id'] ) . '"';
				if ( $rule['mode'] !== 'always' ) {
					$attrs .= ' data-consent="' . esc_attr( $rule['category'] ) . '"';
				}
				return '<script' . $attrs . '>';
			},
			$tag,
			1
		);
		// preg_replace_callback returns null only on error (e.g. backtrack
		// limit). Failing closed here would mean returning a broken tag; the
		// safe fallback is the original, which the client-side blocker still
		// neutralizes before execution.
		return is_string( $out ) ? $out : $tag;
	}

	/**
	 * Visitor-facing text for the placeholder the blocker draws inside a blocked
	 * embed (assets/js/blocker.js, blockFrame()).
	 *
	 * EVERY SENTENCE HERE IS A CLAIM SHOWN TO A VISITOR, so each says only what
	 * was measured. Loading an embed sends the provider the visitor's IP
	 * address and the page address — true of every embed, measured or not.
	 * The copy describes what happens WHEN IT LOADS and deliberately says
	 * nothing about "before": A frame that shipped with a real src was already
	 * requested and canceled (ABORTED) before this placeholder appeared, so
	 * "nothing has been sent yet" would be false.
	 * Cookies are "may": The youtube-nocookie host set none in the 2026-10-12
	 * benchmark, so "will set cookies" would be false for it. No sentence
	 * states a legal conclusion.
	 *
	 * @return array<string,mixed>
	 */
	protected function embed_placeholder_text(): array {
		return [
			'categories' => consentinel_category_labels(),
			'intro'      => __( 'This content is provided by a third party. When it loads, the provider receives information about your visit and may set cookies.', 'consentinel-cookie-consent' ),
			/* translators: %s: consent category name, e.g. "Marketing". */
			'until'      => __( 'It loads only if you allow %s cookies.', 'consentinel-cookie-consent' ),
			/* translators: %s: consent category name, e.g. "Marketing". */
			'button'     => __( 'Allow %s cookies', 'consentinel-cookie-consent' ),
			/* translators: %s: consent category name, e.g. "Marketing". */
			'noButton'   => __( 'To load it, allow %s cookies in this site\'s cookie preferences.', 'consentinel-cookie-consent' ),
			'always'     => __( 'This site does not load content from this provider.', 'consentinel-cookie-consent' ),
			'fallback'   => __( 'Embedded content', 'consentinel-cookie-consent' ),
		];
	}

	/**
	 * Per-tracker runtime blocking rules for the browser interceptor. One
	 * entry per catalog tracker that has known network domains; each carries
	 * its resolved consent category, blocking mode, and domain list.
	 */
	protected function block_rules(): array {
		// Bridged: Cloud's published rules, verbatim (spec §2.3). Per-site
		// overrides and the advanced-consent-mode Google exemptions are
		// already folded in at publish — re-deriving locally is the drift the
		// one-blocker decision forbids. Malformed rules are SKIPPED entirely:
		// a rule without a category would gate a tag the bundle can never
		// promote — permanently dead, worse than ungated (the client-side
		// blocker still covers it).
		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) ) {
			$bridged = Bridge::config();
			if ( [] !== $bridged ) {
				$rules = [];
				foreach ( (array) ( $bridged['blockRules'] ?? [] ) as $r ) {
					if ( ! is_array( $r )
						|| empty( $r['id'] ) || ! is_string( $r['id'] )
						|| empty( $r['category'] ) || ! is_string( $r['category'] )
						|| empty( $r['domains'] ) || ! is_array( $r['domains'] ) ) {
						continue;
					}
					$rules[] = [
						'id'       => $r['id'],
						'category' => $r['category'],
						'mode'     => ( ( $r['mode'] ?? '' ) === 'always' ) ? 'always' : 'until',
						'domains'  => array_values( array_map( 'strval', $r['domains'] ) ),
					];
				}
				return $rules;
			}
		}
		$settings   = Settings::get();
		$domains    = consentinel_tracker_domains();
		$containers = consentinel_embed_containers();
		$overrides = (array) $settings['tracker_overrides'];
		$modes     = (array) $settings['tracker_modes'];
		$valid     = consentinel_blocking_modes();

		$rules = [];
		foreach ( consentinel_tracker_catalog() as $t ) {
			$id = $t['id'];
			if ( empty( $domains[ $id ] ) ) {
				continue; // no domains to enforce against
			}
			$category = $overrides[ $id ] ?? $t['category'];
			$mode     = $modes[ $id ] ?? consentinel_tracker_default_mode( $id, $category );
			if ( ! isset( $valid[ $mode ] ) ) {
				$mode = consentinel_tracker_default_mode( $id, $category );
			}
			if ( $mode === 'never' ) {
				continue; // nothing to enforce; let it run freely
			}
			$rules[] = [
				'id'       => $id,
				'name'     => (string) $t['name'], // shown on the blocked-embed placeholder
				'category' => $category,
				'mode'     => $mode, // 'always' | 'until'
				'domains'  => array_values( $domains[ $id ] ),
			];
			if ( ! empty( $containers[ $id ] ) ) {
				$rules[ count( $rules ) - 1 ]['containers'] = array_values( $containers[ $id ] );
			}
		}
		return $rules;
	}

	/**
	 * Whether this request is a page builder's own editing canvas.
	 *
	 * WHY. A builder's canvas is a FRONT-END request — `is_admin()` is false
	 * there, so every guard in this class that keys on it does not apply. The
	 * consent banner therefore renders inside the editor, floating over the
	 * layout being edited, with its own buttons competing for the same clicks.
	 *
	 * THE CAPABILITY CHECK IS THE LOAD-BEARING HALF, not the Elementor check.
	 * `?elementor-preview=123` is just a query string: anyone can append it to
	 * any URL. Suppressing on the builder signal alone would let an
	 * unauthenticated visitor request a page with no banner and no consent UI —
	 * the same stranding failure the bridge severance work exists to prevent,
	 * and reachable by typing. So a request that is not from a logged-in user
	 * who can edit posts is NEVER a builder canvas, whatever it claims. Both
	 * halves are required and the test suite mutates each independently.
	 *
	 * COVERAGE IS NOT UNIFORM, and the difference is recorded per builder in
	 * BUILDER_CANVAS_SIGNALS rather than averaged into one claim.
	 *
	 *   · Elementor — FIELD-VERIFIED in a real editing session (WP 7.0.4,
	 *     Elementor 4.2.2, 2026-08-17): no banner, no #consentinel-root, no
	 *     blocker, and the Google Maps widget iframe carrying a live src.
	 *   · Everything else — INFERRED from each builder's documented canvas
	 *     signal. Never opened in a real editor by anyone here.
	 *
	 * ADDING AN UNVERIFIED DETECTOR IS SAFE, and it is worth saying why rather
	 * than relying on it being obvious. Both failure directions are bounded by
	 * the capability check above:
	 *   · the detector does not fire  → exactly today's behaviour, the banner
	 *     renders over the canvas. Annoying, not dangerous.
	 *   · the detector fires wrongly  → a LOGGED-IN user with `edit_posts`
	 *     sees no banner on a page they are not editing. Staff only; an
	 *     unauthenticated visitor can never reach this branch at all.
	 * Neither direction can strand a visitor without a banner, which is the
	 * failure that would make this reckless.
	 *
	 * WHAT MUST NOT CHANGE: this is still NOT "page builder support" on any
	 * marketing surface. Inferred is not measured, and PLATFORM-LIMITS.md
	 * governs what may be said. Same discipline as Shopify being Tier 2 on
	 * n=1 — the code may be broader than the claim, never the reverse.
	 *
	 * @return bool
	 */
	public static function is_builder_editor(): bool {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		if ( self::is_elementor_editor() ) {
			return true;
		}
		foreach ( self::BUILDER_CANVAS_SIGNALS as $signal ) {
			// API first where the builder exposes one: a function that answers
			// the question itself cannot go stale the way a query parameter
			// can. function_exists guards it, so a builder that renames or
			// removes its helper degrades to the query string rather than
			// fatalling every front-end request.
			if ( '' !== $signal['fn'] && function_exists( $signal['fn'] ) ) {
				if ( true === call_user_func( $signal['fn'] ) ) {
					return true;
				}
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check on a read-only display decision, gated by capability upstream; a builder canvas request carries no nonce of ours.
			if ( isset( $_GET[ $signal['param'] ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Canvas signals for builders other than Elementor.
	 *
	 * `fn` is the builder's own predicate where one is documented, `param` the
	 * query parameter its canvas carries. When `fn` exists it is AUTHORITATIVE
	 * — a builder that says "not editing" is not editing, and falling through
	 * to the query string after a false answer would let a stale URL override
	 * the builder itself.
	 *
	 * Every entry here is INFERRED from documentation, not observed. See
	 * is_builder_editor() for why that is an acceptable trade and for the one
	 * thing it does not license.
	 */
	const BUILDER_CANVAS_SIGNALS = [
		[
			'name'  => 'Divi',
			'fn'    => 'et_core_is_fb_enabled',
			'param' => 'et_fb',
		],
		[
			'name'  => 'Beaver Builder',
			'fn'    => '',
			'param' => 'fl_builder',
		],
		[
			'name'  => 'Bricks',
			'fn'    => 'bricks_is_builder',
			'param' => 'bricks',
		],
		[
			'name'  => 'Oxygen',
			'fn'    => '',
			'param' => 'ct_builder',
		],
		[
			'name'  => 'WPBakery',
			'fn'    => 'vc_is_inline',
			'param' => 'vc_editable',
		],
		[
			'name'  => 'Brizy',
			'fn'    => '',
			'param' => 'brizy-edit',
		],
		[
			'name'  => 'Brizy (iframe)',
			'fn'    => '',
			'param' => 'brizy-edit-iframe',
		],
		[
			'name'  => 'Thrive',
			'fn'    => '',
			'param' => 'tve',
		],
		[
			'name'  => 'SiteOrigin',
			'fn'    => '',
			'param' => 'siteorigin_panels_live_editor',
		],
	];

	/**
	 * Elementor's editing contexts.
	 *
	 * Prefers Elementor's own API — `is_preview_mode()` already verifies the
	 * post id and the user's capability, so it is strictly better than reading
	 * the query string. Everything is guarded with class_exists / isset /
	 * method_exists because these are Elementor internals: if a future version
	 * moves them, this must degrade to "not the editor" (banner shows, which is
	 * merely annoying) rather than throw a fatal on every front-end request.
	 *
	 * @return bool
	 */
	protected static function is_elementor_editor(): bool {
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$elementor = \Elementor\Plugin::$instance;
			if ( $elementor ) {
				// The editor CANVAS — the iframe rendering the page being edited.
				// This is the one that shows the banner.
				if (
					isset( $elementor->preview )
					&& method_exists( $elementor->preview, 'is_preview_mode' )
					&& $elementor->preview->is_preview_mode()
				) {
					return true;
				}
				// The editor SHELL. Admin-side, so this class's hooks do not run
				// there anyway; included so the predicate answers the question it
				// is named for rather than a narrower one.
				if (
					isset( $elementor->editor )
					&& method_exists( $elementor->editor, 'is_edit_mode' )
					&& $elementor->editor->is_edit_mode()
				) {
					return true;
				}
			}
		}

		// Fallback for the canvas when Elementor's internals are unavailable or
		// have moved. Only ever reached by a user who already passed the
		// capability check in is_builder_editor().
		return isset( $_GET['elementor-preview'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check on a read-only display decision, gated by capability upstream; there is no nonce on a builder canvas request.
	}

	public function render_banner(): void {
		// Suppressed in a builder canvas. The banner covers the layout being
		// edited and its buttons steal clicks from the editor.
		//
		// NOTE this removes `#consentinel-root`, so the Consentinel shortcodes
		// and Elementor widgets render buttons that do nothing while in the
		// editor. That is correct for a layout preview — banner.js is not
		// enqueued there either — and they behave normally on the live page.
		if ( self::is_builder_editor() ) {
			return;
		}

		$settings = Settings::get();
		$cats     = consentinel_category_labels();
		$style    = $this->banner_css_vars( $settings );
		?>
		<div id="consentinel-root" class="cg-root" data-position="<?php echo esc_attr( $settings['banner_position'] ); ?>" data-layout="<?php echo esc_attr( $settings['banner_layout'] ); ?>" data-box-align="<?php echo esc_attr( $settings['banner_box_align'] ); ?>" style="<?php echo esc_attr( $style ); ?>" hidden>
			<div class="cg-banner" role="dialog" aria-modal="false" aria-labelledby="cg-title">
				<?php
				// DISMISSES, does not consent. This carried data-cg-action="accept"
				// and the label "Close and Accept" until counsel review
				// (2026-08-11, question A8): closing a banner is not the clear
				// affirmative action GDPR requires, and treating it as acceptance
				// meant every tracker running afterwards was arguably unconsented —
				// the exact CIPA exposure this plugin exists to prevent. Dismiss
				// stores nothing: no cookie, no grant, blocking stays on, and the
				// banner returns on the next page load.
				?>
				<button type="button" class="cg-banner__close" data-cg-action="dismiss" title="<?php esc_attr_e( 'Close', 'consentinel-cookie-consent' ); ?>" aria-label="<?php esc_attr_e( 'Close', 'consentinel-cookie-consent' ); ?>">&times;</button>
				<div class="cg-body">
					<span class="cg-title-row">
						<span class="cg-heading-icon cg-heading-icon--cookie" aria-hidden="true"></span>
						<span id="cg-title" class="cg-title"><?php echo esc_html( $settings['banner_title'] ); ?></span>
					</span>
					<p class="cg-message"><?php echo wp_kses_post( $settings['banner_message'] ); ?></p>
					<?php
					$policy_links = [
						[
							'url'   => $settings['privacy_url'],
							'label' => __( 'Privacy policy', 'consentinel-cookie-consent' ),
						],
						[
							'url'   => $settings['cookie_policy_url'],
							'label' => __( 'Cookie policy', 'consentinel-cookie-consent' ),
						],
						[
							'url'   => $settings['terms_url'],
							'label' => __( 'Terms of Use', 'consentinel-cookie-consent' ),
						],
					];
					$policy_links = array_filter(
						$policy_links,
						static function ( $l ) {
							return ! empty( $l['url'] );
						}
					);
					if ( ! empty( $policy_links ) ) :
						?>
						<p class="cg-links">
							<?php
							$parts = array_map(
								static function ( $l ) {
									return sprintf(
										'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
										esc_url( $l['url'] ),
										esc_html( $l['label'] )
									);
								},
								$policy_links
							);
							echo wp_kses( implode( ' <span class="cg-links__sep" aria-hidden="true">&middot;</span> ', $parts ), self::BRANDBAR_ALLOWED_HTML );
							?>
						</p>
					<?php endif; ?>
				</div>
				<?php
				// REJECT IS UNCONDITIONAL and carries EQUAL VISUAL WEIGHT.
				// $settings['show_decline'] is deliberately NOT consulted here (A8):
				// counsel requires reject parity at the first layer, so an operator must
				// not be able to suppress it. The setting survives in Settings::defaults()
				// only so stored options keep parsing. Both Reject and Accept use
				// cg-btn--primary: a ghost reject beside a filled accept is the
				// dark-pattern shape regulators cite, so equal weight means styling as
				// well as presence.
				?>
				<div class="cg-actions">
					<button type="button" class="cg-btn cg-btn--ghost" data-cg-action="prefs"><?php esc_html_e( 'Preferences', 'consentinel-cookie-consent' ); ?></button>
					<button type="button" class="cg-btn cg-btn--primary" data-cg-action="decline"><?php esc_html_e( 'Reject all', 'consentinel-cookie-consent' ); ?></button>
					<button type="button" class="cg-btn cg-btn--primary" data-cg-action="accept"><?php esc_html_e( 'Accept all', 'consentinel-cookie-consent' ); ?></button>
				</div>
				<?php echo wp_kses( $this->brandbar_html( 'banner-logo' ), self::BRANDBAR_ALLOWED_HTML ); ?>
			</div>

			<div class="cg-prefs" hidden>
				<div class="cg-prefs__inner" role="dialog" aria-modal="true" aria-labelledby="cg-prefs-title">
					<header class="cg-prefs__head">
						<span class="cg-prefs__heading">
							<?php echo wp_kses( $this->prefs_heading_icon_html(), self::BRANDBAR_ALLOWED_HTML ); ?>
							<span id="cg-prefs-title" class="cg-prefs__title"><?php esc_html_e( 'Cookie preferences', 'consentinel-cookie-consent' ); ?></span>
						</span>
						<button type="button" class="cg-iconbtn" data-cg-action="prefs-close" aria-label="<?php esc_attr_e( 'Close', 'consentinel-cookie-consent' ); ?>">&times;</button>
					</header>
					<div class="cg-prefs__body">
						<?php
						foreach ( $cats as $key => $label ) :
							$locked = $key === 'necessary';
							?>
							<label class="cg-category">
								<span class="cg-category__label">
									<strong><?php echo esc_html( $label ); ?></strong>
									<span class="cg-category__desc" data-cg-desc="<?php echo esc_attr( $key ); ?>"></span>
								</span>
								<span class="cg-switch">
									<input type="checkbox" data-cg-cat="<?php echo esc_attr( $key ); ?>" <?php echo $locked ? 'checked disabled' : ''; ?>>
									<span class="cg-switch__slider" aria-hidden="true"></span>
								</span>
							</label>
						<?php endforeach; ?>

						<div class="cg-detected" data-cg-detected></div>
					</div>
					<?php
					// Reject-all in the SECOND layer too (A8). Without it, a visitor who opens
					// preferences has no single-click way to refuse everything while Accept all
					// sits right there — a dark pattern in its own right. Routed to the same
					// declineAll() as the banner button so the two layers cannot diverge.
					?>
					<footer class="cg-prefs__foot">
						<button type="button" class="cg-btn cg-btn--ghost" data-cg-action="prefs-save"><?php esc_html_e( 'Save preferences', 'consentinel-cookie-consent' ); ?></button>
						<button type="button" class="cg-btn cg-btn--primary" data-cg-action="decline"><?php esc_html_e( 'Reject all', 'consentinel-cookie-consent' ); ?></button>
						<button type="button" class="cg-btn cg-btn--primary" data-cg-action="accept"><?php esc_html_e( 'Accept all', 'consentinel-cookie-consent' ); ?></button>
					</footer>
					<?php echo wp_kses( $this->brandbar_html( 'preferences-logo' ), self::BRANDBAR_ALLOWED_HTML ); ?>
				</div>
			</div>
		</div>
		<?php
		// Floating launcher that reopens the preferences modal. Rendered OUTSIDE
		// #consentinel-root (which is hidden between interactions) so it persists
		// after the visitor has chosen. It carries the same CSS-variable style
		// string as the banner so its accent/contrast colors track the theme even
		// though it isn't a child of the root. CSS hides it while the banner or
		// modal is open (html.cg-open). data-cg-action="reopen" is handled by the
		// document-level listener in banner.js — the same action the
		// [consentinel_preferences] link uses.
		if ( ! empty( $settings['floating_button'] ) ) :
			?>
			<button type="button" id="consentinel-fab" class="cg-fab" data-cg-action="reopen" style="<?php echo esc_attr( $style ); ?>" title="<?php esc_attr_e( 'Cookie preferences', 'consentinel-cookie-consent' ); ?>" aria-label="<?php esc_attr_e( 'Cookie preferences', 'consentinel-cookie-consent' ); ?>">
				<span class="cg-fab__icon" aria-hidden="true"></span>
			</button>
			<?php
		endif;
	}

	/**
	 * Build the inline CSS custom properties that theme the banner from the
	 * saved colors. These map to the variables banner.css consumes: accent →
	 * --cg-accent, background → --cg-bg, border → --cg-border, title →
	 * --cg-title, text → --cg-fg (body text, links separator, and ghost-button
	 * text). Two auto-contrast text colors are computed too: --cg-accent-fg for
	 * text on the accent (the primary "Accept" button label and the toggle knob
	 * on its accent-colored track), and --cg-bg-fg for muted text on the
	 * banner/modal background (e.g. the per-category descriptions) — both keep
	 * their content legible instead of white-on-white / dark-on-dark whatever
	 * colors are chosen. --cg-brand-strip is the "Powered by Consentinel"
	 * strip: the background with 7% of --cg-bg-fg blended in, opaque, the same
	 * value Cloud's banner computes. Values are stored pre-sanitized as hex colors; the
	 * caller still esc_attr()s the whole string. The banner otherwise inherits
	 * theme / Elementor typography, so these only override color.
	 */
	protected function banner_css_vars( array $settings ): string {
		$font = consentinel_font_stack(
			(string) ( $settings['banner_font'] ?? 'system' ),
			(string) ( $settings['banner_font_custom'] ?? '' )
		);
		return sprintf(
			'--cg-accent:%1$s;--cg-accent-fg:%2$s;--cg-bg:%3$s;--cg-bg-fg:%4$s;--cg-border:%5$s;--cg-title:%6$s;--cg-fg:%7$s;--cg-font:%8$s;--cg-font-size:%9$dpx;--cg-title-size:%10$dpx;--cg-radius:%11$dpx;--cg-btn-radius:%12$dpx;--cg-btn-transform:%13$s;--cg-brand-strip:%14$s',
			$settings['accent_color'],
			consentinel_contrast_color( $settings['accent_color'] ),
			$settings['banner_bg_color'],
			consentinel_contrast_color( $settings['banner_bg_color'] ),
			$settings['banner_border_color'],
			$settings['banner_title_color'],
			$settings['banner_text_color'],
			$font,
			(int) $settings['banner_font_size'],
			(int) $settings['banner_title_size'],
			(int) $settings['banner_radius'],
			(int) $settings['banner_button_radius'],
			( ( $settings['banner_button_case'] ?? 'none' ) === 'uppercase' ) ? 'uppercase' : 'none',
			consentinel_mix_color(
				consentinel_contrast_color( $settings['banner_bg_color'] ),
				$settings['banner_bg_color'],
				0.07
			)
		);
	}

	/**
	 * wp_kses() allowlist for every echo site that prints brandbar_html(),
	 * prefs_heading_icon_html(), or the policy-link-separator markup built
	 * from those same parts (frontend banner links, and the admin settings-
	 * tab live preview, which additionally needs `tabindex` on its inert
	 * preview links — see class-admin.php's render_banner_preview()).
	 *
	 * PUBLIC: the wp.org review requires escaping AT THE ECHO (defense #2,
	 * on top of the helpers already building escaped parts), so every call
	 * site below now wraps its echo in `wp_kses( ..., self::BRANDBAR_ALLOWED_HTML )`
	 * — including class-admin.php's, which references this constant across
	 * the class boundary because the preview markup is byte-for-byte the
	 * same shape. dev/tests round-trips it against real helper output
	 * (`wp_kses( $html, self::BRANDBAR_ALLOWED_HTML ) === $html` must hold —
	 * if wp_kses strips anything, the allowlist is wrong and the UI silently
	 * loses markup).
	 */
	public const BRANDBAR_ALLOWED_HTML = [
		'div'  => [ 'class' => [] ],
		'a'    => [ 'class' => [], 'href' => [], 'target' => [], 'rel' => [], 'aria-label' => [], 'tabindex' => [] ],
		'span' => [ 'class' => [], 'aria-hidden' => [] ],
	];

	/**
	 * "Powered by Consentinel" branding strip shown at the foot of the banner
	 * and the preferences modal. Returns '' when branding is disabled.
	 *
	 * OFF unless the site owner turns it on (Settings → Banner → "Powered by
	 * Consentinel"). The default lives in Settings::defaults(); see the note
	 * there for why opt-IN is a WordPress.org distribution requirement rather
	 * than a preference. The `consentinel_show_branding` filter still overrides
	 * the setting in both directions, so an existing white-label deployment
	 * that already calls:
	 *   add_filter( 'consentinel_show_branding', '__return_false' );
	 * keeps working unchanged.
	 */
	protected function brandbar_html( string $placement ): string {
		if ( ! apply_filters( 'consentinel_show_branding', (bool) Settings::get( 'show_branding' ) ) ) {
			return '';
		}
		// The logo is a CSS mask (banner.css, assets/img/consentinel-logo-black.svg),
		// not an <img>: A mask is painted with --cg-bg-fg, so the logo is black
		// or white, whichever reads better on the owner's background, the same
		// way the cookie and the shield are drawn. The link's aria-label is its
		// accessible name; the drawn logo is decorative.
		return sprintf(
			'<div class="cg-brandbar"><a class="cg-brandbar__link" href="%s" target="_blank" rel="noopener noreferrer" aria-label="%s"><span class="cg-brandbar__logo" aria-hidden="true"></span></a></div>',
			esc_url( $this->brand_url( $placement ) ),
			esc_attr__( 'Consentinel — cookie consent by sliStudios', 'consentinel-cookie-consent' )
		);
	}

	/**
	 * Consentinel mark in the preferences-modal header, linked to the marketing
	 * site. Gated on the same setting + `consentinel_show_branding` filter as
	 * the brandbar: with branding off the mark still renders, it just stops
	 * being an outbound link, so a white-labelled modal advertises nothing.
	 * Keeping the glyph is deliberate — it is a visual affordance for the
	 * dialog heading, not a credit, and removing it would leave a bare heading.
	 */
	protected function prefs_heading_icon_html(): string {
		$icon = '<span class="cg-heading-icon cg-heading-icon--shield" aria-hidden="true"></span>';
		if ( ! apply_filters( 'consentinel_show_branding', (bool) Settings::get( 'show_branding' ) ) ) {
			return $icon;
		}
		return sprintf(
			'<a class="cg-heading-icon-link" href="%s" target="_blank" rel="noopener noreferrer" aria-label="%s">%s</a>',
			esc_url( $this->brand_url( 'preferences-icon' ) ),
			esc_attr__( 'Consentinel — cookie consent by sliStudios', 'consentinel-cookie-consent' ),
			$icon
		);
	}

	/**
	 * Outbound link to consentinel.co, UTM-tagged so the marketing site can tell
	 * which site sent the visitor and which part of the widget they clicked.
	 * $placement is one of 'banner-logo' (brandbar under the banner),
	 * 'preferences-logo' (brandbar under the modal) or 'preferences-icon' (the
	 * mark beside the modal heading) and lands in utm_content; utm_source is the
	 * host of this site's home URL.
	 *
	 * add_query_arg() does NOT encode what it is handed (build_query() passes
	 * $urlencode = false), so the host — the one value that isn't a literal
	 * slug, and that can carry a non-ASCII IDN — is encoded here.
	 */
	protected function brand_url( string $placement ): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return add_query_arg(
			[
				'utm_source'   => $host !== '' ? rawurlencode( strtolower( $host ) ) : 'wordpress',
				'utm_medium'   => 'referral',
				'utm_campaign' => 'wp-plugin',
				'utm_content'  => $placement,
			],
			'https://consentinel.co/'
		);
	}

	public function preferences_shortcode(): string {
		return '<button type="button" class="cg-link" data-cg-action="reopen">' . esc_html__( 'Cookie preferences', 'consentinel-cookie-consent' ) . '</button>';
	}

	public function dns_shortcode(): string {
		if ( ! Consent::show_do_not_sell() ) {
			return '';
		}
		$text = Settings::get( 'do_not_sell_text' );
		return '<button type="button" class="cg-link" data-cg-action="dns">' . esc_html( $text ) . '</button>';
	}

	public function withdraw_shortcode( $atts = [] ): string {
		$atts  = shortcode_atts( [ 'label' => __( 'Withdraw Consent', 'consentinel-cookie-consent' ) ], (array) $atts );
		$label = sanitize_text_field( $atts['label'] );
		return '<button type="button" class="cg-link" data-cg-action="withdraw">' . esc_html( $label ) . '</button>';
	}

	protected function boot_data(): array {
		$settings = Settings::get();
		$report   = Scanner::get_report();

		// Only surface trackers that the live check confirmed are actually
		// loading. "Present in source" or "unverified" doesn't warrant
		// alerting the visitor — those states are an admin concern only.
		$detected_by_cat = [];
		foreach ( $report['hits'] as $hit ) {
			if ( Scanner::status_for( $hit['tracker']['id'] ) !== 'active' ) {
				continue;
			}
			$cat                       = $settings['tracker_overrides'][ $hit['tracker']['id'] ] ?? $hit['tracker']['category'];
			$detected_by_cat[ $cat ][] = [
				'name'   => $hit['tracker']['name'],
				'vendor' => $hit['tracker']['vendor'],
				'data'   => $hit['tracker']['data'],
			];
		}

		return [
			'cookie'            => Consent::COOKIE_NAME,
			'cookiePath'        => $this->cookie_path(),
			'lifetime'          => (int) $settings['consent_lifetime'],
			'bannerEnabled'     => ! empty( $settings['banner_enabled'] ),
			'googleConsentMode' => ! empty( $settings['google_consent_mode'] ),
			'mode'              => Settings::compliance_mode( $settings ),
			'restUrl'           => esc_url_raw( rest_url( Consent::REST_NAMESPACE . '/record' ) ),
			// DEAD SINCE 0.2.74, KEPT ON PURPOSE UNTIL 0.2.77.
			//
			// banner.js no longer sends X-WP-Nonce — see the note on send() for
			// why sending it could only ever fail a legitimate visitor. This key
			// stays because an OLDER cached banner.js still reads it and sends
			// `data.nonce || ''`. Delete the key and that becomes an EMPTY
			// X-WP-Nonce header, which is isset() to core, therefore verified,
			// therefore REJECTED — turning a combination that currently works
			// into total consent loss. New-HTML-with-old-JS is not hypothetical
			// here: both live sites run query-string-stripping optimizers, which
			// is exactly the 2026-08-17 stale-asset incident. Three releases
			// matches the predecessor shim window in dev/bin/lib-release.php.
			// Pinned by dev/tests/test-consent-write.php.
			'nonce'             => wp_create_nonce( 'wp_rest' ),
			// The version PHP EXPECTS the loaded banner.js to be. banner.js
			// carries its own hardcoded version and compares the two, which is
			// the only way to catch a stale cached copy: the file on disk is
			// current, so no server-side check can see that a CDN is serving an
			// older one. See Asset_Version.
			'version'           => CONSENTINEL_VERSION,
			'versionReportUrl'  => esc_url_raw( rest_url( Consent::REST_NAMESPACE . '/asset-version' ) ),
			'categories'        => consentinel_category_labels(),
			'detected'          => $detected_by_cat,
			'defaultState'      => $settings['category_state'],
			// Only the first-party, non-HttpOnly cookies are reachable from JS;
			// Consent::record() expires the HttpOnly ones server-side.
			'purgeCookies'      => consentinel_purge_cookie_map( (array) $settings['tracker_overrides'] ),
			'dnsText'           => $settings['do_not_sell_text'],
			'i18n'              => [
				'noneDetected'  => __( 'No third-party trackers detected in this category.', 'consentinel-cookie-consent' ),
				'detectedIn'    => __( 'Detected on this site:', 'consentinel-cookie-consent' ),
				'detectedTitle' => __( 'Trackers detected on this site', 'consentinel-cookie-consent' ),
				'saved'         => __( 'Preferences saved.', 'consentinel-cookie-consent' ),
				'optedOut'      => __( 'You have opted out.', 'consentinel-cookie-consent' ),
			],
		];
	}

	/**
	 * Cookie path scoped to this site. On a subdirectory multisite
	 * (example.com/site-b/) this keeps each subsite's consent cookie
	 * separate — a bare path=/ would let one subsite read and overwrite
	 * another's choice. Subdomain multisite and single-site both resolve
	 * to "/", which is correct for them.
	 */
	protected function cookie_path(): string {
		$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return ( is_string( $path ) && $path !== '' ) ? $path : '/';
	}
}
