=== Consentinel – Cookie Consent Banner & Tracker Blocking for CIPA, CCPA & GDPR ===
Contributors: slistudios
Tags: cookie consent, cookie banner, ccpa, gdpr, cipa, cookie notice
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.83
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cookie consent that blocks analytics, ad pixels and session replay until visitors choose. Built US-first for CIPA and CCPA; opt-in for GDPR.

== Description ==

Consentinel holds every non-essential tracker until your visitor makes a choice. Analytics, advertising pixels and session-replay tools do not load until the visitor accepts, and stay blocked if they decline.

Built for US-privacy law first, specifically to mitigate California Invasion of Privacy Act (CIPA) wire-tapping lawsuits, which are initiated over tracking codes that load and run before user consent, and for CCPA/CPRA. Its default, Opt-in for every visitor, is also the model GDPR uses. Everything runs on your own server: No account, no page-view limit, and no connection to us unless you choose to bridge to the more powerful Consentinel Cloud app.

= Why Businesses & Agencies Prefer Consentinel =

* **It Acts Before Your Trackers Do.** The blocker loads at the very start of each page and holds tracker scripts and their network requests until the visitor consents. Scripts added the standard WordPress way are held back on the server, so the browser never fetches them.
* **It Finds Trackers for You.** Scan + Verify checks your theme and plugins for more than 40 known services, discovers additional unknown trackers, then visits up to 25 of your pages to confirm which ones actually load.
* **It Records Every Choice** in your own database, with a hashed and shortened IP address, ready to export as CSV.
* **It Grows with You.** Connect to our more powerful Consentinel Cloud app to scan your entire site in a real browser, twice, and to create a custom block list for any service by its web address or domain.

= How Consentinel Works =

1. Install and Activate. By Default the banner starts in "Block Until Consent" mode, so nothing non-essential runs before a visitor chooses.
2. Run Scan + Verify to see your trackers and the CIPA risk of each.
3. Set each tracker to Always block, Block until consent, or Never block.
4. Match the banner to your site: Colors, fonts, layout and position.

= Features =

* **Banner:** Bar or box, top or bottom. Reject all and Accept all side by side with equal weight, plus Preferences. Text color adjusts automatically to stay readable on your background. An optional floating button lets visitors change their choice later.
* **Blocking:** Block until consent for every visitor (the default) or a CCPA opt-out mode. One setting for everyone, so cached pages are right for every visitor.
* **Embeds:** YouTube and Vimeo videos, Google Maps and Calendly show a placeholder with an "Allow cookies" button until the visitor agrees.
* **Google Consent Mode v2:** Advertising, analytics and personalization signals start as denied and update when the visitor chooses.
* **Consent log:** The time, the categories chosen, a hashed IP address and a hashed user agent. CSV export, a retention period you set (up to 24 months), and records kept on uninstall unless you choose otherwise.
* **Privacy controls:** Global Privacy Control honored as an opt-out. A "Do Not Sell or Share" link, a withdraw-consent button and a reopen-preferences link, as shortcodes, blocks and Elementor widgets.
* **Weekly scan** in the background, flagging the ad pixels and session-replay tools CIPA lawsuits most often name.

= Available: Consentinel Cloud =

