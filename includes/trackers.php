<?php
/**
 * Catalog of known trackers. Each entry:
 *   - id:         stable slug
 *   - name:       display name
 *   - vendor:     company / owner
 *   - category:   analytics | marketing | functional | social
 *   - patterns:   regex fragments (without delimiters) used to detect the tracker
 *                 in HTML/JS source. Patterns are case-insensitive.
 *   - cookies:    representative cookie name prefixes set by this tracker
 *   - data:       short human-readable description of personal data exposed.
 *                 PUBLIC COPY, not an admin hint: Cloud's cookie-policy
 *                 generator (apps/dashboard/lib/policy.ts) prints it verbatim
 *                 in the customer's published cookie policy. Describe WHAT
 *                 DATA MOVES and nothing more — never a consent or legal
 *                 conclusion ("usually consent-exempt", "can be consentless",
 *                 "GDPR concern"). That varies by jurisdiction and is not ours
 *                 to state in a document a business publishes as its own.
 *                 Cloud's tests/e2e/catalog-copy.spec.ts refuses that wording
 *                 in the generated catalog.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function consentinel_tracker_catalog(): array {
	return [
		[
			'id'       => 'ga4',
			'name'     => 'Google Analytics 4',
			'vendor'   => 'Google',
			'category' => 'analytics',
			'patterns' => [ 'googletagmanager\.com/gtag/js', 'gtag\(\s*[\'"]config[\'"]\s*,\s*[\'"]G-' ],
			'cookies'  => [ '_ga', '_gid', '_gat' ],
			'data'     => 'IP address, device, behavior, pseudonymous user ID.',
		],
		[
			'id'       => 'gtm',
			'name'     => 'Google Tag Manager',
			'vendor'   => 'Google',
			'category' => 'marketing',
			'patterns' => [ 'googletagmanager\.com/gtm\.js', 'GTM-[A-Z0-9]{4,}' ],
			'cookies'  => [ '_gcl', '_dc_gtm_' ],
			'data'     => 'Container that loads other trackers; data depends on tags inside.',
		],
		[
			'id'       => 'ua',
			'name'     => 'Google Universal Analytics (legacy)',
			'vendor'   => 'Google',
			'category' => 'analytics',
			'patterns' => [ 'google-analytics\.com/analytics\.js', 'UA-\d{4,}-\d+' ],
			'cookies'  => [ '_ga', '_gid', '__utm' ],
			'data'     => 'IP, device, pages viewed, click events.',
		],
		[
			'id'       => 'gads',
			'name'     => 'Google Ads / Conversion',
			'vendor'   => 'Google',
			'category' => 'marketing',
			'patterns' => [ 'googleadservices\.com', 'AW-\d{8,}' ],
			'cookies'  => [ '_gcl_au', '_gcl_aw' ],
			'data'     => 'Conversion linkage, advertising ID.',
		],
		[
			'id'       => 'fbq',
			'name'     => 'Meta Pixel',
			'vendor'   => 'Meta',
			'category' => 'marketing',
			'patterns' => [ 'connect\.facebook\.net/[^/]+/fbevents\.js', 'fbq\(\s*[\'"]init[\'"]' ],
			'cookies'  => [ '_fbp', 'fr' ],
			'data'     => 'Browsing behavior, conversion events, Facebook user linkage.',
		],
		[
			'id'       => 'hotjar',
			'name'     => 'Hotjar',
			'vendor'   => 'Hotjar',
			'category' => 'analytics',
			'patterns' => [ 'static\.hotjar\.com', 'hotjar\.com/c/hotjar-' ],
			'cookies'  => [ '_hjSession', '_hjid' ],
			'data'     => 'Session recordings, heatmaps, click paths.',
		],
		[
			'id'       => 'clarity',
			'name'     => 'Microsoft Clarity',
			'vendor'   => 'Microsoft',
			'category' => 'analytics',
			'patterns' => [ 'clarity\.ms/tag/', 'www\.clarity\.ms' ],
			'cookies'  => [ '_clck', '_clsk' ],
			'data'     => 'Session recordings, behavioral analytics.',
		],
		[
			'id'       => 'linkedin',
			'name'     => 'LinkedIn Insight',
			'vendor'   => 'LinkedIn',
			'category' => 'marketing',
			'patterns' => [ 'snap\.licdn\.com/li\.lms-analytics', '_linkedin_partner_id' ],
			'cookies'  => [ 'li_sugr', 'bcookie', 'lidc' ],
			'data'     => 'Professional profile linkage, conversion tracking.',
		],
		[
			'id'       => 'tiktok',
			'name'     => 'TikTok Pixel',
			'vendor'   => 'TikTok',
			'category' => 'marketing',
			'patterns' => [ 'analytics\.tiktok\.com', 'ttq\.load\(' ],
			'cookies'  => [ '_ttp' ],
			'data'     => 'Ad targeting, conversion events.',
		],
		[
			'id'       => 'pinterest',
			'name'     => 'Pinterest Tag',
			'vendor'   => 'Pinterest',
			'category' => 'marketing',
			'patterns' => [ 's\.pinimg\.com/ct/core\.js', 'pintrk\(' ],
			'cookies'  => [ '_pinterest_ct_ua', '_pin_unauth' ],
			'data'     => 'Ad targeting, conversion events.',
		],
		[
			'id'       => 'twitter',
			'name'     => 'X / Twitter Pixel',
			'vendor'   => 'X',
			'category' => 'marketing',
			'patterns' => [ 'static\.ads-twitter\.com/uwt\.js', 'twq\(' ],
			'cookies'  => [ 'personalization_id' ],
			'data'     => 'Ad targeting, conversion events.',
		],
		[
			'id'       => 'youtube',
			'name'     => 'YouTube Embeds',
			'vendor'   => 'Google',
			'category' => 'marketing',
			'patterns' => [ 'youtube\.com/embed/', 'youtube-nocookie\.com/embed/' ],
			'cookies'  => [ 'VISITOR_INFO1_LIVE', 'YSC' ],
			'data'     => 'Watch history, ad targeting (less so for youtube-nocookie).',
		],
		[
			'id'       => 'vimeo',
			'name'     => 'Vimeo Embeds',
			'vendor'   => 'Vimeo',
			'category' => 'functional',
			'patterns' => [ 'player\.vimeo\.com/video/' ],
			'cookies'  => [ 'vuid' ],
			'data'     => 'Playback preferences and viewer ID.',
		],
		[
			'id'       => 'gmaps',
			'name'     => 'Google Maps',
			'vendor'   => 'Google',
			'category' => 'functional',
			// Three forms, because Google Maps embeds arrive three ways:
			//   1. the JavaScript API,
			//   2. the "Embed a map" share iframe,
			//   3. maps.google.com/maps?…&output=embed — what Elementor's
			//      Google Maps widget generates, and previously undetected
			//      (found on a live Elementor site 2026-07-21; the blocker
			//      already gated maps.google.com, so the scan reported "not
			//      loading" for a map it was actively blocking).
			// Form 3 keys on `output=embed`, which is what actually makes that
			// URL an embed rather than a link. Neither a bare
			// maps\.google\.com nor maps\.google\.com/maps is narrow enough —
			// both also match <a href="https://maps.google.com/maps?q=…">, an
			// ordinary directions link that transmits nothing until clicked
			// and navigates away when it does. Reporting that as a tracker
			// loading on the page would be a false statement, and it reaches
			// visitors via the preferences modal's "detected on this site".
			// Known limit: an iframe pointing at maps.google.com WITHOUT
			// output=embed is not matched here. Google does not render a map
			// for that form, and the blocker gates the host regardless.
			'patterns' => [ 'maps\.googleapis\.com/maps/api', 'google\.com/maps/embed', 'maps\.google\.com/maps\?[^"\']*output=embed' ],
			'cookies'  => [ 'NID' ],
			'data'     => 'IP, approximate location, device fingerprint.',
		],
		[
			'id'       => 'fonts',
			'name'     => 'Google Fonts (CDN)',
			'vendor'   => 'Google',
			'category' => 'functional',
			'patterns' => [ 'fonts\.googleapis\.com', 'fonts\.gstatic\.com' ],
			'cookies'  => [],
			'data'     => 'Web-font delivery; transmits visitor IP and referrer to Google when font files are fetched.',
		],
		[
			// Necessary, not functional: site owners deploy reCAPTCHA to protect
			// forms from spam and abuse — security infrastructure they switched on
			// deliberately. Consequences of this classification, all intended:
			// _GRECAPTCHA is no longer purged on decline (purgeCookieMap skips
			// 'necessary'), the modal shows it as always-on, and it is exempt from
			// the scan verdict. NOTE this is a POSITION, not a neutral fact —
			// reCAPTCHA does fingerprint; legitimate-interest for anti-fraud is
			// defensible but not uncontested.
			'id'       => 'recaptcha',
			'name'     => 'Google reCAPTCHA',
			'vendor'   => 'Google',
			'category' => 'necessary',
			'patterns' => [ 'google\.com/recaptcha/api', 'gstatic\.com/recaptcha' ],
			'cookies'  => [ '_GRECAPTCHA' ],
			'data'     => 'Behavioral signals, device fingerprint.',
		],
		[
			'id'       => 'intercom',
			'name'     => 'Intercom',
			'vendor'   => 'Intercom',
			'category' => 'functional',
			'patterns' => [ 'widget\.intercom\.io', 'js\.intercomcdn\.com' ],
			'cookies'  => [ 'intercom-' ],
			'data'     => 'Chat identity, session state.',
		],
		[
			'id'       => 'hubspot',
			'name'     => 'HubSpot',
			'vendor'   => 'HubSpot',
			'category' => 'marketing',
			'patterns' => [ 'js\.hs-scripts\.com', 'js\.hs-analytics\.net' ],
			'cookies'  => [ '__hstc', '__hssrc', 'hubspotutk' ],
			'data'     => 'Visitor identity, CRM linkage, behavior.',
		],
		[
			'id'       => 'segment',
			'name'     => 'Segment',
			'vendor'   => 'Twilio',
			'category' => 'analytics',
			'patterns' => [ 'cdn\.segment\.com/analytics\.js', 'analytics\.load\(' ],
			'cookies'  => [ 'ajs_anonymous_id', 'ajs_user_id' ],
			'data'     => 'Pipes behavior to many downstream tools.',
		],
		[
			'id'       => 'mixpanel',
			'name'     => 'Mixpanel',
			'vendor'   => 'Mixpanel',
			'category' => 'analytics',
			'patterns' => [ 'cdn\.mxpnl\.com', 'mixpanel\.init\(' ],
			'cookies'  => [ 'mp_' ],
			'data'     => 'Behavioral events, user identity.',
		],
		[
			'id'       => 'amplitude',
			'name'     => 'Amplitude',
			'vendor'   => 'Amplitude',
			'category' => 'analytics',
			'patterns' => [ 'cdn\.amplitude\.com', 'amplitude\.getInstance\(' ],
			'cookies'  => [ 'amplitude_id' ],
			'data'     => 'Behavioral events, user identity.',
		],
		[
			'id'       => 'matomo',
			'name'     => 'Matomo',
			'vendor'   => 'Matomo',
			'category' => 'analytics',
			'patterns' => [ 'matomo\.js', 'piwik\.js' ],
			'cookies'  => [ '_pk_id', '_pk_ses', '_pk_ref' ],
			'data'     => 'Behavioral analytics: page views, events and a visitor identifier, sent to the site\'s own or Matomo\'s hosted instance.',
		],
		[
			'id'       => 'cloudflare-insights',
			'name'     => 'Cloudflare Web Analytics',
			'vendor'   => 'Cloudflare',
			'category' => 'analytics',
			'patterns' => [ 'static\.cloudflareinsights\.com/beacon' ],
			'cookies'  => [],
			'data'     => 'Page-view and performance measurement via a beacon; sets no cookies and uses no browser storage.',
		],
		[
			'id'       => 'pagesense',
			'name'     => 'Zoho PageSense',
			'vendor'   => 'Zoho',
			'category' => 'analytics',
			// Match the script PATH, not the bare host. Sites routinely emit
			// <link rel="dns-prefetch"|"preconnect" href="//cdn.pagesense.io">,
			// which is only a connection hint — matching the host alone would
			// report PageSense as loading on pages where it never runs.
			// 'pagesenseCode' / '_ps_conf' catch the inline "Smart Code" variant.
			'patterns' => [ 'cdn\.pagesense\.io/js/', 'pagesenseCode', '_ps_conf' ],
			// First-party cookies PageSense writes on the site's own domain.
			// 'sales_' is the project cookie prefix (sales_<projectId>).
			// zsc/zsd/zsr concatenate the project id with no separator, so they
			// need the '*' loose-prefix form. Deliberately omitted: 'zfccn' and
			// 'zalb_*', which live on pagesense-collector / pagesense-hb domains
			// — third-party, so no consent tool can delete them.
			// The zab* names are enumerated individually rather than wildcarded:
			// 'zab*' would MISS 'zabUserId' (6 chars after the stem) under the
			// >=8 loose-prefix rule. 'zabBotScore' was found surviving a decline
			// on a live client site 2026-07-18.
			'cookies'  => [
				'ps_payloadSeqId',
				'sales_',
				'zabBotScore',
				'zabHMBucket',
				'zabUserId',
				'zft-sdc',
				'zps-tgr-dts',
				'zsc*',
				'zsd*',
				'zsr*',
			],
			'data'     => 'Session recordings, heatmaps, click paths, A/B test assignment.',
		],
		[
			'id'       => 'zoho-salesiq',
			'name'     => 'Zoho SalesIQ',
			'vendor'   => 'Zoho',
			'category' => 'functional',
			// The loader is inline: it sets $zoho.salesiq, tags the inline block
			// id="zsiqchat", and injects id="zsiqscript" pointing at the widget.
			// All four survive minification, and none appear on unrelated sites.
			'patterns' => [ 'salesiq\.zohopublic\.com', 'zsiqchat', 'zsiqscript', '\$zoho\.salesiq' ],
			// First-party cookie is <portal>-_zldp — the portal name differs per
			// install, hence the suffix form. The siq1.* cookies live on
			// .zoho.com (third-party) and are unreachable, so they are omitted.
			'cookies'  => [ '*-_zldp', '*-_zldt' ],
			'data'     => 'Chat transcripts, visitor tracking and page history, session identity.',
		],
		[
			// Field-sourced 2026-07-17: surfaced by the cloud crawler's
			// unrecognized-domains bucket on a Shopify store (1,000+ requests).
			'id'       => 'klaviyo',
			'name'     => 'Klaviyo',
			'vendor'   => 'Klaviyo',
			'category' => 'marketing',
			'patterns' => [ 'static\.klaviyo\.com', 'klaviyo\.js\?company_id', '_learnq' ],
			// __kla_id: first-party base64 identity cookie the onsite JS sets.
			'cookies'  => [ '__kla_id' ],
			'data'     => 'Browsing and cart activity resolved to an email/SMS marketing identity.',
		],
		[
			// Field-sourced 2026-07-17 (same crawl): review widget with its own
			// telemetry endpoint (tracking.aws.judge.me). Functional because
			// blocking it outright hides a store's product reviews.
			'id'       => 'judgeme',
			'name'     => 'Judge.me',
			'vendor'   => 'Judge.me',
			'category' => 'functional',
			'patterns' => [ 'cdn\.judge\.me', 'judge\.me/shopify' ],
			'cookies'  => [],
			'data'     => 'Review-widget telemetry: product/page context and widget interactions.',
		],
		// Field-sourced 2026-07-17 (slistudios.com crawl, unrecognized bucket):
		// font/icon CDNs — functional like Google Fonts, same IP-transmission
		// concern, never blocked by default so typography doesn't break.
		[
			'id'       => 'adobe-fonts',
			'name'     => 'Adobe Fonts (Typekit)',
			'vendor'   => 'Adobe',
			'category' => 'functional',
			'patterns' => [ 'use\.typekit\.net' ],
			'cookies'  => [],
			'data'     => 'Web-font delivery; transmits visitor IP and site domain to Adobe for font licensing.',
		],
		[
			'id'       => 'fontawesome',
			'name'     => 'Font Awesome Kit',
			'vendor'   => 'Fonticons',
			'category' => 'functional',
			'patterns' => [ 'kit\.fontawesome\.com' ],
			'cookies'  => [],
			'data'     => 'Icon-kit delivery; transmits visitor IP and referrer to Fonticons.',
		],
		[
			'id'       => 'bunny-fonts',
			'name'     => 'Bunny Fonts',
			'vendor'   => 'BunnyWay',
			'category' => 'functional',
			'patterns' => [ 'fonts\.bunny\.net' ],
			'cookies'  => [],
			'data'     => 'Privacy-focused font CDN; receives visitor IP to serve font files.',
		],
		[
			// Beehive (WPMU DEV) is Matomo-powered but phones home to WPMU DEV's
			// own collection backend — distinct from self-hosted Matomo.
			'id'       => 'beehive',
			'name'     => 'Beehive Analytics (WPMU DEV)',
			'vendor'   => 'Incsub',
			'category' => 'analytics',
			'patterns' => [ 'analytics3\.wpmudev\.com' ],
			'cookies'  => [],
			'data'     => 'Page analytics collected to WPMU DEV\'s hosted backend (Matomo-based).',
		],
		[
			// Cloudflare bot management. Set by the EDGE as a response header on
			// the HTML request itself, so there is no URL to match and no tag in
			// the document: this entry carries NO patterns and NO domains, and
			// exists so the cookie resolves to a named service instead of
			// rendering as an unattributed row in the customer's published
			// cookie policy. Measured 2026-08-28 on a freshly launched WP Engine
			// site with no plugins and no analytics installed at all
			// (wpcons01.wpenginepowered.com):
			//   set-cookie: __cf_bm=...; HttpOnly; Secure; SameSite=None; ~30min
			//
			// 'necessary', same position as reCAPTCHA above, with the same
			// consequences intended: no purge rule (consentinel_purge_cookie_map
			// skips 'necessary'), always-on in the modal, exempt from the scan
			// verdict. One difference from reCAPTCHA is worth stating rather
			// than glossing: reCAPTCHA is switched on by the SITE OWNER, while
			// __cf_bm is set by their HOST and on managed platforms the owner
			// often cannot turn it off. It remains strictly-necessary security
			// infrastructure in function, and classifying it 'gated' would print
			// a permanent, unfixable exposure on every Cloudflare-fronted site.
			// It is HttpOnly regardless, so no client-side blocker or purge can
			// touch it under any classification — a block or purge rule here
			// would be a claim with nothing behind it.
			'id'       => 'cloudflare-bot',
			'name'     => 'Cloudflare Bot Management',
			'vendor'   => 'Cloudflare',
			'category' => 'necessary',
			'patterns' => [],
			'cookies'  => [ '__cf_bm' ],
			'data'     => 'Bot-detection state tied to a short-lived browser fingerprint; set by the CDN edge, not by the site.',
		],
		[
			// Cloudflare "JavaScript Detections" (JSD) — the bot-detection probe
			// injected at the EDGE, after PHP has finished, so no
			// script_loader_tag filter and no output-buffer rewrite can reach it
			// (PLATFORM-LIMITS: edge injection, the one emission mechanism with
			// no server-side fix). Measured on the same freshly launched WP
			// Engine site, 2026-08-28: an inline script appended after </body>
			// creates a hidden 1x1 iframe, loads
			// /cdn-cgi/challenge-platform/h/b/scripts/jsd/<id>/main.js inside it,
			// and POSTs device signals to
			// /cdn-cgi/challenge-platform/h/b/jsd/oneshot/... — collection AND
			// transmission, on the site's own origin, before any consent
			// interaction exists on the page.
			//
			// NO consentinel_tracker_domains() entry, deliberately, and that
			// omission is the load-bearing part. That map is a BLOCKLIST: listing
			// this path would let an operator flip the mode to 'always' and have
			// the blocker strip Cloudflare's challenge platform, which also
			// serves the interstitials a visitor must pass to reach the site —
			// so the "fix" could lock real visitors out. It would also buy
			// nothing: the probe runs inside a child realm the blocker never
			// patches, and its requests are first-party. Detection only, via the
			// pattern below, which the live-check reads out of the served HTML
			// where the injected loader IS visible.
			'id'       => 'cloudflare-jsd',
			'name'     => 'Cloudflare Bot Detection (JSD)',
			'vendor'   => 'Cloudflare',
			'category' => 'necessary',
			'patterns' => [ 'cdn-cgi/challenge-platform' ],
			'cookies'  => [],
			'data'     => 'Device and browser signals collected in a hidden same-origin iframe and posted back to the site\'s own /cdn-cgi/ path.',
		],
	];
}

function consentinel_category_labels(): array {
	return [
		'necessary'  => __( 'Strictly necessary', 'consentinel-cookie-consent' ),
		'functional' => __( 'Functional', 'consentinel-cookie-consent' ),
		'analytics'  => __( 'Analytics', 'consentinel-cookie-consent' ),
		'marketing'  => __( 'Marketing', 'consentinel-cookie-consent' ),
		'social'     => __( 'Social', 'consentinel-cookie-consent' ),
	];
}

/**
 * THIS IS A BLOCKLIST. The plugin never contacts any host listed here.
 *
 * Stated first and in these words because automated review tooling reads this
 * array as evidence of undocumented third-party service use — WordPress.org's
 * pre-review did exactly that on 2026-08-24, and the `Offloading` PHPCS sniff
 * trips on it for the same reason. Every entry is a domain the plugin
 * PREVENTS a visitor's browser from reaching until that visitor consents.
 * That is the product.
 *
 * The one genuine external service, the optional Consentinel Cloud, is
 * documented in readme.txt under `== External services ==` with links to its
 * terms, privacy policy and DPA.
 *
 * Network hostnames (substring-matched against request URLs) the runtime
 * blocker can intercept for each tracker. This is separate from the scan
 * `patterns` (which are regexes over source/HTML): here we need the actual
 * domains a browser connects to so a blocking mode can be enforced live.
 *
 * Trackers absent from this map (e.g. self-hosted Matomo, whose domain
 * varies) can't be domain-blocked at runtime — they still work via the
 * manual `type="text/plain" data-consent` tagging path.
 *
 * @return array<string,string[]> tracker id => list of domains/URL fragments
 */
