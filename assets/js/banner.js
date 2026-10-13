(function () {
	'use strict';

	// The version of THIS FILE, substituted by dev/bin/stage-assets.php when it
	// stages the version-stamped release copy. It is deliberately a placeholder
	// in the source rather than a hand-maintained number: a sixth place to bump
	// by hand would eventually disagree with CONSENTINEL_VERSION, and a false
	// mismatch would fire the staleness notice on every site after every
	// release. Nothing to keep in sync means nothing to forget.
	//
	// In an unstaged checkout the placeholder survives verbatim, which
	// reportVersion() reads as "unknown" and stays silent — dev installs raise
	// no reports.
	var SCRIPT_VERSION = '__CONSENTINEL_VERSION__';
	var RETRY_DELAYS = [400, 1500];

	// Retry policy for a consent write, as a PURE function of (status, attempt)
	// so it is testable without a browser. `status` is the HTTP status, or 0
	// for a network-level failure (fetch rejected, offline, DNS).
	//
	// STOP on 403 and 429, deliberately. A 403 is origin rejection — it can
	// never succeed from this page, so retrying only multiplies a failure. A
	// 429 is the throttle; retrying it is how a client turns a throttle into
	// an outage, and the bucket is shared (see Consent::ip_hash()).
	// RETRY a network error, 408, and any 5xx: those are transient by
	// definition, and a 500 is what the server now returns when the row did
	// not get written.
	function retryDecision(status, attempt) {
		var retryable = (status === 0 || status === 408 || status >= 500);
		if (!retryable) return -1;
		// The table IS the cap — attempt 1 waits 400ms, attempt 2 waits 1500ms,
		// attempt 3 finds nothing and stops. Deliberately ONE bound, not a
		// table plus a separate `attempt >= 3` guard: two mechanisms enforcing
		// the same limit means removing either leaves the behaviour unchanged,
		// so neither can be pinned by a test. (Found by mutation testing —
		// the redundant guard was a surviving mutant.)
		var base = RETRY_DELAYS[attempt - 1];
		if (!base) return -1;
		// ±25% jitter so a site-wide burst does not resynchronize on retry.
		return Math.round(base * (0.75 + Math.random() * 0.5));
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	/**
	 * Tell the site when this file is not the one PHP expects.
	 *
	 * A stale cached banner.js is invisible from the server: the file on disk is
	 * current, so only the browser holding the old copy can report it. That
	 * staleness is not cosmetic — a banner rendered by new HTML can carry
	 * control actions this file has no branch for, and the click then falls
	 * through in silence. That shipped: the × stopped closing the banner on two
	 * production sites for weeks, with no error anywhere.
	 *
	 * Strictly best-effort, and structurally unable to affect the banner:
	 * called after the consent UI is already wired, wrapped end to end, and its
	 * failure is swallowed. Diagnostics must never be able to break the thing
	 * they are diagnosing.
	 */
	function reportVersion(data) {
		try {
			var expected = data.version;
			var url = data.versionReportUrl;
			if (!expected || !url) return;

			// An unsubstituted placeholder is not a version. Reporting it would
			// turn every development install into a false alarm.
			if (!/^[0-9]{1,4}(\.[0-9]{1,4}){1,3}$/.test(SCRIPT_VERSION)) return;
			if (SCRIPT_VERSION === expected) return;

			// One report per tab per version pair. The server throttles too —
			// this only keeps a busy site from spending a request per pageview
			// on a fact that does not change.
			var key = 'consentinel:av:' + expected + ':' + SCRIPT_VERSION;
			try {
				if (window.sessionStorage.getItem(key)) return;
				window.sessionStorage.setItem(key, '1');
			} catch (e) { /* private mode / storage disabled — report anyway */ }

			fetch(url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ loaded: SCRIPT_VERSION }),
				credentials: 'omit',
				keepalive: true
			}).catch(function () {});
		} catch (e) { /* never let telemetry break the banner */ }
	}

	function init() {
	var data = window.ConsentinelData || {};
	var root = document.getElementById('consentinel-root');
	if (!root) return;

	var COOKIE = data.cookie || 'consentinel_v1';
	var COOKIE_PATH = data.cookiePath || '/';
	var LIFETIME_DAYS = data.lifetime || 180;

	// Global Privacy Control — CPRA treats Sec-GPC / navigator.globalPrivacyControl
	// as a deemed opt-out. We only honor it client-side; the server log also
	// records the GPC header (see Consent::record).
	var gpcSignal = ('globalPrivacyControl' in navigator) && navigator.globalPrivacyControl === true;

	function readState() {
		var m = document.cookie.match(new RegExp('(?:^|; )' + COOKIE + '=([^;]+)'));
		if (!m) {
			// Fall back to the legacy cookie name (pre-rename) so returning
			// visitors keep their choice; the next writeState upgrades it.
			m = document.cookie.match(/(?:^|; )consent_guard_v1=([^;]+)/);
		}
		if (!m) return null;
		try { return JSON.parse(decodeURIComponent(m[1])); } catch (e) { return null; }
	}

	function writeState(state) {
		var expires = new Date();
		expires.setTime(expires.getTime() + LIFETIME_DAYS * 86400000);
		var secure = window.location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = COOKIE + '=' + encodeURIComponent(JSON.stringify(state))
			+ '; expires=' + expires.toUTCString()
			+ '; path=' + COOKIE_PATH + '; SameSite=Lax' + secure;
	}

	// ---- cookie purge on withdrawal -------------------------------------
	// Remove cookies belonging to trackers whose category the visitor has just
	// denied. Hard limit: only cookies reachable from JavaScript can go — that
	// means first-party and not HttpOnly. Third-party cookies (.google.com,
	// .facebook.com) cannot be deleted by any client-side consent tool; the
	// browser forbids it. Purging does not undo a transmission that already
	// happened — it is CCPA/GDPR hygiene, not a CIPA defense.
	var PURGE = data.purgeCookies || {};           // { category: [prefix, …] }
	var KEEP  = [ COOKIE, 'consent_guard_v1' ];    // never delete our own record

	function isAlnum(c) { return c !== '' && /[a-z0-9]/i.test(c); }

	// Boundary-aware prefix match: '_ga' matches '_ga' and '_ga_WBWRRTL48E' but
	// NOT '_gali'. A prefix already ending in a separator ('sales_') matches any
	// suffix. Deliberately conservative — under-deleting beats deleting a
	// cookie that doesn't belong to the tracker.
	// A trailing '*' opts into a raw prefix match with no boundary check — for
	// vendors that concatenate an id straight onto the name (Zoho PageSense:
	// zsc<projectId>). Mirrors consentinel_cookie_name_matches() in PHP.
	function nameMatches(name, prefix) {
		// Leading '*' = suffix match (Zoho SalesIQ: <portal>-_zldp).
		if (prefix.charAt(0) === '*') {
			var suffix = prefix.slice(1);
			if (suffix === '' || name.length <= suffix.length) return false;
			return name.slice(-suffix.length) === suffix;
		}
		if (prefix.charAt(prefix.length - 1) === '*') {
			var stem = prefix.slice(0, -1);
			if (stem === '' || name.indexOf(stem) !== 0) return false;
			// Require a substantial id after the stem (PageSense appends a
			// 32-char project id) so 'zsc*' can't swallow a site's own 'zscore'.
			return (name.length - stem.length) >= 8;
		}
		if (name === prefix) return true;
		if (name.indexOf(prefix) !== 0) return false;
		return !isAlnum(prefix.charAt(prefix.length - 1)) || !isAlnum(name.charAt(prefix.length));
	}

	// document.cookie never exposes a cookie's domain/path, so expire the name
	// against every plausible (domain, path) pair. Misses are silently ignored.
	function domainCandidates() {
		var out = [ '' ]; // host-only cookie: no domain attribute
		var host = window.location.hostname;
		if (/^[\d.]+$/.test(host) || host.indexOf('.') === -1) return out; // IP or localhost
		var parts = host.split('.');
		while (parts.length >= 2) {
			var d = parts.join('.');
			out.push(d, '.' + d);
			parts.shift();
		}
		return out;
	}

	function pathCandidates() {
		var out = [ '/' ];
		var segs = window.location.pathname.split('/').filter(Boolean);
		var acc = '';
		for (var i = 0; i < segs.length && i < 8; i++) { acc += '/' + segs[i]; out.push(acc); }
		return out;
	}

	function deleteCookie(name) {
		var expired = '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; max-age=0';
		var domains = domainCandidates();
		var paths   = pathCandidates();
		for (var d = 0; d < domains.length; d++) {
			for (var p = 0; p < paths.length; p++) {
				document.cookie = name + expired + '; path=' + paths[p] + (domains[d] ? '; domain=' + domains[d] : '');
			}
		}
	}

	// Purge cookies for every category `state` denies. Called on explicit
	// consent changes only (save prefs / decline / withdraw / do-not-sell / GPC)
	// — not on every page load, so an admin-configured "never block" tracker
	// isn't fighting a delete on each request.
	function purgeCookies(state) {
		var prefixes = [];
		Object.keys(PURGE).forEach(function (cat) {
			if (cat === 'necessary') return;
			if (state && state[cat]) return; // still consented — leave alone
			prefixes = prefixes.concat(PURGE[cat]);
		});
		if (!prefixes.length) return;

		document.cookie.split(';').forEach(function (raw) {
			var pair = raw.trim();
			if (!pair) return;
			var eq   = pair.indexOf('=');
			var name = eq === -1 ? pair : pair.slice(0, eq);
			if (!name || KEEP.indexOf(name) !== -1) return;
			for (var i = 0; i < prefixes.length; i++) {
				if (nameMatches(name, prefixes[i])) { deleteCookie(name); return; }
			}
		});
	}

	// ---- reload on revocation -------------------------------------------
	// Blocking stops a tracker from LOADING; it cannot unload one that is
	// already running. If the visitor revokes a category whose scripts have
	// already executed on this page view, a reload is the only way to actually
	// stop them — otherwise e.g. Matomo re-writes _pk_id/_pk_ses milliseconds
	// after we purge them. Granting needs no reload: the blocker releases its
	// deferred scripts, so the common first-visit "Accept" never reloads.
	var liveCats = {}; // categories whose scripts have run during this page view

	function markLive(state) {
		Object.keys(state || {}).forEach(function (cat) {
			if (cat !== 'necessary' && state[cat]) { liveCats[cat] = true; }
		});
	}

	function revokesLiveCategory(next) {
		for (var cat in liveCats) {
			if (Object.prototype.hasOwnProperty.call(liveCats, cat) && !(next && next[cat])) {
				return true;
			}
		}
		return false;
	}

	function maybeReload(next, pending) {
		if (!revokesLiveCategory(next)) return false;
		var done = false;
		function go() {
			if (done) return;
			done = true;
			try { window.location.reload(); } catch (e) { /* ignore */ }
		}
		// Wait for the consent record + server-side cookie expiry to land, but
		// never hang the UI on a slow network.
		setTimeout(go, 1200);
		if (pending && typeof pending.then === 'function') { pending.then(go, go); }
		return true;
	}

	function effectiveMode() {
		// PHP now resolves this to 'optin' or 'optout' before it reaches the
		// page (Settings::compliance_mode), so there is normally nothing to
		// decide here.
		//
		// ANYTHING ELSE MEANS OLD CACHED HTML — a page rendered before 0.2.74
		// carrying mode:'auto' and a jurisdiction baked in at cache-fill time.
		// That value described whichever visitor happened to warm the cache,
		// not this one, which is the defect being fixed. So it is ignored
		// outright and the safe posture wins: block until consent. Do not
		// reintroduce a jurisdiction read here to "support" old pages — that
		// is the bug, and it degrades toward permissive.
		return (data.mode === 'optout') ? 'optout' : 'optin';
	}

	function defaultChoices() {
		var mode = effectiveMode();
		var out = { necessary: 1 };
		Object.keys(data.categories || {}).forEach(function (cat) {
			if (cat === 'necessary') return;
			if (mode === 'optout') {
				out[cat] = (data.defaultState && data.defaultState[cat] === 'off') ? 0 : 1;
			} else {
				out[cat] = (data.defaultState && data.defaultState[cat] === 'on') ? 1 : 0;
			}
		});
		return out;
	}

	// Google Consent Mode v2 + GTM dataLayer signal. The <head> stub set every
	// bucket to "denied"; here we send the matching `consent update` from our
	// category choices, then push a GTM event so tag triggers can react.
	// Category → bucket: analytics→analytics_storage; marketing→ad_storage +
	// ad_user_data + ad_personalization; functional→functionality_storage +
	// personalization_storage. security_storage stays granted.
	function pushConsentMode(state) {
		if (!data.googleConsentMode) return;
		var g = function (v) { return v ? 'granted' : 'denied'; };
		window.dataLayer = window.dataLayer || [];
		if (typeof window.gtag !== 'function') {
			window.gtag = function () { window.dataLayer.push(arguments); };
		}
		window.gtag('consent', 'update', {
			analytics_storage:       g(state.analytics),
			ad_storage:              g(state.marketing),
			ad_user_data:            g(state.marketing),
			ad_personalization:      g(state.marketing),
			functionality_storage:   g(state.functional),
			personalization_storage: g(state.functional)
		});
		window.dataLayer.push({ event: 'consentinel_update', consent: state });
	}

	// Persist the choice (cookie + log) AND activate matching scripts. Use
	// for explicit user actions (accept, decline, save prefs, GPC, DNS,
	// withdraw) — anything that records a consent record.
	function apply(state) {
		writeState(state);
		if (window.Consentinel && window.Consentinel.apply) {
			window.Consentinel.apply(state);
		}
		pushConsentMode(state);
	}

	// Activate scripts WITHOUT writing the consent cookie. Use when we want
	// scripts to run by default (e.g. CCPA implied-consent) but the visitor
	// hasn't actually made a choice yet — so the banner must keep showing
	// on every page load until they do.
	function activateOnly(state) {
		if (window.Consentinel && window.Consentinel.apply) {
			window.Consentinel.apply(state);
		}
		pushConsentMode(state);
	}

	// Returns the in-flight promise so a caller that is about to reload can wait
	// for the consent record — and the server's Set-Cookie expiries — to land.
	//
	// NO X-WP-NONCE. This route's permission_callback is '__return_true', and
	// WordPress core (wp-includes/rest-api.php, rest_cookie_check_errors)
	// ALLOWS a request that sends no nonce at all — `null === $nonce` sets the
	// current user to 0 and returns true — while rejecting a request that
	// sends a STALE one with a 403, before permission_callback is ever
	// consulted. A nonce is bound to a 12-24h tick and to the generating
	// session token, and it is baked into HTML that page caches serve for
	// days, so sending it could only ever fail a legitimate visitor and could
	// never stop a forger, who simply omits the header. CSRF defence here is
	// Consent::origin_matches(), which is what the endpoint's own docblock
	// always said. Do not add it back.
	//
	// NO `credentials: 'omit'` either, however tempting the symmetry with
	// reportVersion() above. Consent::purge_first_party_cookies() enumerates
	// cookie names from $_SERVER['HTTP_COOKIE'], and that is the ONLY way
	// HttpOnly first-party tracker cookies get expired on decline. Without the
	// Cookie header that loop iterates nothing and the server-side purge
	// silently becomes a no-op.
	function send(state, method) {
		if (!data.restUrl) return null;
		var attempt = 0;
		function attemptOnce() {
			attempt++;
			return fetch(data.restUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				// gpc_signal is the CLIENT channel (navigator.globalPrivacyControl);
				// the server records the Sec-GPC header beside it and never merges
				// the two — see Consent::record().
				body: JSON.stringify({ choices: state, method: method, gpc_signal: gpcSignal }),
				keepalive: true // survive a reload triggered immediately after
			}).then(function (res) {
				if (res.ok) {
					// A 200 is not proof of a write: read the body's own `ok`.
					return res.json().then(function (body) {
						if (body && body.ok === false) { throw { cgStatus: 500 }; }
						return body;
					}, function () { return null; }); // unparseable body, but a 2xx — accept
				}
				throw { cgStatus: res.status };
			}).catch(function (err) {
				var status = (err && err.cgStatus) || 0;
				var wait = retryDecision(status, attempt);
				if (wait < 0) return null; // give up quietly — see the note below
				return new Promise(function (resolve) { setTimeout(resolve, wait); })
					.then(attemptOnce);
			});
		}
		// Failure is deliberately NOT surfaced to the visitor. Their choice is
		// already in force — apply() writes the cookie and reconfigures the
		// blocker before send() is ever called — so a notice would disclose the
		// operator's server state to someone who can do nothing about it, and a
		// banner that refuses to close would hand anyone with curl (a 429 is
		// unauthenticated) an undismissable banner on a customer's site. The
		// operator is told instead, server-side: a failed WRITE raises an admin
		// notice and a Site Health row (Consent_Health). A failure that never
		// reaches our code — a WAF or core rejecting the request above us — is
		// not visible to either, and deliberately is not reported from here: a
		// client cannot report a failure except over the network that just
		// failed.
		try { return attemptOnce(); } catch (e) { return null; }
	}

	function show(open) {
		root.hidden = !open;
		document.documentElement.classList.toggle('cg-open', !!open);
		if (!open) {
			// Dismissing the widget fully resets modal state so a later
			// auto-show or shortcode reopen starts clean: close the modal and
			// drop the modal-only flag (set when the prefs modal was opened on
			// its own via the shortcode). Every terminal path — acceptAll,
			// declineAll, savePrefs — routes through here.
			var p = root.querySelector('.cg-prefs');
			if (p) p.hidden = true;
			root.classList.remove('cg-modal-only');
			root.classList.remove('cg-prefs-open');
		}
	}

	function showPrefs(open) {
		var p = root.querySelector('.cg-prefs');
		if (open) {
			// Re-read the live consent cookie so the category switches reflect the
			// current state — it may have changed since page load (accept/decline
			// in the banner, or the Do-Not-Sell / withdraw shortcode buttons).
			syncSwitches(readState() || defaultChoices());
		}
		p.hidden = !open;
		// Hide the banner bar while the modal is open — regardless of how the
		// modal was opened. The modal is a full-screen scrim with its own
		// actions, so the banner behind it is redundant; a full-width bar in
		// particular shows through the scrim and looks like it "reappeared".
		// (cg-modal-only handles the standalone case; this covers opening the
		// modal from an already-visible banner too.) Closing removes it, so a
		// not-yet-consented visitor returns to the banner.
		root.classList.toggle('cg-prefs-open', !!open);
	}

	// Populate detected trackers per category
	function paintDetected() {
		var holder = root.querySelector('[data-cg-detected]');
		if (!holder) return;
		var groups = '';
		var total = 0;
		var detected = data.detected || {};
		Object.keys(data.categories).forEach(function (cat) {
			if (cat === 'necessary') return;
			var list = detected[cat] || [];
			var desc = root.querySelector('[data-cg-desc="' + cat + '"]');
			if (desc) {
				desc.textContent = list.length
					? list.length + ' ' + (list.length === 1 ? 'tracker' : 'trackers') + ' detected'
					: data.i18n.noneDetected;
			}
			if (list.length) {
				total += list.length;
				groups += '<div class="cg-detected__group"><span class="cg-detected__title">' + escapeHtml(data.categories[cat]) + '</span><ul>';
				list.forEach(function (t) {
					groups += '<li><strong>' + escapeHtml(t.name) + '</strong>'
						+ ' <span class="cg-detected__data">&mdash; ' + escapeHtml(t.data) + '</span></li>';
				});
				groups += '</ul></div>';
			}
		});
		// Collapse the per-tracker detail behind a disclosure so the modal stays
		// short (esp. on mobile). The per-category "N trackers detected" counts
		// above stay visible; this reveals the descriptions on demand. Collapsed
		// by default (no `open`). Native <details> = keyboard/AT accessible.
		if (total) {
			var label = escapeHtml(data.i18n.detectedTitle || 'Trackers detected on this site') + ' (' + total + ')';
			holder.innerHTML = '<details class="cg-detected__acc">'
				+ '<summary class="cg-detected__summary">' + label + '</summary>'
				+ '<div class="cg-detected__list">' + groups + '</div>'
				+ '</details>';
		} else {
			holder.innerHTML = '';
		}
	}

	function escapeHtml(s) {
		return String(s || '').replace(/[&<>"']/g, function (c) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
		});
	}

	function syncSwitches(state) {
		root.querySelectorAll('input[data-cg-cat]').forEach(function (input) {
			var cat = input.getAttribute('data-cg-cat');
			if (cat === 'necessary') { input.checked = true; return; }
			input.checked = !!state[cat];
		});
	}

	function readSwitches() {
		var out = { necessary: 1 };
		root.querySelectorAll('input[data-cg-cat]').forEach(function (input) {
			var cat = input.getAttribute('data-cg-cat');
			if (cat === 'necessary') return;
			out[cat] = input.checked ? 1 : 0;
		});
		return out;
	}

	function acceptAll() {
		var s = { necessary: 1 };
		Object.keys(data.categories).forEach(function (cat) {
			if (cat !== 'necessary') s[cat] = 1;
		});
		apply(s); send(s, 'accept-all');
		markLive(s); // released scripts are now running
		show(false);
	}

	function declineAll() {
		var s = { necessary: 1 };
		Object.keys(data.categories).forEach(function (cat) {
			if (cat !== 'necessary') s[cat] = 0;
		});
		apply(s);
		var pending = send(s, 'decline-all');
		purgeCookies(s);
		if (maybeReload(s, pending)) return;
		show(false);
	}

	// Withdraw revokes consent for all non-essential categories. Reuses
	// declineAll() but is exposed as its own action so callers can hook
	// custom UI to it later (toast, confirmation, etc.).
	function withdrawAll(method) {
		var s = { necessary: 1 };
		Object.keys(data.categories).forEach(function (cat) {
			if (cat !== 'necessary') s[cat] = 0;
		});
		apply(s);
		var pending = send(s, method || 'withdraw');
		purgeCookies(s);
		syncSwitches(s); // reflect the withdrawal in the modal switches if it's open
		maybeReload(s, pending); // stop any tracker already running
	}

	function savePrefs() {
		var s = readSwitches();
		apply(s);
		var pending = send(s, 'preferences');
		purgeCookies(s); // drop cookies for any category the visitor just turned off
		if (maybeReload(s, pending)) return; // a running category was switched off
		markLive(s);
		showPrefs(false);
		show(false);
	}

	root.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-cg-action]');
		if (!btn) return;
		var action = btn.getAttribute('data-cg-action');
		if (action === 'accept')        acceptAll();
		else if (action === 'decline')  declineAll();
		else if (action === 'dismiss') {
			// The banner's "×". Deliberately records NOTHING — no cookie, no
			// grant, no consent event — so the blocker keeps blocking and the
			// banner returns on the next page load. It used to be wired to
			// acceptAll(); counsel review (2026-08-11, A8) found that closing a
			// banner is not the clear affirmative action consent requires, which
			// made everything running afterwards arguably unconsented.
			show(false);
		}
		else if (action === 'prefs')    { showPrefs(true); }
		else if (action === 'prefs-close') {
			// If the modal was opened on its own (shortcode), dismiss the whole
			// widget — otherwise show(false)'s reset leaves the banner behind.
			// If it was opened from the banner, just close the modal and return
			// to the banner underneath.
			if (root.classList.contains('cg-modal-only')) { show(false); }
			else { showPrefs(false); }
		}
		else if (action === 'prefs-save')  { savePrefs(); }
	});

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-cg-action]');
		if (!btn) return;
		var action = btn.getAttribute('data-cg-action');
		if (action === 'reopen') {
			// Open ONLY the preferences modal. If the banner isn't already on
			// screen (the common case — the visitor already chose and is
			// revisiting prefs), reveal the root just to host the modal and mark
			// it modal-only so the banner bar stays hidden (CSS) and closing
			// dismisses everything. If the banner IS showing (a not-yet-consented
			// visitor), leave it: the modal overlays it and closing returns to it.
			if (root.hidden) { root.classList.add('cg-modal-only'); }
			show(true); showPrefs(true);
		} else if (action === 'dns') {
			// CCPA "Do Not Sell" — flip marketing+analytics+social off and record.
			var s = readState() || defaultChoices();
			s.marketing = 0; s.analytics = 0; s.social = 0;
			apply(s);
			var pending = send(s, 'do-not-sell');
			purgeCookies(s);
			syncSwitches(s); // reflect the opt-out in the modal switches if it's open
			btn.setAttribute('data-cg-state', 'opted-out');
			btn.textContent = data.i18n.optedOut || btn.textContent;
			maybeReload(s, pending); // stop any tracker already running
		} else if (action === 'withdraw') {
			withdrawAll('withdraw');
			btn.setAttribute('data-cg-state', 'withdrawn');
		}
	});

	// "Allow <category> cookies" on a blocked-embed placeholder (blocker.js,
	// blockFrame()). A real, recorded consent decision — method 'embed' — for
	// that ONE category; every other category keeps its current value, and an
	// undecided opt-in visitor's other categories stay denied. In opt-IN mode it
	// is NOT seeded from defaultChoices(): Its toggle defaults are all 'on', so
	// it would grant everything on one click. The banner, if open, is left open — the visitor
	// may still decide the rest.
	document.addEventListener('consentinel:embed-allow', function (e) {
		var cat = e && e.detail && e.detail.category;
		if (!cat || cat === 'necessary' || !data.categories || !Object.prototype.hasOwnProperty.call(data.categories, cat)) return;
		// What is ACTUALLY in force: The stored decision, or — for an undecided
		// visitor in opt-out mode — the seed activateOnly() already ran. Seeding
		// opt-out from {} would record categories that are running as denied,
		// without stopping them, so the record would contradict the page.
		var cur = readState() || (effectiveMode() === 'optout' ? defaultChoices() : {});
		var s = { necessary: 1 };
		Object.keys(data.categories).forEach(function (c) {
			if (c !== 'necessary') s[c] = cur[c] ? 1 : 0;
		});
		s[cat] = 1;
		apply(s);
		send(s, 'embed');
		markLive(s);
		syncSwitches(s);
		paintShortcodeState();
	});

	// Boot
	var existing = readState();
	paintDetected();

	// Reflect the current opt-out state on any DNS / withdraw shortcode buttons.
	function paintShortcodeState() {
		var s = readState();
		var optedOut = s && !s.marketing && !s.analytics && !s.social;
		document.querySelectorAll('[data-cg-action="dns"]').forEach(function (b) {
			if (optedOut) {
				b.setAttribute('data-cg-state', 'opted-out');
				if (data.i18n && data.i18n.optedOut) b.textContent = data.i18n.optedOut;
			}
		});
	}

	if (existing) {
		syncSwitches(existing);
		apply(existing); // re-trigger script activation
		markLive(existing); // whatever is consented has now loaded on this page
		// Boot purge: clear cookies for categories the visitor has denied. Catches
		// leftovers a still-running tracker re-wrote after an earlier purge, and
		// anything a "Never block" tracker sets despite the category being off.
		purgeCookies(existing);
		paintShortcodeState();
	} else if (gpcSignal) {
		// Browser is sending Global Privacy Control. Treat as deemed opt-out
		// (CPRA §1798.135(b)(1)) — zero out non-essential categories, record
		// the signal, suppress the banner.
		var gpcState = { necessary: 1 };
		Object.keys(data.categories).forEach(function (cat) {
			if (cat !== 'necessary') gpcState[cat] = 0;
		});
		syncSwitches(gpcState);
		apply(gpcState);
		send(gpcState, 'gpc');
		purgeCookies(gpcState); // deemed opt-out — clear what we can reach

		paintShortcodeState();
	} else {
		var seed = defaultChoices();
		syncSwitches(seed);
		if (effectiveMode() === 'optout') {
			// CCPA: scripts may run by default, but consent isn't a recorded
			// choice yet — activate without persisting so the banner keeps
			// showing on every page load until the visitor explicitly acts.
			activateOnly(seed);
			markLive(seed); // those scripts are now running
		}
		// Only auto-show if the admin hasn't disabled the banner. Even when
		// disabled, the root markup is rendered so shortcodes can still open
		// the preferences modal.
		if (data.bannerEnabled !== false) {
			show(true);
		}
	}

	// Last, deliberately: the consent UI is fully wired by this point, so a
	// throw inside the reporter cannot leave the banner half-initialized.
	reportVersion(data);
	} // init
})();
