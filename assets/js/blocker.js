(function () {
	'use strict';

	// Per-tracker blocking rules, inlined by the server just before this script
	// (see Frontend::inject_blocker). Each: { id, category, mode, domains[] },
	// mode is 'always' or 'until'. 'never' trackers are omitted server-side.
	var RULES = (window.ConsentinelBlockRules && window.ConsentinelBlockRules.length)
		? window.ConsentinelBlockRules : [];

	function read() {
		try {
			var m = document.cookie.match(/(?:^|; )consentinel_v1=([^;]+)/);
			if (!m) m = document.cookie.match(/(?:^|; )consent_guard_v1=([^;]+)/); // legacy pre-rename
			if (!m) return null;
			return JSON.parse(decodeURIComponent(m[1]));
		} catch (e) { return null; }
	}

	var current = read() || { necessary: 1 };
	window.Consentinel = window.Consentinel || {};
	window.Consentinel.state = current;
	window.Consentinel.allowed = function (cat) {
		return cat === 'necessary' || !!current[cat];
	};

	// ---- rule matching --------------------------------------------------
	function ruleForUrl(url) {
		if (!url || !RULES.length) return null;
		url = String(url);
		for (var i = 0; i < RULES.length; i++) {
			var doms = RULES[i].domains || [];
			for (var j = 0; j < doms.length; j++) {
				if (url.indexOf(doms[j]) !== -1) return RULES[i];
			}
		}
		return null;
	}
	function shouldBlock(rule) {
		if (!rule) return false;
		if (rule.mode === 'always') return true;
		return !window.Consentinel.allowed(rule.category); // 'until'
	}

	var nativeCreate = document.createElement.bind(document);
	var deferred = []; // scripts blocked under 'until', awaiting consent: { el, src, rule }

	// Anti-flicker snippets (Zoho PageSense "Smart Code", Google Optimize, VWO,
	// Optimizely) hide the page with CSS until their script fires `load` or
	// `error`, with a multi-second timeout as the only fallback. We block by
	// never assigning a real src, so the browser fires neither event — the page
	// would stay blank until that timeout expires. Dispatch a synthetic `error`
	// on the next tick so those snippets reveal the page immediately.
	function fireBlockedError(el) {
		setTimeout(function () {
			try {
				el.dispatchEvent(new Event('error'));
			} catch (e) {
				try {
					var ev = document.createEvent('Event');
					ev.initEvent('error', false, false);
					el.dispatchEvent(ev);
				} catch (e2) { /* nothing more we can do */ }
			}
		}, 0);
	}

	// ---- intercept dynamically-created scripts --------------------------
	// Most trackers load via document.createElement('script'); s.src = '...'.
	// We wrap the src setter so a blocked domain never gets a real src (so the
	// browser never fetches it), and stash 'until' scripts for later release.
	function interceptScript(el) {
		var realSrc = '';
		try {
			Object.defineProperty(el, 'src', {
				configurable: true,
				enumerable: true,
				get: function () { return realSrc; },
				set: function (v) {
					realSrc = v;
					var rule = ruleForUrl(v);
					if (shouldBlock(rule)) {
						el.type = 'javascript/blocked';
						el.setAttribute('data-consentinel-blocked', rule.id);
						if (rule.mode === 'until') { deferred.push({ el: el, src: v, rule: rule }); }
						fireBlockedError(el); // let anti-flicker snippets un-hide the page
						return; // no real src attribute => no network request
					}
					el.setAttribute('src', v);
				}
			});
		} catch (e) { /* leave element untouched on failure */ }
	}

	document.createElement = function (tag) {
		var el = nativeCreate(tag);
		if (typeof tag === 'string' && tag.toLowerCase() === 'script') { interceptScript(el); }
		return el;
	};

	// ---- intercept network APIs (beacons, pixels, XHR) ------------------
	if (window.fetch) {
		var origFetch = window.fetch;
		window.fetch = function (input) {
			var url = typeof input === 'string' ? input : (input && input.url) || '';
			if (shouldBlock(ruleForUrl(url))) {
				return Promise.reject(new Error('Consentinel: blocked'));
			}
			return origFetch.apply(this, arguments);
		};
	}

	if (window.XMLHttpRequest) {
		var origOpen = XMLHttpRequest.prototype.open;
		XMLHttpRequest.prototype.open = function (method, url) {
			this.__cxUrl = url;
			return origOpen.apply(this, arguments);
		};
		var origSend = XMLHttpRequest.prototype.send;
		XMLHttpRequest.prototype.send = function () {
			if (shouldBlock(ruleForUrl(this.__cxUrl))) {
				try { this.abort(); } catch (e) {}
				return;
			}
			return origSend.apply(this, arguments);
		};
	}

	if (navigator.sendBeacon) {
		var origBeacon = navigator.sendBeacon.bind(navigator);
		navigator.sendBeacon = function (url, data) {
			if (shouldBlock(ruleForUrl(url))) { return false; }
			return origBeacon(url, data);
		};
	}

	// Tracking pixels via `new Image(); img.src = '...'` (never enter the DOM,
	// so a MutationObserver won't catch them) — intercept the src setter.
	try {
		var imgSrc = Object.getOwnPropertyDescriptor(HTMLImageElement.prototype, 'src');
		if (imgSrc && imgSrc.set) {
			Object.defineProperty(HTMLImageElement.prototype, 'src', {
				configurable: true,
				enumerable: imgSrc.enumerable,
				get: imgSrc.get,
				set: function (v) {
					if (shouldBlock(ruleForUrl(v))) { return; }
					return imgSrc.set.call(this, v);
				}
			});
		}
	} catch (e) { /* ignore */ }

	// ---- MutationObserver backstop --------------------------------------
	// Catches <script>/<iframe>/<img> inserted by innerHTML or other paths
	// that skip createElement. Best-effort: for already-loading resources
	// this may be too late, but it neutralizes many embeds and pixels.
	function neutralize(node) {
		if (!node || node.nodeType !== 1) return;
		// Already gated server-side by script_loader_tag (0.2.52) — leave it
		// ALONE. It is already inert (a browser neither fetches nor runs a
		// text/plain script), and touching it destroys recoverability twice
		// over: the branch below overwrites type with 'javascript/blocked',
		// which activate()'s selector cannot match, AND strips the src that
		// activate() rebuilds the script from. The result is a tracker that
		// never runs again even for a fully consenting visitor — silently,
		// behind a working banner and a recorded consent. Observed live on
		// bizproweb.net 2026-07-22, before this guard existed.
		if (node.hasAttribute && node.hasAttribute('data-consentinel-gated')) return;
		var tag = node.tagName;
		if (tag === 'SCRIPT' || tag === 'IFRAME' || tag === 'IMG') {
			var src = node.getAttribute && node.getAttribute('src');
			var rule = ruleForUrl(src);
			if (shouldBlock(rule)) {
				node.setAttribute('data-consentinel-blocked', rule.id);
				try { node.removeAttribute('src'); } catch (e) {}
				if (tag === 'SCRIPT') { node.type = 'javascript/blocked'; fireBlockedError(node); }
			}
		}
	}
	if (window.MutationObserver) {
		var mo = new MutationObserver(function (muts) {
			for (var i = 0; i < muts.length; i++) {
				var added = muts[i].addedNodes;
				for (var j = 0; j < added.length; j++) { neutralize(added[j]); }
			}
		});
		try { mo.observe(document.documentElement, { childList: true, subtree: true }); } catch (e) {}
	}

	// ---- text/plain activation (manual tagging path) --------------------
	function activate(cat) {
		var nodes = document.querySelectorAll('script[type="text/plain"][data-consent="' + cat + '"]');
		nodes.forEach(function (node) {
			var fresh = nativeCreate('script');
			for (var i = 0; i < node.attributes.length; i++) {
				var a = node.attributes[i];
				if (a.name === 'type' || a.name === 'data-consent') continue;
				fresh.setAttribute(a.name, a.value);
			}
			if (node.src) { fresh.src = node.src; } else { fresh.text = node.text; }
			node.parentNode.replaceChild(fresh, node);
		});
	}

	// ---- release deferred 'until' scripts once consent is given ---------
	function releaseDeferred() {
		var still = [];
		deferred.forEach(function (d) {
			if (shouldBlock(d.rule)) { still.push(d); return; }
			var fresh = nativeCreate('script');
			var el = d.el;
			for (var i = 0; i < el.attributes.length; i++) {
				var a = el.attributes[i];
				if (a.name === 'type' || a.name === 'src' || a.name === 'data-consentinel-blocked') continue;
				fresh.setAttribute(a.name, a.value);
			}
			fresh.src = d.src; // native element => loads normally now that it's allowed
			var parent = el.parentNode || document.head || document.documentElement;
			parent.appendChild(fresh);
			if (el.parentNode) { el.parentNode.removeChild(el); }
		});
		deferred = still;
	}

	window.Consentinel.apply = function (state) {
		current = state || current;
		window.Consentinel.state = current;
		Object.keys(current).forEach(function (cat) { if (current[cat]) activate(cat); });
		releaseDeferred();
		document.dispatchEvent(new CustomEvent('consentinel:applied', { detail: current }));
	};

	// Auto-apply whatever consent already exists on page load.
	if (current && Object.keys(current).length) {
		document.addEventListener('DOMContentLoaded', function () {
			window.Consentinel.apply(current);
		});
	}
})();