function consentinel_tracker_domains(): array {
	return [
		'ga4'                 => [ 'googletagmanager.com/gtag/js', 'google-analytics.com', 'analytics.google.com' ],
		'gtm'                 => [ 'googletagmanager.com/gtm.js' ],
		'ua'                  => [ 'google-analytics.com/analytics.js', 'google-analytics.com/ga.js' ],
		'gads'                => [ 'googleadservices.com', 'googlesyndication.com', 'doubleclick.net' ],
		'fbq'                 => [ 'connect.facebook.net', 'facebook.com/tr' ],
		'hotjar'              => [ 'static.hotjar.com', 'script.hotjar.com', 'vars.hotjar.com' ],
		'clarity'             => [ 'clarity.ms' ],
		'linkedin'            => [ 'snap.licdn.com', 'px.ads.linkedin.com' ],
		'tiktok'              => [ 'analytics.tiktok.com' ],
		'pinterest'           => [ 's.pinimg.com', 'ct.pinterest.com' ],
		'twitter'             => [ 'static.ads-twitter.com', 'analytics.twitter.com' ],
		'youtube'             => [ 'youtube.com/embed', 'youtube-nocookie.com/embed', 'i.ytimg.com' ],
		'vimeo'               => [ 'player.vimeo.com/video' ],
		'gmaps'               => [ 'maps.googleapis.com', 'google.com/maps/embed', 'maps.google.com' ],
		'fonts'               => [ 'fonts.googleapis.com', 'fonts.gstatic.com' ],
		// BLOCKLIST entry, not an asset source. This array names third-party
		// hosts the plugin PREVENTS the page from contacting; it never loads
		// anything from them. The sniff matches bare `gstatic.com` via
		// `(?<!fonts\.)gstatic\.com`, which is why the fonts.gstatic.com entry
		// two lines above is exempt and this one is not. reCAPTCHA genuinely
		// serves from www.gstatic.com/recaptcha, so the host cannot be
		// rewritten without breaking detection, and splitting the literal to
		// dodge the pattern would obscure the catalog to satisfy a linter.
		//
		// THE SUPPRESSION IS ON THE LINE ITSELF, not standing above it, and
		// that is load-bearing. A standalone `phpcs:ignore` covers exactly ONE
		// following line: inserting any tracker between the comment and this
		// entry silently moves the suppression onto the new line and lets this
		// one error again, breaking Plugin Check for a reason nobody would
		// connect to their edit. Demonstrated by mutation, 2026-08-22 — and the
		// suppression is still needed, confirmed the same way: gstatic.com
		// remains in the sniff's offloading host list, and removing this ignore
		// reproduces the error.
		'recaptcha'           => [ 'google.com/recaptcha', 'gstatic.com/recaptcha', 'recaptcha.net' ], // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- see the comment above; blocklist data, never an asset source.
		'intercom'            => [ 'widget.intercom.io', 'js.intercomcdn.com', 'api-iam.intercom.io' ],
		'hubspot'             => [ 'js.hs-scripts.com', 'js.hs-analytics.net', 'js.hsforms.net', 'track.hubspot.com' ],
		'segment'             => [ 'cdn.segment.com' ],
		'mixpanel'            => [ 'cdn.mxpnl.com', 'api.mixpanel.com', 'api-js.mixpanel.com' ],
		'amplitude'           => [ 'cdn.amplitude.com', 'api.amplitude.com', 'api2.amplitude.com' ],
		'cloudflare-insights' => [ 'static.cloudflareinsights.com', 'cloudflareinsights.com' ],
		// Loader + the Zoho-side collection beacons (field-observed 2026-07-17;
		// previously only the loader, so the beacons showed as "unrecognized").
		'pagesense'           => [ 'cdn.pagesense.io', 'pagesense-collect.zoho.com', 'pagesense-hb-collect.zoho.com' ],
		// Only the SalesIQ hosts — deliberately not the shared zohostatic/zohocdn
		// asset domains, which other Zoho products (and site features) rely on.
		'zoho-salesiq'        => [ 'salesiq.zohopublic.com', 'salesiq.zoho.com' ],
		// Matomo had no runtime rule, so it was detected but never blocked.
		// Matched as URL substrings (like the entries above) so both the hosted
		// builds and a self-hosted matomo.js/piwik.js are enforced.
		'matomo'              => [ 'analytics.wpmucdn.com', 'matomo.js', 'piwik.js' ],
		// One substring covers every Klaviyo subdomain observed in the field
		// (static, a, fast.a, static-tracking, static-forms).
		'klaviyo'             => [ 'klaviyo.com' ],
		// Covers cdn/cache/tracking.aws.judge.me; the imgix image host
		// (judgeme-public-images) deliberately does NOT match.
		'judgeme'             => [ 'judge.me' ],
		// typekit.net covers use./p.; fontawesome.com covers kit./ka-p./ka-f.
		'adobe-fonts'         => [ 'typekit.net' ],
		'fontawesome'         => [ 'fontawesome.com' ],
		'bunny-fonts'         => [ 'fonts.bunny.net' ],
		'beehive'             => [ 'analytics3.wpmudev.com' ],
	];
}

