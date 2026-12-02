<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	const OPTION_KEY = 'consentinel_settings';

	/**
	 * MUST NOT be called before the 'init' hook. Three values below run
	 * through __(), and translating pre-init is a _doing_it_wrong() on
	 * WP 6.7+ once a translation file exists for the locale — a bug that is
	 * INVISIBLE until wp.org hosts a translation, then fires on every page
	 * load. get() and save() both call this, so the constraint is theirs
	 * too. The one early caller (Plugin::setup_site()'s settings seed, on
	 * plugins_loaded via boot()) defers to 'init' for exactly this reason.
	 * No sniff catches this class of bug; this comment is the tripwire.
	 */
	public static function defaults(): array {
		return [
			'banner_enabled'       => true,
			'mode'                 => 'optin',  // auto | optin | optout — DEFAULT is 'optin' (the CIPA-safe posture: block non-essential until consent for everyone). Only affects fresh installs; existing sites keep their saved mode (no migration).
			'banner_position'      => 'bottom',
			'banner_layout'        => 'box',   // bar | box
			'banner_box_align'     => 'left',  // left | center | right (only used when layout = box)
			'floating_button'      => true,    // floating launcher button that reopens the preferences modal (admin-toggleable; some sites prefer no persistent on-screen element, esp. on mobile)
			// Typography & shape — self-contained defaults (the banner no longer
			// inherits the theme's fonts/sizes/spacing by default; 'theme' font
			// re-enables the old blend-in behavior as an explicit opt-in).
			'banner_font'          => 'system', // system | theme | sans | serif | mono | custom (see consentinel_font_stack())
			'banner_font_custom'   => '',       // CSS font-family stack, used only when banner_font = custom
			'banner_font_size'     => 14,       // px — base body text
			'banner_title_size'    => 19,       // px — banner/modal title
			'banner_radius'        => 12,       // px — banner/card corner radius
			'banner_button_radius' => 8,        // px — button corner radius
			'banner_button_case'   => 'none',   // none | uppercase — button label text-transform
			'accent_color'         => '#03214c', // brand navy
			'banner_bg_color'      => '#ffffff', // --cg-bg
			'banner_border_color'  => '#e1e3e8', // --cg-border
			'banner_title_color'   => '#000000', // --cg-title (title)
			'banner_text_color'    => '#000000', // --cg-fg (body text, links separator, ghost-button text)
			// DEPRECATED 2026-08-11 (counsel review, A8) — no longer honored.
			// "Reject all" now renders unconditionally at the first layer, at
			// equal weight to "Accept all", because an operator must not be
			// able to suppress it. Kept so stored options and any third-party
			// code reading this key keep parsing; Frontend ignores it.
			'show_decline'         => true,
			'show_preferences'     => true,
			'privacy_url'          => '',
			'terms_url'            => '',
			'cookie_policy_url'    => '',
			'banner_title'         => __( 'We Value Your Privacy', 'consentinel-cookie-consent' ),
			'banner_message'       => __( 'We use cookies to analyze traffic and improve your experience. Only strictly-necessary cookies run by default; analytics and marketing trackers do not run until you consent.', 'consentinel-cookie-consent' ),
			'do_not_sell_text'     => __( 'Do Not Sell or Share My Personal Information', 'consentinel-cookie-consent' ),
			'consent_lifetime'     => 180, // days
			'log_retention_months' => 24, // server-side log purge window — hard-capped at 24 in Consent::purge_old_records()
			'auto_block'           => true,
			// Output-buffer gating (0.2.54). Rewrites gated tracker <script src>
			// tags across the WHOLE rendered page, catching the ones a plugin or
			// theme PRINTS directly rather than enqueueing — which script_loader_tag
			// structurally cannot see. Default OFF: it filters every byte of every
			// page response, a materially larger blast radius than a per-tag filter,
			// and a page cache can serve pre-rewrite HTML (see the admin note).
			// Requires auto_block — without the blocker nothing restores a gated
			// script on consent. Enforced in Frontend::output_gating_active().
			'output_buffer_gating' => false,
			'trust_proxy'          => false, // trust X-Forwarded-For / X-Azure-ClientIP — only ON behind a reverse proxy/CDN (spoofable otherwise)
			// "Powered by Consentinel" in the banner + preferences modal.
			// Default OFF, and that default is a DISTRIBUTION REQUIREMENT, not a
			// taste call: WordPress.org guideline 11 forbids credits on the
			// public-facing site unless the site owner opts in. It was previously
			// default-ON and removable only via the consentinel_show_branding
			// filter — i.e. opt-OUT, and only for someone willing to write PHP,
			// which is not a route a site owner has. Flipping the default is what
			// makes the plugin distributable; the filter still works and still
			// wins, so a white-label deployment that already sets it is unaffected.
			'show_branding'        => false,
			'google_consent_mode'  => true, // emit Google Consent Mode v2 signals (gtag consent default/update) + dataLayer event
			// Default toggle positions shown in the preferences modal. All 'on'
			// ("Enable All"). NOTE: in the default 'optin' mode this only pre-sets
			// the switches — no tracker fires until the visitor makes an
			// affirmative choice (defaultChoices()/activateOnly() in banner.js run
			// the seed only in 'optout' mode). So block-until-consent enforcement
			// is unaffected; this is a UI default, i.e. pre-ticked toggles.
			'category_state'       => [
				'necessary'  => 'on',
				'functional' => 'on',
				'analytics'  => 'on',
				'marketing'  => 'on',
				'social'     => 'on',
			],
			'tracker_overrides'    => [], // [ tracker_id => category ]
			'tracker_modes'        => [], // [ tracker_id => always|until|never ] runtime blocking mode override
			'scan_urls'            => [], // extra same-site URLs to include in the live check (home is always scanned)
		];
	}

	/**
	 * The compliance mode actually in force.
	 *
	 * Resolves the stored value at READ time; it never writes. 'optout' means
	 * opt-out; everything else — 'optin', the legacy 'auto', an unrecognised
	 * value, a missing key — means opt-in, the CIPA-safe posture.
	 *
	 * WHY 'auto' NO LONGER RESOLVES BY GEOGRAPHY. Auto mode decided the
	 * consent regime from a CDN country header, and that value was written
	 * into the page. A full-page cache stores ONE copy of a page for every
	 * visitor, so the first request after a purge froze its country into the
	 * HTML served to everyone: one US visitor warming the cache meant every
	 * EEA visitor was served the opt-out experience, with marketing and
	 * analytics firing before any consent. Both live sites serve HTML with
	 * cache-control: max-age=604800. PHP cannot fix that from inside the
	 * response — it cannot influence a CDN's cache key, and a country header
	 * is attacker-supplied, so varying on it would hand a stranger an
	 * unbounded key space. So the geography goes, and the two honest postures
	 * remain.
	 *
	 * The stored 'auto' is deliberately PRESERVED rather than migrated: an
	 * upgrade-time write that silently changes a compliance setting is worse
	 * than a read-time resolution the admin screen explains, and read-time
	 * gives the identical result.
	 */
	public static function compliance_mode( ?array $settings = null ): string {
		$settings = null === $settings ? (array) self::get() : $settings;
		$stored   = (string) ( $settings['mode'] ?? '' );
		return 'optout' === $stored ? 'optout' : 'optin';
	}

	public static function get( ?string $key = null ) {
		$opts = wp_parse_args( get_option( self::OPTION_KEY, [] ), self::defaults() );
		return $key === null ? $opts : ( $opts[ $key ] ?? null );
	}

	public static function save( array $values ): void {
		$clean = wp_parse_args( $values, self::defaults() );
		update_option( self::OPTION_KEY, $clean, false );
	}
}
