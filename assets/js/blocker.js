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
	var nativeSetAttribute = Element.prototype.setAttribute;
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
						nativeSetAttribute.call(el, 'data-consentinel-blocked', rule.id);
						if (rule.mode === 'until') { deferred.push({ el: el, src: v, rule: rule }); }
						fireBlockedError(el); // let anti-flicker snippets un-hide the page
						placeContainers(rule);
						return; // no real src attribute => no network request
					}
					nativeSetAttribute.call(el, 'src', v);
				}
			});
			// setAttribute('src', …) bypasses the property setter above and the
			// browser fetches on insertion, before the observer can act. jQuery's
			// $('<script>', { src }) takes exactly this route — it is how
			// Elementor's Video widget loads YouTube's IFrame API, which leaked
			// before consent in 10/10 benchmark runs with the setter alone.
			el.setAttribute = function (name, value) {
				if (String(name).toLowerCase() === 'src') { el.src = value; return; }
				return nativeSetAttribute.call(el, name, value);
			};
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
		if (tag === 'IFRAME') {
			var fsrc = node.getAttribute && node.getAttribute('src');
			var frule = ruleForUrl(fsrc);
			if (shouldBlock(frule)) { blockFrame(node, frule, fsrc); }
			return;
		}
		// An embed often arrives INSIDE a wrapper (a widget's container, a
		// builder section): The observer reports only the wrapper, so look
		// inside it for frames. Frames only — script handling is unchanged.
		if (node.querySelectorAll) {
			var inner = node.querySelectorAll('iframe');
			for (var k = 0; k < inner.length; k++) { neutralize(inner[k]); }
		}
		if (tag === 'SCRIPT' || tag === 'IMG') {
			var src = node.getAttribute && node.getAttribute('src');
			var rule = ruleForUrl(src);
			if (shouldBlock(rule)) {
				node.setAttribute('data-consentinel-blocked', rule.id);
				try { node.removeAttribute('src'); } catch (e) {}
				if (tag === 'SCRIPT') {
					node.type = 'javascript/blocked';
					fireBlockedError(node);
					// Held, not discarded: Without this an 'until' script stripped
					// here (a widget loader printed in post content) never runs
					// after consent on the same page.
					if (rule.mode === 'until') { deferred.push({ el: node, src: src, rule: rule }); }
					placeContainers(rule);
				}
			}
		}
	}
	// ---- blocked embeds: Placeholder, in-place release, in-place re-block ----
	// An iframe the rules block keeps its element and its URL (in
	// data-consentinel-src) and shows a placeholder drawn with srcdoc, so the
	// visitor sees what is held back instead of an empty box, and the frame
	// keeps its exact size. Removing src and setting srcdoc both cancel the
	// frame's pending navigation — but THE BROWSER HAS USUALLY ALREADY ISSUED
	// IT: A parser- or script-inserted iframe starts its request before this
	// observer runs, so a blocked embed is ABORTED, not prevented. Never
	// describe this as "no request". Only a loading="lazy" frame below the fold
	// is genuinely never requested.
	var EMBED = window.ConsentinelEmbedText || {};
	function esc(v) {
		return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	// Function replacer: A string replacement would expand `$&`/`$'` inside a
	// translated label. Accepts %s and the numbered %1$s a translator may use.
	function fill(tpl, v) { return String(tpl || '').replace(/%(?:1\$)?s/g, function () { return v; }); }
	// A sandbox without allow-same-origin gives the srcdoc document an opaque
	// origin: It still RENDERS, but this page cannot reach into it to wire the
	// button. Such frames get the text-only variant rather than a dead button.
	function frameReachable(f) {
		if (!f.hasAttribute('sandbox')) return true;
		return /(^|\s)allow-same-origin(\s|$)/.test(f.getAttribute('sandbox') || '');
	}
	function placeholderDoc(rule, withButton) {
		var cat = (EMBED.categories && EMBED.categories[rule.category]) || rule.category;
		var body;
		var button = '';
		if (rule.mode === 'always') {
			body = esc(EMBED.always);
		} else if (withButton) {
			body = esc(EMBED.intro) + ' ' + esc(fill(EMBED.until, cat));
			button = '<button type="button" data-consentinel-allow="' + esc(rule.category) + '">' + esc(fill(EMBED.button, cat)) + '</button>';
		} else {
			body = esc(EMBED.intro) + ' ' + esc(fill(EMBED.noButton, cat));
		}
		return '<!doctype html><html><head><meta charset="utf-8"><style>'
			+ 'html,body{margin:0;height:100%}'
			+ 'body{display:flex;align-items:center;justify-content:center;box-sizing:border-box;padding:16px;'
			+ 'background:#f3f4f6;color:#1a1a1a;text-align:center;'
			+ 'font:14px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}'
			+ '.cx{max-width:32em}.cx-n{font-weight:600;margin:0 0 6px}p{margin:0 0 12px}'
			+ 'button{font:inherit;font-weight:600;padding:8px 16px;border:0;border-radius:6px;background:#1a1a1a;color:#fff;cursor:pointer}'
			+ 'button:focus-visible{outline:3px solid #2563eb;outline-offset:2px}'
			+ '</style></head><body><div class="cx"><p class="cx-n">' + esc(rule.name || EMBED.fallback) + '</p><p>' + body + '</p>' + button + '</div></body></html>';
	}
	function wireButton(f) {
		var doc;
		try { doc = f.contentDocument; } catch (e) { return; }
		if (!doc || !(f.hasAttribute('data-consentinel-src') || f.hasAttribute('data-consentinel-placeholder'))) return;
		doc.addEventListener('click', function (e) {
			var b = e.target && e.target.closest && e.target.closest('[data-consentinel-allow]');
			if (!b) return;
			document.dispatchEvent(new CustomEvent('consentinel:embed-allow', { detail: { category: b.getAttribute('data-consentinel-allow') } }));
		});
	}
	function blockFrame(f, rule, src) {
		f.setAttribute('data-consentinel-blocked', rule.id);
		// A frame that already carries srcdoc never fetched its src (srcdoc
		// wins), so there is nothing to hold and no placeholder to draw.
		if (f.hasAttribute('srcdoc')) { try { f.removeAttribute('src'); } catch (e) {} return; }
		f.setAttribute('data-consentinel-src', src);
		try { f.removeAttribute('src'); } catch (e) {}
		var reachable = frameReachable(f);
		if (reachable && !f.__cxWired) {
			f.__cxWired = true;
			f.addEventListener('load', function () { wireButton(f); });
		}
		f.setAttribute('srcdoc', placeholderDoc(rule, reachable));
	}
	function releaseFrame(f) {
		var src = f.getAttribute('data-consentinel-src');
		f.removeAttribute('data-consentinel-src');
		f.removeAttribute('data-consentinel-blocked');
		// Order matters: While srcdoc is present it wins over src, so the
		// placeholder must go first or the embed never loads.
		f.removeAttribute('srcdoc');
		if (src) { f.setAttribute('src', src); }
	}
	// Script-built embeds (Elementor's Video widget builds a YouTube player
	// from the IFrame API; Calendly's inline widget builds its frame from
	// widget.js) have NO iframe while their script is held, so blockFrame()
	// never runs and the visitor would see an empty box. Rules may name the
	// CONTAINER such a widget renders into; while the rule blocks, the
	// container gets the same placeholder in a frame of its own.
	function placeContainers(rule) {
		if (!rule || !rule.containers || !rule.containers.length || !document.querySelectorAll) return;
		var run = function () {
			if (!shouldBlock(rule)) return;
			for (var i = 0; i < rule.containers.length; i++) {
				var boxes;
				try { boxes = document.querySelectorAll(rule.containers[i]); } catch (e) { continue; }
				for (var j = 0; j < boxes.length; j++) {
					var box = boxes[j];
					if (box.querySelector('iframe')) continue; // already has a frame (ours, or a held one)
					var ph = nativeCreate('iframe');
					nativeSetAttribute.call(ph, 'data-consentinel-placeholder', rule.id);
					nativeSetAttribute.call(ph, 'title', rule.name || EMBED.fallback || '');
					ph.style.cssText = 'display:block;width:100%;height:100%;min-height:220px;border:0;';
					ph.addEventListener('load', function () { wireButton(this); });
					nativeSetAttribute.call(ph, 'srcdoc', placeholderDoc(rule, true));
					box.appendChild(ph);
				}
			}
		};
		if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
	}
	function removeReleasedPlaceholders() {
		var phs = document.querySelectorAll ? document.querySelectorAll('iframe[data-consentinel-placeholder]') : [];
		for (var i = 0; i < phs.length; i++) {
			var id = phs[i].getAttribute('data-consentinel-placeholder');
			for (var r = 0; r < RULES.length; r++) {
				if (RULES[r].id === id && !shouldBlock(RULES[r])) { phs[i].parentNode.removeChild(phs[i]); break; }
			}
		}
	}

	// A loader the SERVER already gated (script_loader_tag, or output-buffer
	// gating) arrives as type="text/plain" data-consentinel-gated and never
	// passes through interceptScript()/neutralize(), so nothing above would
	// draw its container placeholder. Check once the document is parsed.
	document.addEventListener('DOMContentLoaded', function () {
		for (var r = 0; r < RULES.length; r++) {
			var rule = RULES[r];
			if (!rule.containers || !shouldBlock(rule)) continue;
			if (document.querySelector('script[data-consentinel-gated="' + String(rule.id).replace(/["\\]/g, '') + '"]')) { placeContainers(rule); }
		}
	});

	// Run on every consent change. Releases what is now allowed and — the
	// withdrawal half — empties a RUNNING embed whose category was just
	// denied, instead of leaving it live until banner.js reloads the page.
	function syncFrames() {
		removeReleasedPlaceholders();
		var frames = document.getElementsByTagName('iframe');
		for (var i = 0; i < frames.length; i++) {
			var f = frames[i];
			if (f.hasAttribute('data-consentinel-placeholder')) continue;
			var held = f.getAttribute('data-consentinel-src');
			if (held) {
				if (!shouldBlock(ruleForUrl(held))) { releaseFrame(f); }
				continue;
			}
			var live = f.getAttribute('src');
			var rule = ruleForUrl(live);
			if (shouldBlock(rule)) { blockFrame(f, rule, live); }
		}
	}

	if (window.MutationObserver) {
		var mo = new MutationObserver(function (muts) {
			for (var i = 0; i < muts.length; i++) {
				var added = muts[i].addedNodes;
				if (muts[i].type === 'attributes') {
					// A src assigned to a frame ALREADY in the page — lazy-load
					// plugins swap data-src → src on scroll. Our own release sets
					// src too, but by then the rule no longer blocks, so this is a
					// no-op for it.
					var t = muts[i].target;
					if (t && t.tagName === 'IFRAME' && !t.hasAttribute('data-consentinel-placeholder')) { neutralize(t); }
					continue;
				}
				for (var j = 0; j < added.length; j++) { neutralize(added[j]); }
			}
		});
		try { mo.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['src'] }); } catch (e) {}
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
		syncFrames();
		document.dispatchEvent(new CustomEvent('consentinel:applied', { detail: current }));
	};

	// Auto-apply whatever consent already exists on page load.
	if (current && Object.keys(current).length) {
		document.addEventListener('DOMContentLoaded', function () {
			window.Consentinel.apply(current);
		});
	}
})();