/**
 * Blocking modes and the default mode for a category. Privacy-sensitive
 * categories default to blocking until consent; necessary/functional default
 * to running (so fonts, maps, reCAPTCHA don't break out of the box). Admins
 * can override any tracker to any mode.
 */
function consentinel_blocking_modes(): array {
	return [
		'always' => __( 'Always block', 'consentinel-cookie-consent' ),
		'until'  => __( 'Block until consent', 'consentinel-cookie-consent' ),
		'never'  => __( 'Never block', 'consentinel-cookie-consent' ),
	];
}

function consentinel_default_mode( string $category ): string {
	return in_array( $category, [ 'analytics', 'marketing', 'social' ], true ) ? 'until' : 'never';
}

/**
 * Per-tracker overrides of the category-derived default mode.
 *
 * consentinel_default_mode() derives from category, which is right for almost
 * everything. Chat widgets are the exception: they sit in 'functional' because
 * blocking them removes a visible site feature, but they collect chat
 * transcripts, visitor tracking, page history and session identity — that must
 * follow the site's consent model, not bypass it.
 *
 * 'until' is exactly the required behaviour in BOTH compliance modes, because
 * compliance mode drives the default consent STATE rather than the block rules:
 *   opt-in  → category starts denied  → blocked until the visitor consents
 *   opt-out → category starts granted → runs until the visitor opts out
 *   auto    → WITHDRAWN 0.2.74; resolves to opt-in (see Settings::compliance_mode)
 *
 * @return array<string,string> tracker id => 'always' | 'until' | 'never'
 */