Consentinel Cloud (https://app.consentinel.co) is a separate, optional service. A more robust and powerful application, it checks your site in a real browser before and after consent, manages several sites from one dashboard, and on paid plans generates an auto-updating cookie policy you can show with a shortcode along with other enforcement functions. The plugin works fully without it. "External services" below lists exactly what is sent if you connect.

== Installation ==

1. In WordPress, go to **Plugins → Add New**, search for "Consentinel", then install and activate it. Or upload the `consentinel-cookie-consent` folder to `/wp-content/plugins/` and activate it. In your Plugins list it is named **Consentinel Cookie Consent**.
2. Open **Consentinel → Settings**. The default **Compliance Mode**, "Block until consent — everyone", holds every non-essential tracker until the visitor chooses. Keep it unless you have a reason to change it.
3. Make sure **Block Trackers** is on. With it off, nothing is blocked.
4. Open **Consentinel → Scan** and run **Scan + Verify** to see which trackers your site loads.
5. Review each tracker's blocking mode. If you can, test on a staging site first: Blocking a map, a font or reCAPTCHA changes how that part of the site works.

Connecting/Bridging to Consentinel Cloud is optional and is not part of installation.

== Frequently Asked Questions ==

= Is it Free? Do I need an Account? =

**The plugin is free**, with no account and no page-view limit. The banner, the blocking, the scanner, the consent log, Global Privacy Control and Google Consent Mode all run on your own server. Consentinel Cloud, the optional hosted service, has a free plan and paid plans.

= Will This Make my Site Compliant? =

Consentinel finds the trackers on your site, including ones you may not know about, and blocks them until each visitor consents. You review what it finds and choose how each tracker is handled. It is a tool to help you work toward compliance, and the final decisions stay with you.

= Which Trackers Does it Find and Block? =

Consentinel finds trackers in your theme, your plugins and your pages, and blocks them until consent, including known trackers loaded through Google Tag Manager. Consentinel Cloud's scanner goes further: It loads your pages in a real browser, before and after consent, so it also finds trackers that only appear while a page is running.

Some services can also send data straight from your server, such as Meta's Conversions API. That data never passes through the visitor's browser, so you control it in that service's own settings.

= Can Consentinel Block Scripts Added by Cloudflare or my Host? =

**Yes.** Consentinel stops these scripts from sending visitor data until consent. Known services, such as Cloudflare Web Analytics, are blocked automatically. With Consentinel Cloud connected, you can add any other service it finds by its web address, and Consentinel holds it until consent. The script file itself still loads with the page; to turn it off completely, switch the feature off in your Cloudflare or hosting settings.

= Does it Support Google Consent Mode v2? =

**Yes.** Before any tag runs, Consentinel sets the Consent Mode v2 signals for advertising, analytics and personalization (including ad_user_data and ad_personalization) to denied, then updates them when the visitor chooses. The security signal stays granted, as Google expects.

= Does it Work with Page Caching? =

**Yes.** The banner, the blocking and the compliance mode are the same for every visitor, so a cached page is correct for everyone. Consent choices are saved by a separate request that caches do not store.

= Does it Slow my Site Down? =

**No.** The banner script, its stylesheet and the blocker together are about 23 KB compressed, with no jQuery and no outside libraries. The blocker runs before your trackers, so it waits on nothing. The weekly tracker scan runs in the background, never during a visitor's page load.

= How are Web Fonts Handled? =

Fonts from services such as Google Fonts or Adobe Fonts load with the page, before a visitor has chosen, and a page cannot load them later. So "Block until consent" lets them load, and "Always block" stops them but leaves your site in its fallback fonts. Scan + Verify shows which font services your site uses.

The best fix is to serve your fonts from your own website instead of a font service. Nothing then goes to a third party, so there is nothing to block. For example, in Elementor: Download your fonts from fonts.google.com and add them with Elementor's Custom Fonts feature (Elementor Pro). Many themes and font plugins can also load Google Fonts from your own site.

= Does it work with Elementor? =

**Yes.** It adds Elementor widgets for the preferences link, the withdraw-consent button and the "Do Not Sell or Share" link, and it stays out of the way inside the Elementor editor, so the banner does not cover the page you are editing.

= What Happens to my Consent Records if I Uninstall? =

They are kept. The consent log survives uninstall unless you choose to delete it, under **Log → Data on uninstall**. You may need those records later, so the default is to keep them.

= Does it Work on Multisite? =

Yes, site by site. Each site in the network has its own settings, scan results and consent log.

== Screenshots ==

1. The consent banner, with Preferences, Reject all and Accept all, in your own colors.
2. The preferences window, listing the trackers found on your site by category.
3. Scan results: What was found in your theme and plugins, which trackers actually load, and the CIPA risk of each.
4. Per-tracker blocking modes: Always block, Block until consent, or Never block.
5. The consent log, with the time, the choice made and a hashed IP address, and CSV export.
6. Compliance mode and banner settings.

== For Agencies & Developers ==

= Hold Your Own Scripts Until Consent =

To hold a script you add by hand and ensure compliance, change its type and name its category:

`<script type="text/plain" data-consent="analytics" src="https://www.googletagmanager.com/gtag/js?id=G-XXX"></script>`

When the visitor consents to that category, Consentinel turns it into a working script. Use the category the script belongs to, such as `analytics` or `marketing`.

= Shortcodes =

* `[consentinel_preferences]` reopens the preferences window.
* `[consentinel_do_not_sell]` shows a CCPA "Do Not Sell or Share" link. It shows for every visitor, because a page cache serves the same page to everyone.
* `[consentinel_withdraw label="Withdraw consent"]` withdraws all non-essential consent in one click.
* `[consentinel_cookie_policy]` shows the cookie policy Consentinel Cloud generated for this site, as ordinary page content (Pro plan and above; see "External services"). For a staging copy or a multisite subsite whose Cloud site is a different domain, use the `consentinel_cloud_policy_domain` filter.

The first three are also available as blocks and as Elementor widgets.

= Global Privacy Control (GPC) =

When a visitor's browser reports `navigator.globalPrivacyControl === true`, Consentinel treats it as an opt-out under CPRA §1798.135(b)(1): Non-essential categories are switched off before anything loads, and the banner is not shown. The visitor can still open preferences and change that. The log records what the browser actually applied, with both GPC signals beside it: The `Sec-GPC` header (`gpc`) and the browser's own signal (`gpc_signal`, blank when not reported). The method is `gpc`, or `gpc-override` when the visitor turns a non-essential category on despite the signal, so an override shows in the log instead of being rewritten as a decline.

== External services ==

**By default, Consentinel makes no connection to the web application.** The scanner fetches pages from your own site only (it refuses any other host), and the consent log is written to your own database. Two optional features connect to Consentinel Cloud, and only if you use them: Connecting the site from the plugin's Cloud screen, and the `[consentinel_cookie_policy]` shortcode.

Consentinel Cloud (https://app.consentinel.co) is a hosted service run by sliStudios Web Development. It crawls your site in a real browser to measure which trackers fire before consent, and can manage this plugin's blocking configuration across several sites. It needs a Consentinel Cloud account.

* Terms of Service: https://consentinel.co/legal/terms-of-service
* Privacy Policy: https://consentinel.co/legal/privacy-policy
* Data Processing Addendum: https://consentinel.co/legal/dpa

= When You Connect a Site to Consentinel Cloud =

You start this from the plugin's Cloud screen. When initiated, your browser will open to `https://app.consentinel.co/connect`, sending your **site's domain name**, a one-time PKCE code challenge, and a return address on your own admin. To prove you control the domain, Consentinel Cloud then fetches a one-time challenge value from your site at `/wp-json/consentinel/v1/challenge`.

Your site then contacts `https://app.consentinel.co` directly:

* `POST /api/bridge/exchange` sends the one-time authorization code, its PKCE verifier and **this plugin's version number**, and receives a site-scoped access token and your configuration.
* `POST /api/bridge/verify` sends the access token to confirm the pairing.

= While a Site Stays Connected =

Once a day, and when you click "Sync config now", your site sends its access token to:

* `GET /api/bridge/config`, which returns the blocking configuration you set in Consentinel Cloud.
* `GET /api/bridge/scan-summary`, which returns a summary of Cloud's most recent crawl, shown in the plugin.

Opening the plugin's Cloud screen, or clicking "Check again" or "Sync config now" there, also sends the access token to `GET /api/bridge/site-status`, which returns the connection status that screen shows. The answer is kept for two minutes, so opening the screen again within that time sends nothing more. "Sync config now" reuses it too, unless Consentinel Cloud rejects the access token during the sync: Then the plugin asks for the status once more, so the screen shows the rejection. "Check again" always asks afresh. Apart from the uninstall check below, no other admin screen and no scheduled task makes this request.

**None of these requests sends visitor data, page content or consent records.** They carry the access token and nothing else.

Consentinel Cloud can also tell your site that its configuration changed, by calling `POST /wp-json/consentinel/v1/config-poke` on your site. That call carries no configuration: It only prompts your site to make the `GET /api/bridge/config` request above, so configuration always travels in the direction your site asked for it. This route and the `/challenge` route above are added by this plugin and answer only while a site is connected.

= What Visitors' Browsers Load on a Connected Site =

Once a site is connected and published, Consentinel Cloud serves the consent banner and blocking engine as one JavaScript file, which the plugin loads into your pages from `https://api.consentinel.co`. When a visitor makes a consent choice, that script records it to Consentinel Cloud: The choice, the time, and a **truncated and hashed** form of the visitor's IP address and user agent (never the raw values). While a site is connected, the plugin's own banner and consent log are switched off, so a visitor sees one banner and the choice is recorded in one place.

Disconnect at any time from the Cloud screen. The plugin stops contacting Consentinel Cloud, removes the remote script, and restores its own banner and consent log.

= One Request During Uninstall (connected sites only) =

If you delete the plugin while a site is still connected **and** you have opted in to deleting the consent log, the plugin makes one last `GET /api/bridge/site-status` request (carrying the access token and nothing else) to ask whether Consentinel Cloud has a Legal Hold recorded for the site. A Legal Hold means the consent records must be preserved, so the plugin keeps them, and if Cloud cannot be reached it keeps them too. Disconnected sites, and uninstalls without the delete-data opt-in, make no request at all.

= The cookie-policy shortcode =

`[consentinel_cookie_policy]` shows the cookie policy Consentinel Cloud generated for your site, as ordinary page content on your own domain. It needs a Consentinel Cloud account on a plan that includes the cookie-policy generator (Pro and above) and a policy already generated there; it works whether or not the site is connected through the Cloud screen. To fetch it, **your server** (never your visitors' browsers) requests `https://app.consentinel.co/policy/<your domain>/cookies.json`, sending only your **site's domain name**. The response is the policy text, which is a public document. Your server keeps a copy and refreshes it in the background about once an hour, so visitors never wait on the request, and if Consentinel Cloud cannot be reached the last copy keeps displaying. Remove the shortcode and no request is made.

= Branding Links =

**Consentinel shows your visitors no branding unless you turn it on**, under Settings → Banner → "Powered by Consentinel". It is off by default. With it on, the Consentinel logo at the foot of the banner and of the preferences window, and the shield beside the preferences title, link to https://consentinel.co, with a campaign tag naming the element clicked and your site's domain. These are ordinary links: Nothing is sent unless a visitor clicks one. With it off, no link is shown, and the preferences window keeps its shield as a plain icon. The `consentinel_show_branding` filter overrides the setting in either direction.

== Source Code ==

The admin screen is a React app. Its readable source is in the plugin's `src/` folder (`src/index.js` is the entry point). Run `npm install` and `npm run build` in the plugin folder to rebuild `build/`. Translations are generated with `npm run make-pot`, which needs WP-CLI.

== Credits ==

* Several of the admin's line icons are copied or adapted from [Feather](https://feathericons.com) (MIT, Copyright (c) 2013-2023 Cole Bemis) and [Lucide](https://lucide.dev) (ISC, Copyright (c) 2026 Lucide Icons and Contributors). Their license texts ship in `src/ui/ICONS-LICENSES.txt`.
* The admin's fonts are Instrument Serif, IBM Plex Mono and Inter Tight, under the SIL Open Font License 1.1. Their license texts ship beside them in `assets/fonts/`.

== Changelog ==

= 0.2.83 =
* **Changed: The Consentinel admin is rebuilt.** There is a new Overview screen with one card each for your compliance mode, tracker blocking, the banner, the Consentinel Cloud connection, the last tracker scan and the consent records of the last 30 days. Settings, Scan, Log and Cloud are still here.
* **Switches no longer save the moment you click them.** Your changes are kept until you click Save, and Consentinel warns you before you leave a screen with changes you have not saved.
* **The banner preview now uses the real banner stylesheet**, shown in a sandboxed frame. It is an approximate preview: It updates as you edit, but it leaves out the "Powered by Consentinel" strip and the preferences dialog, and shows the message as plain text. The preview runs no scripts and records no consent.
* **The Scan screen's tracker table uses the full width of the window.** Each tracker's vendor sits under its name, the pages it loaded on are listed three at a time with a "+N more" button, and "Found In" groups your plugins on one line.
* **On a site connected to Consentinel Cloud, the Consent Records card now says the records are in Cloud** and opens your Cloud consent log, instead of showing "0". While Cloud runs the banner, consent decisions are recorded in Cloud, not in this site's own log. The Log screen says the same.
* **While connected, the Cloud tab turns green** and the Overview's Consentinel Cloud button opens your Cloud dashboard.
* **New: "Advantages of Consentinel Cloud"** on the Cloud screen, while the site is not connected, explains in plain words what a free Cloud account and the paid plans add.
* **Tested up to WordPress 7.2.**
* **Security: The Scanner no longer follows a page's redirect to another site.** It checked every page it fetches but not where a redirect led. A page that redirects off your site is now listed among the scan's errors instead.
* **Security: Clear Consent Log now respects a Legal Hold.** While Consentinel Cloud reports a hold on your site, or cannot be reached to confirm there is none, the log is not cleared and the Log screen says why.
* **The "Powered by Consentinel" logo follows your banner colors.** When branding is on, the logo is black or white, whichever reads better on your banner background, and the strip behind it is a shade of that background instead of a fixed light blue.
* **The banner's cookie icon is redrawn.** It appears beside the banner title and on the floating button that reopens cookie preferences.
* Your settings, your consent records and your cookie are all untouched by this: No option or stored data changed.

= 0.2.82 =
* **Fixed: Elementor's YouTube video widget no longer contacts YouTube before consent.** It loads YouTube's player script in a way the blocker did not catch; it now waits for consent like every other YouTube embed. Scripts that other plugins add the same way are now caught too.
* **New: Blocked embeds show a placeholder with an "Allow cookies" button.** Instead of an empty box, a blocked embedded video, map or booking widget names itself and lets the visitor allow just that category of cookies; it then loads in place, without reloading the page. Accepting all cookies also loads held embeds in place, and withdrawing consent empties them immediately.
* **Changed: Vimeo, Google Maps and Calendly embeds are blocked until consent by default.** They show the placeholder until the visitor allows Functional cookies. To let them load freely, set them to "Never block" on the Tracker scan tab.
* **Changed: YouTube embeds in privacy-enhanced mode (youtube-nocookie.com) now need Functional consent instead of Marketing consent.** They are listed separately from regular YouTube embeds and still wait for consent by default.
* **New: The Google Maps JavaScript API is listed separately from embedded maps, and is not blocked by default.** Store locators, map fields and address autocomplete keep working; you can set it to block until consent if you prefer.
* **Fixed: Chat widgets (Intercom, Tidio, Zoho SalesIQ) now wait for consent by default, as documented.** The default was declared but never applied by the plugin.
* **Changed: The `[consentinel_cookie_policy]` shortcode now shows the "Generated with Consentinel" line under the policy when your Consentinel Cloud plan shows Consentinel branding (as the banner already does).** Paid plans that have turned branding off see no change.
* **Improved: The tracker catalog also recognizes YouTube's newer embed cookies, DoubleClick's `IDE` cookie, and the Defender security plugin's lockout cookie.**
* **Improved: The tracker catalog now recognizes Cloudflare's challenge cookie (`cf_clearance`), Stripe's payment and fraud-prevention cookies, and WordPress core's own cookies.** They are listed as strictly necessary and are never blocked; the change is that scans and the Consentinel Cloud cookie policy now name them instead of showing them as unclassified.
* **Improved: The Consentinel entry in the admin sidebar now has a visible divider above it.** WordPress draws menu separators as blank space only, so the section break was easy to miss. The line follows your admin color scheme. Nothing else in the menu changes.

= 0.2.81 =
* **Improved: The settings screens are easier to read and less crowded.** Long explanations now sit behind a small "About this setting" or a titled heading you can open when you want them; short hints stay where they were. Help text is darker for better contrast against its background. Confirmation messages ("Saved.", "Scan complete.") now appear as a notice in the bottom-right corner that clears itself after a few seconds, instead of pushing the page content down.
* **Changed: The consent log records what your visitor's browser actually applied, even when a Global Privacy Control signal is present.** Previously, if a visitor with GPC turned on opened preferences and switched a category on, the server overwrote their stored choice back to "off" -- while the browser had already switched it on. The record contradicted the page. Now the record is what happened, both GPC channels are stored beside it (the request header and the browser signal, blank when not reported), and a visitor who overrides their own signal is marked `gpc-override` so you can find those records. GPC enforcement itself is unchanged: It happens in the browser, before anything loads. Two columns are added to the consent log table automatically; existing rows are untouched.
* **Added: `[consentinel_cookie_policy]` shortcode (requires a Consentinel Cloud plan with the cookie-policy generator, Pro and above).** Put it on a page and the cookie policy generated by Consentinel Cloud for your domain appears there as normal page content, in your theme's styling -- no HTML to paste, no script, no iframe. When you regenerate the policy in Cloud, the page updates on its own within about an hour. Your server fetches it once and keeps a copy, so visitors never wait and an outage at our end leaves the last copy in place. See "External services" for exactly what is sent (your domain name, nothing else).
* **Changed: Three tracker descriptions no longer include a legal opinion.** The descriptions for Cloudflare Web Analytics, Matomo and Google Fonts used to add phrases like "usually consent-exempt". Those descriptions also appear in the cookie policy Consentinel Cloud generates for your site, where a statement about whether consent is legally required is not something a description should make. They now describe only what information each service receives. Nothing about detection or blocking changes.
* **Fixed: Banner and button text now stays readable on any color you choose.** Consentinel picks dark or light text for the banner background and the Accept button automatically. It used to judge by brightness, which could pick white text on a bright green or a red button and leave it hard to read. It now measures contrast the way accessibility guidelines do (WCAG) and always picks the side that reads better, so text meets the 4.5:1 level on every color -- checked against all 16.7 million of them. The preview in the settings screen shows the same color that will appear on your site.

= 0.2.80 =
* **Added: Consentinel now recognizes two things your web host's network may add to your pages on its own.** Many hosts sit behind Cloudflare, which sets a short-lived `__cf_bm` cookie for bot protection and may run a bot-detection script from a `/cdn-cgi/` address on your own domain. Neither is added by WordPress or by any plugin, and on most managed hosting you cannot switch them off. They are now named in your cookie policy and in the tracker scan instead of appearing as unidentified entries.
* Both are classified as strictly necessary security infrastructure, so nothing about your site's behavior changes: They are not blocked, not purged, and not counted against your scan result. Consentinel deliberately cannot be configured to block them -- the same address also serves the security checks visitors must pass to reach your site, so blocking it could lock real visitors out.

= 0.2.79 =
* **Hardened: The consent script address supplied by Consentinel Cloud is now checked against the Consentinel domain before your pages will load it.** Previously any address the service returned was accepted. If a site ever receives an unexpected address it falls back to the plugin's own built-in banner and blocking, so visitors always keep a working consent notice.
* Database queries that name the consent log table now use WordPress's own identifier placeholder, available since WordPress 6.2. Internal change only -- the queries do the same thing.
* **Changed: Consentinel now requires WordPress 6.8 or newer** (it previously declared 6.0). This matches the versions the plugin is actually tested against. WordPress will not offer the update to sites below 6.8, and those sites keep running their current version unaffected.
* **Changed: The "a browser reported an unexpected banner script" warning no longer appears as a dashboard notice, and no longer prints the version the browser reported.** It now appears only in Tools -> Site Health. That warning is raised by a message any visitor's browser can send, so it should not be able to interrupt you on every admin screen or put text of its own choosing on it. Warnings about this site's own files -- assets missing or out of date on the server -- are unchanged and still appear as notices.
* Tightened how the plugin reads the internal one-time key its own tracker scan uses to fetch your pages. No change to what the scan does or who can run it.
* The Consentinel group in the block inserter now sits with the other plugin groups instead of above WordPress's own Text, Media and Design groups. The blocks themselves are unchanged.
* **Changed: The consent scripts in your page's <head> are now emitted through WordPress's own script API instead of being written directly.** They load in exactly the same place, in the same order, doing the same thing -- this is an internal change for WordPress.org's coding standards. The plugin now also actively protects those scripts from "defer JavaScript" optimizer plugins, which could previously have delayed the tracker blocker and let trackers run before it.
* The Consentinel Cloud address is now permitted as a redirect target only for the two moments the plugin actually redirects there, rather than for the whole admin session.
* Settings you type into the plugin's own screens are now cleaned as soon as they are received as well as when they are saved. Formatting in the banner message (bold, links) is preserved exactly as before.

= 0.2.78 =
* **Changed: A malformed request to the plugin's internal stale-asset check now gets a standard error response instead of a quiet "ignored."** This only affects deliberately malformed requests and probes — a real browser never sends one, and the plugin doesn't read this response either way, so there is nothing to notice in normal use.
* Tightened input handling for the geolocation headers that populate the consent log's jurisdiction field, and for several other server-header reads used for rate limiting and origin checks. A geolocation value outside the small set the plugin understands is now recorded as "unknown" instead of being stored as-is — the same treatment most other unrecognized values already received.
* Escaped output at fourteen more places in the admin screens and banner rendering, closing findings from WordPress.org's plugin review. No visible change.
* Uninstall now also removes a few small housekeeping options and a short-lived cache entry left behind by earlier releases. Not consent evidence — your consent log and legal-hold setting are unaffected.
* The two admin-side redirects used when connecting to Consentinel Cloud now go through WordPress's safe-redirect check.
* Fixed a readme installation step that named the plugin's old, no-longer-used folder name.
* Fixed several strings that could not be translated: The custom block editor labels used the plugin's pre-rename internal name instead of its current one, and a handful of error messages were never marked as translatable at all. English text was correct throughout; this only affects sites running Consentinel in another language.

= 0.2.77 =
* **Changed: The Consentinel Cloud banner script is now loaded the way WordPress asks plugins to load scripts.** It is still the very first script on the page, which is what makes blocking trackers before they run possible — that has not changed, and it is verified against a real WordPress on every build. What changed is that WordPress itself now writes the tag instead of Consentinel printing it directly.
* **New: Consentinel now refuses "defer" and "async" on its own banner script.** Some speed-optimization plugins add those to every script on a site. On Consentinel's script either one would quietly end tracker blocking — the banner would still appear, but trackers that ran first would never have been blocked. They are now stripped, and the plugin's own optimizer opt-out attributes are re-applied.
* **Changed: On WordPress 6.9 and later, page-wide tag gating now uses WordPress's own output-buffer feature.** On older versions the buffer is still opened by the plugin, and is now explicitly closed at the end of the request rather than left for PHP to unwind.
* **Changed: The Consentinel admin menu icon is now added as inline stylesheet CSS** instead of a style block printed into the page. No visual change.
* **Fixed: A link in this readme pointed at a page that no longer exists.**

= 0.2.76 =
* **Fixed: Behind a proxy or CDN, a visitor could choose the address recorded against their own consent.** Only affects sites with the "Reverse proxy / CDN" setting turned on. The address is now read from the end of the forwarding chain, which the visitor cannot reach, and Cloudflare's and Akamai's own headers are read directly. If your origin server is also reachable without going through your CDN, restrict it to your CDN's addresses — these headers can be set by anyone who can reach the server directly.
* **Fixed: Installing a second copy of Consentinel could take the whole site down.** With two copies active — for example an older manual install alongside one from WordPress.org — the site could fail to load entirely. The second copy now stands aside, the first keeps running, and an admin notice tells you which is which and to remove one.
* **New: Consentinel now stands down inside more page builder editors.** The banner and tracker blocking are suppressed in Divi, Beaver Builder, Bricks, Oxygen, WPBakery, Brizy, Thrive and SiteOrigin editing canvases, as they already were in Elementor, so embeds like Google Maps preview normally while you design. Only Elementor has been tested on a live site; the others are based on each builder's documented editor signal.
* **New: Tools → Site Health can now tell you if server-side tag gating is not reaching visitors.** If you have turned on gating for tags printed directly into the page, a page cache that captures the page before Consentinel runs will serve ungated HTML — and nothing used to detect that.
* **Changed: The "unexpected banner script" notice now says a browser reported it, rather than stating it as fact.** That report arrives from a public address anyone can post to, so it is a lead worth checking rather than a measurement. It also no longer claims the reported version is older, because it has no way to know.
* **Changed: The Site Health row for banner assets now says what it checked.** It reads the files on your server; it cannot see what a CDN or a visitor's browser has cached.

= 0.2.75 =
* **Fixed: The cookie icon on the floating button was missing.** Since 0.2.71 the stylesheet was served from a versioned folder one level deeper than before, so the two images it points at were being requested from the wrong place and never loaded. Nothing else was affected — the banner, the blocking and the consent record all worked normally, the icon simply did not appear.

= 0.2.74 =
* **Fixed: On some sites consent was not being saved at all.** The banner worked, closed normally and applied the visitor's choice — but on pages served from a cache the record never reached the database, and the plugin reported success anyway. Nothing showed the problem: The consent log simply looked like a site nobody had visited. If your log looks emptier than your traffic, this is why.
* **Fixed: A page address could switch off tracker blocking.** On sites where WordPress sits behind a proxy on the same server, adding a particular parameter to any page address disabled blocking for that visit. It now requires proof that the request came from Consentinel's own scanner.
* **Changed: "Auto (geolocate)" compliance mode has been withdrawn.** It chose opt-in or opt-out from the visitor's country, but a cached page is stored once and served to everyone — so whoever loaded a page first decided the rule for everyone after them. On a cached site that could put EU visitors on the US opt-out model. Sites set to Auto now use "Block until consent", which was already the recommended setting. Your stored setting is preserved; nothing was rewritten.
* **Changed: The "Do Not Sell" link now shows for every visitor.** It used to hide itself for EU/UK visitors, which had the same caching problem in reverse — one EU visitor could remove the link for Californian visitors, who are legally entitled to it.
* **New: Consentinel now tells you when consent records are not being saved**, or when every record is being stored against the same visitor address (which happens behind a CDN). Both appear as an admin notice and under Tools → Site Health.
* Consent records now carry a bounded action name rather than whatever the browser sent.
* The Scan tab and the readme now state plainly that scripts injected by a CDN — Cloudflare's Web Analytics, Rocket Loader or Zaraz — cannot be gated by any plugin running on your server.
* Note: Pages already sitting in a cache keep the old behaviour until the cache expires or is cleared.

= 0.2.73 =
* **Listed on WordPress.org under a new address.** The plugin is now packaged as "Consentinel Cookie Consent". The product, the banner and the service are unchanged — only the directory listing address differs, because the shorter name was already taken by a different plugin and WordPress.org cannot reassign an address once it has been used.
* Your settings, your consent records and your cookie are all untouched by this.
* Note for existing installs: This is a separate listing, not an update to an existing install. Sites installed manually can keep running as they are.

= 0.2.72 =
* **Fixed: Updating the plugin could briefly leave returning visitors with no cookie banner.** Version 0.2.71 put the version number into the address of the banner's script and stylesheet, which is what stops an outdated copy being served forever. The side effect was that a page already sitting in someone's browser cache pointed at the previous version's address, which no longer existed after an update — so the banner did not load for them.
* Blocking was unaffected in that state: Trackers stayed blocked, nothing was transmitted. But the visitor had no way to give or change consent until their browser fetched the page again, which on some sites can be up to a week.
* Updates now keep working copies at the previous few versions' addresses, so a cached page keeps loading a working banner. This is invisible in normal use and adds about 41 KB to the plugin.

= 0.2.71 =
* **Consentinel now stays out of the way while you are editing a page in Elementor.** The consent banner used to render inside the editor canvas, covering the layout you were working on.
* **Embeds also preview correctly while editing.** Blocking is paused in the editor, so Google Maps, video embeds and web fonts render as designed instead of appearing blocked — Elementor's own Google Maps widget was affected.
* Both apply only to the person editing, and only inside the editor. **Your visitors are unaffected and a visitor can never trigger this**, even by editing the page address — it requires being signed in with permission to edit the site.
* One side effect worth knowing: Because trackers load normally in the editor, your own editing sessions may show up in your analytics.
* **Fixed: The banner's "×" could stop closing the banner after an update, with nothing to indicate anything was wrong.** Found on two live sites. If something on your site removes query strings from static resources — a common "performance" option — your visitors' browsers and CDN can keep serving an old copy of the banner script indefinitely, because the address it is cached under never changes. When the old script meets the newer banner, controls on the banner can silently do nothing. One site was caching the old file for up to a year.
* **Banner script and stylesheet addresses now include the plugin version**, so an update always changes the address and a stale copy cannot be served. This works whether or not query strings are stripped.
* **New warning when it happens anyway.** If a visitor's browser reports running an outdated banner script, or this build was packaged without version-stamped files, you get an admin notice naming the versions involved and what to do about it, plus a row in Tools → Site Health. The notice can be dismissed until the next update; Site Health keeps the record either way.
* Note for anyone using that optimization: Removing query strings does not measurably improve load times on any current CDN, and it disables update detection for every plugin and theme on the site, not just this one.

= 0.2.70 =
* **Connecting to Cloud now finishes where the last step actually is.** If nothing has been published in Cloud yet, connecting takes you straight to that site's banner settings there instead of returning you to a WordPress screen that looks unchanged.
* **The Cloud tab now says when Cloud has nothing to serve.** A site can be connected and verified while Cloud has published no banner — in that state this plugin keeps using its own banner and blocking, which is deliberate, and the tab now says so and links to publishing.
* **"Sync config now" reports what it did** — synced, nothing published in Cloud yet, or couldn't reach Cloud. It previously did the right thing silently, which was indistinguishable from a broken button.
* The message shown after connecting no longer claims Cloud is running the site before anything has been published there.

= 0.2.69 =
* Housekeeping ahead of the WordPress.org directory listing. **No functional changes** — the banner, blocking, scanner and Cloud connection all behave exactly as in 0.2.68.
* The plugin's short description and changelog now fit WordPress.org's length limits; both were previously long enough to be truncated on the listing page.
* Internal code-standards cleanup for the WordPress.org Plugin Check, including one redundant query argument removed from the page lists used by the scanner and the live-check picker (same pages found either way).

= 0.2.68 =
* **The "×" on the banner no longer counts as accepting.** It previously read "Close and Accept" and granted every category; it now simply closes the banner without recording a choice, so nothing non-essential runs and the banner returns on the next page load. Expect fewer recorded consents and more repeat banners after upgrading — that is the intended behavior, made on legal advice that closing a banner is not clear enough to count as consent.
* **"Reject all" is now always shown, at the same visual weight as "Accept all", and can no longer be turned off.** The setting that hid it has been removed.
* **"Reject all" added to the preferences dialog**, so visitors can refuse everything in one click from there too.

= 0.2.67 =
* The tracker scanner's live check now verifies TLS certificates on production sites (previously verification was always off). Local and development environments — declared via WP_ENVIRONMENT_TYPE — keep working with self-signed certificates.
* Block-editor button labels are now translatable (script translations were never loaded for the editor script).
* Fresh-install defaults are now seeded at the correct point in WordPress's load sequence, so localized sites get translated banner text out of the box and WP 6.7+ raises no just-in-time translation notice.
* Documented the single uninstall-time request a connected site makes (the legal-hold check) in the External services section, and tightened input unslashing/sanitization throughout to WordPress.org Plugin Check standards.

= 0.2.66 =
* **The "Powered by Consentinel" link is now off by default.** Your visitors see no Consentinel branding unless you turn it on under Settings → Banner. If you are currently showing it, it will disappear on update — switch the toggle back on to keep it. (Sites using the `consentinel_show_branding` filter are unaffected; the filter still wins.)
* The sliStudios logo on the plugin's admin screen is now bundled with the plugin instead of being loaded from Amazon S3, so opening the Consentinel screen no longer makes an outbound request to AWS.
* Deleting the plugin now also removes its Consentinel Cloud connection data, including the stored access token. Previously those rows were left behind in the database.

= 0.2.65 =
* Refreshed the Consentinel wp-admin workspace with bundled local typefaces, the Consentinel paper/navy/gold visual system, responsive tracker and consent-log tables, and neutral policy chips for the Always / Block until consent / Never tracker modes. Presentation only: Settings, labels, scanning, and consent behaviour are unchanged.
* Completed actions now show compact, dismissible Consentinel feedback instead of persistent wp-admin banners. On Consentinel's own screen, unrelated plugin notices are hidden so the compliance controls and safety notices remain easy to read.

= 0.2.64 =
* Fixed: Connecting a site to Consentinel Cloud now fetches Cloud's crawl results straight away. Before this, the Scan tab said "No crawl results have reached this site yet" for up to a day after connecting — even when Cloud already had a finished crawl — because the results were only fetched by the once-a-day background job. Connecting is exactly when you look, so an empty panel there read as "Cloud found nothing".

== Upgrade Notice ==

= 0.2.83 =
The Consentinel admin is rebuilt, with a new Overview screen. Your settings, your consent records and your banner are unchanged.