function consentinel_default_mode_overrides(): array {
	return [
		'zoho-salesiq' => 'until',
		'intercom'     => 'until',
	];
}

/**
 * CIPA (California Invasion of Privacy Act) litigation-risk tier per tracker.
 * These are the technologies serial plaintiffs target under the wiretapping
 * (§631/§632.7) and pen-register/trap-and-trace (§638.51) theories:
 *   high   — session-replay tools + advertising pixels that transmit visitor
 *            input/behavior to third parties (the primary lawsuit magnets).
 *   medium — analytics that capture IP/device fingerprints and pipe data out.
 * Trackers not listed carry lower/uncertain CIPA exposure. Returned as a map
 * (id => tier) rather than a per-entry field to keep the classification in one
 * readable place, like consentinel_tracker_domains().
 *
 * @return array<string,string> tracker id => 'high' | 'medium'
 */
function consentinel_cipa_risk(): array {
	return [
		// Session replay — wiretapping theory.
		'hotjar'       => 'high',
		'clarity'      => 'high',
		'pagesense'    => 'high',
		// Advertising pixels — third-party data sharing / pen-register theory.
		'fbq'          => 'high',
		'gads'         => 'high',
		'tiktok'       => 'high',
		'linkedin'     => 'high',
		'pinterest'    => 'high',
		'twitter'      => 'high',
		'hubspot'      => 'high',
		// Same ad/CRM-pixel theory as HubSpot: behavioral capture resolved to
		// a third-party-held email/SMS identity profile.
		'klaviyo'      => 'high',
		// IP / device analytics and data pipelines.
		'ga4'          => 'medium',
		'ua'           => 'medium',
		// Third-party chat: conversations are intercepted and stored by the
		// vendor, plus visitor page-history tracking — the §631 wiretapping
		// theory that "chat wiretapping" suits are built on. (HubSpot also runs
		// chat, but is already 'high' above as an ad/CRM pixel.)
		'zoho-salesiq' => 'medium',
		'intercom'     => 'medium',
		'gmaps'        => 'medium',
		'fonts'        => 'medium',
		'recaptcha'    => 'medium',
		// Edge-injected device fingerprinting; same transmission tier as
		// reCAPTCHA above. Exempt from the verdict ('necessary'), so this is a
		// triage label only.
		'cloudflare-jsd' => 'medium',
		'judgeme'      => 'medium',
		// Font CDNs: same IP-transmission tier as Google Fonts.
		'adobe-fonts'  => 'medium',
		'fontawesome'  => 'medium',
		'bunny-fonts'  => 'medium',
		'beehive'      => 'medium',
		'segment'      => 'medium',
		'mixpanel'     => 'medium',
		'amplitude'    => 'medium',
	];
}

function consentinel_cipa_risk_label( string $risk ): string {
	switch ( $risk ) {
		case 'high':
			return __( 'High CIPA risk', 'consentinel-cookie-consent' );
		case 'medium':
			return __( 'Medium CIPA risk', 'consentinel-cookie-consent' );
		default:
			return '';
	}
}

/**
 * Data profile per tracker — does the service actually collect data, or does
 * it merely receive an IP incidentally while returning bytes?
 *
 * This CANNOT be derived. judge.me sets no cookie yet reports widget
 * interaction telemetry; Google Fonts carries cipaRisk 'medium' yet sets
 * nothing and identifies no one. Cookie count and risk tier each misclassify
 * one of them, so this is an explicit editorial judgement like the CIPA map.
 *
 * Only meaningful for never-blocked trackers (a gated tracker is 'tracking'
 * by definition). Anything unlisted resolves to 'tracking' downstream —
 * failing toward the more serious classification.
 *
 * @return array<string,string> tracker id => 'asset' | 'tracking'
 */
function consentinel_data_profiles(): array {
	return [
		// Passive delivery: returns a file, sets no identifier.
		'fonts'       => 'asset',
		'adobe-fonts' => 'asset',
		'fontawesome' => 'asset',
		'bunny-fonts' => 'asset',
		// Never-blocked (blocking removes visible page content) but still
		// collecting: gmaps sets Google's NID advertising cookie and
		// fingerprints, vimeo sets a persistent viewer id, judge.me reports
		// interaction telemetry.
		'gmaps'       => 'tracking',
		'vimeo'       => 'tracking',
		'judgeme'     => 'tracking',
	];
}

/**
 * WCAG 2.x relative luminance (0–1) of an sRGB triple. Port of
 * relativeLuminance() in Cloud's packages/shared — keep the two in step.
 *
 * @param int $r Red 0–255.
 * @param int $g Green 0–255.
 * @param int $b Blue 0–255.
 * @return float
 */
function consentinel_relative_luminance( int $r, int $g, int $b ): float {
	$lin = static function ( int $c ): float {
		$v = $c / 255;
		return $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
	};
	return 0.2126 * $lin( $r ) + 0.7152 * $lin( $g ) + 0.0722 * $lin( $b );
}

/**
 * Pick a legible text color to place on top of a solid background color. Used
 * for the primary "Accept" button (background = the admin-chosen accent) and
 * for text on the banner background — otherwise a label can vanish
 * (white-on-white).
 *
 * Picks whichever text color gives the HIGHER WCAG contrast ratio: the soft
 * black #1a1a1a wherever it reaches AA (4.5:1), pure #000000 only on the narrow
 * band of mid-tones where the soft black cannot. Measured over every 24-bit
 * color the floor is 4.50:1 — exactly the AA line, by construction — so AA
 * body-text contrast on any color an admin can pick. Port of contrastColor() in Cloud's packages/shared; the admin preview's
 * JS carries a third copy. Keep all three byte-equivalent.
 *
 * REPLACES a YIQ brightness threshold (>= 150), which was a light-or-dark
 * guess rather than a contrast computation and bottomed out at 1.37:1 on
 * bright green, missing AA on 28.5% of backgrounds.
 *
 * @param string $hex Background color as #rgb or #rrggbb (with or without '#').
 * @return string '#1a1a1a', '#000000' or '#ffffff'.
 */
function consentinel_contrast_color( string $hex ): string {
	$hex = ltrim( trim( $hex ), '#' );
	if ( strlen( $hex ) === 3 ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	if ( strlen( $hex ) !== 6 || ! ctype_xdigit( $hex ) ) {
		return '#ffffff'; // matches the prior hardcoded default
	}
	$l     = consentinel_relative_luminance(
		(int) hexdec( substr( $hex, 0, 2 ) ),
		(int) hexdec( substr( $hex, 2, 2 ) ),
		(int) hexdec( substr( $hex, 4, 2 ) )
	);
	$ratio = static function ( float $lt ) use ( $l ): float {
		return ( max( $l, $lt ) + 0.05 ) / ( min( $l, $lt ) + 0.05 );
	};
	$soft  = $ratio( consentinel_relative_luminance( 26, 26, 26 ) );
	$white = $ratio( 1.0 );
	if ( max( $soft, $white ) >= 4.5 ) {
		return $soft >= $white ? '#1a1a1a' : '#ffffff';
	}
	return $ratio( 0.0 ) >= $white ? '#000000' : '#ffffff';
}

/**
 * The named font-family presets offered in the admin, keyed by the value stored
 * in the `banner_font` setting. Shared by the settings UI and the CSS emitters
 * so the label list and the resolver can never drift.
 */
function consentinel_font_presets(): array {
	return [
		'system' => __( 'System default', 'consentinel-cookie-consent' ),
		'theme'  => __( 'Inherit from theme', 'consentinel-cookie-consent' ),
		'sans'   => __( 'Sans-serif (Helvetica / Arial)', 'consentinel-cookie-consent' ),
		'serif'  => __( 'Serif (Georgia / Times)', 'consentinel-cookie-consent' ),
		'mono'   => __( 'Monospace', 'consentinel-cookie-consent' ),
		'custom' => __( 'Custom font family…', 'consentinel-cookie-consent' ),
	];
}

/**
 * Resolve the `banner_font` setting to a CSS font-family value for the
 * `--cg-font` custom property.
 *
 * 'theme' returns `inherit`, which is the ONLY value that opts back into the old
 * "blend into the theme" behavior — every other value makes the banner
 * self-contained. 'custom' returns the admin-supplied stack, sanitized to the
 * font-family token charset so it cannot break out of the inline style attribute
 * (letters, digits, spaces, commas, hyphens and quotes only); an empty/invalid
 * custom value falls back to the system stack.
 */
function consentinel_font_stack( string $key, string $custom = '' ): string {
	switch ( $key ) {
		case 'theme':
			return 'inherit';
		case 'sans':
			return '"Helvetica Neue", Helvetica, Arial, sans-serif';
		case 'serif':
			return 'Georgia, "Times New Roman", Times, serif';
		case 'mono':
			return 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
		case 'custom':
			$clean = preg_replace( '/[^A-Za-z0-9 ,\-\'"]/', '', $custom );
			$clean = trim( (string) $clean );
			if ( $clean !== '' ) {
				return mb_substr( $clean, 0, 200 );
			}
			// fall through to system when the custom value is empty/invalid
		case 'system':
		default:
			return '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif';
	}
}

/**
 * Cookie-name prefixes to remove when a category's consent is withdrawn,
 * grouped by the tracker's *resolved* category (admin overrides applied).
 * Built from each catalog entry's `cookies` field.
 *
 * Shared by both halves of the purge: Frontend localizes it for banner.js
 * (first-party, non-HttpOnly cookies) and Consent uses it server-side
 * (any cookie on our own domain, HttpOnly included).
 *
 * 'necessary' is never included. Prefixes shorter than 3 characters are
 * skipped — a name that short is ambiguous (Meta's 'fr' vs. a site's own 'fr'
 * locale cookie), and those are third-party-only cookies we cannot delete
 * anyway, so nothing is lost.
 *
 * @param array $tracker_overrides [ tracker_id => category ] admin overrides.
 * @return array [ category => [ prefix, … ] ]
 */
function consentinel_purge_cookie_map( array $tracker_overrides = [] ): array {
	$map = [];
	foreach ( consentinel_tracker_catalog() as $t ) {
		if ( empty( $t['cookies'] ) ) {
			continue;
		}
		$cat = $tracker_overrides[ $t['id'] ] ?? $t['category'];
		if ( $cat === 'necessary' ) {
			continue;
		}
		foreach ( $t['cookies'] as $prefix ) {
			// Measure the stem, so a wildcard form ('zsc*', '*-_zldp') isn't
			// judged by its wildcard.
			if ( strlen( trim( $prefix, '*' ) ) < 3 ) {
				continue;
			}
			$map[ $cat ][ $prefix ] = true; // key-dedupe across trackers
		}
	}
	foreach ( $map as $cat => $prefixes ) {
		$map[ $cat ] = array_keys( $prefixes );
	}
	return $map;
}

/**
 * Boundary-aware prefix match — the PHP twin of nameMatches() in banner.js.
 * '_ga' matches '_ga' and '_ga_WBWRRTL48E' but NOT '_gali'. A prefix that
 * already ends in a separator ('sales_') matches any suffix. Deliberately
 * conservative: under-deleting beats destroying a cookie that isn't the
 * tracker's. Keep the two implementations in sync.
 */
function consentinel_cookie_name_matches( string $name, string $prefix ): bool {
	// A LEADING '*' makes it a suffix match — for vendors that prepend a
	// per-install portal name (Zoho SalesIQ writes <portal>-_zldp, so the stem
	// differs on every site). Requires a real prefix before the suffix.
	if ( '' !== $prefix && '*' === $prefix[0] ) {
		$suffix = substr( $prefix, 1 );
		$len    = strlen( $suffix );
		if ( '' === $suffix || strlen( $name ) <= $len ) {
			return false;
		}
		return substr( $name, -$len ) === $suffix;
	}
	// A trailing '*' opts into a raw prefix match with no boundary check. Needed
	// for vendors that concatenate an id straight onto the name with no
	// separator (Zoho PageSense: zsc<projectId>, zsd…, zsr…). Use sparingly —
	// the boundary rule below is the safe default.
	if ( '' !== $prefix && '*' === substr( $prefix, -1 ) ) {
		$stem = substr( $prefix, 0, -1 );
		if ( '' === $stem || 0 !== strpos( $name, $stem ) ) {
			return false;
		}
		// Require a substantial id after the stem, so 'zsc*' cannot swallow an
		// unrelated short cookie such as a site's own 'zscore'. PageSense
		// appends a 32-character project id.
		return ( strlen( $name ) - strlen( $stem ) ) >= 8;
	}
	if ( $name === $prefix ) {
		return true;
	}
	if ( $prefix === '' || strpos( $name, $prefix ) !== 0 ) {
		return false;
	}
	$last = substr( $prefix, -1 );
	$next = substr( $name, strlen( $prefix ), 1 );
	return ! ctype_alnum( $last ) || ! ctype_alnum( $next );
}
