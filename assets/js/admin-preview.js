(function () {
	'use strict';

	var data   = window.ConsentinelPreview || {};
	var labels = data.labels || { privacy: 'Privacy policy', cookie: 'Cookie policy', terms: 'Terms of Use' };

	var root = document.getElementById('cg-preview-root');
	if (!root) {
		return; // preview not on the page
	}

	var titleEl = root.querySelector('[data-cg-pv="title"]');
	var msgEl   = root.querySelector('[data-cg-pv="message"]');
	var linksEl = root.querySelector('[data-cg-pv="links"]');
	var declineBtn = root.querySelector('[data-cg-pv="decline"]');
	var prefsBtn   = root.querySelector('[data-cg-pv="prefs"]');

	// Source controls (may be absent if the markup changes — guard each use).
	var fTitle    = document.getElementById('cg-title-field');
	var fMessage  = document.getElementById('cg-message');
	var fAccent   = document.getElementById('cg-accent');
	var fBgColor     = document.getElementById('cg-bg-color');
	var fBorderColor = document.getElementById('cg-border-color');
	var fTitleColor  = document.getElementById('cg-title-color');
	var fTextColor   = document.getElementById('cg-text-color');
	var fPosition = document.getElementById('cg-position');
	var fLayout   = document.getElementById('cg-layout');
	var fBoxAlign = document.getElementById('cg-box-align');
	var fPrivacy  = document.getElementById('cg-privacy');
	var fCookie   = document.getElementById('cg-cookie-policy');
	var fTerms    = document.getElementById('cg-terms');
	var fDecline  = document.querySelector('input[name="cg[show_decline]"]');
	var fPrefs    = document.querySelector('input[name="cg[show_preferences]"]');
	var boxAlignRow = document.getElementById('cg-box-align-row');
	// Typography & shape controls.
	var fFont       = document.getElementById('cg-font');
	var fFontCustom = document.getElementById('cg-font-custom');
	var fFontSize   = document.getElementById('cg-font-size');
	var fTitleSize  = document.getElementById('cg-title-size');
	var fRadius     = document.getElementById('cg-radius');
	var fBtnRadius  = document.getElementById('cg-btn-radius');
	var fBtnCase    = document.getElementById('cg-btn-case');

	function setText(el, value) {
		if (el) {
			el.textContent = value;
		}
	}

	function updateTitle() {
		if (fTitle) { setText(titleEl, fTitle.value); }
	}

	function updateMessage() {
		// textContent, not innerHTML — the preview shows the copy as plain text.
		if (fMessage) { setText(msgEl, fMessage.value); }
	}

	// Legible text color (near-black or white) for a solid background, via the
	// WCAG luminance. Mirrors consentinel_contrast_color() in PHP so the preview's
	// primary "Accept" button matches what the live banner will render.
	function contrastColor(hex) {
		hex = String(hex || '').replace(/^#/, '').trim();
		if (hex.length === 3) { hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2]; }
		if (!/^[0-9a-fA-F]{6}$/.test(hex)) { return '#ffffff'; }
		// WCAG relative luminance — port of consentinel_contrast_color() (PHP)
		// and contrastColor() in Cloud's packages/shared. Three copies; keep
		// them byte-equivalent. Picks whichever text color gives the higher
		// WCAG ratio: soft black wherever it reaches 4.5:1, pure black only on
		// the mid-tones where it cannot. Floor 4.50:1 over every color.
		function lin(c) { var v = c / 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }
		function lum(r, g, b) { return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b); }
		var l = lum(parseInt(hex.slice(0, 2), 16), parseInt(hex.slice(2, 4), 16), parseInt(hex.slice(4, 6), 16));
		function ratio(lt) { return (Math.max(l, lt) + 0.05) / (Math.min(l, lt) + 0.05); }
		var soft = ratio(lum(26, 26, 26)), white = ratio(1);
		if (Math.max(soft, white) >= 4.5) { return soft >= white ? '#1a1a1a' : '#ffffff'; }
		return ratio(0) >= white ? '#000000' : '#ffffff';
	}

	function updateAccent() {
		if (fAccent) {
			root.style.setProperty('--cg-accent', fAccent.value);
			root.style.setProperty('--cg-accent-fg', contrastColor(fAccent.value));
		}
	}

	// Color custom properties: background, border, title, and body text.
	function setVar(input, prop) {
		if (input) { root.style.setProperty(prop, input.value); }
	}
	function updateBgColor() {
		setVar(fBgColor, '--cg-bg');
		// Keep the background's auto-contrast color (used by policy links, and
		// the modal's muted text) in sync as the background changes.
		if (fBgColor) { root.style.setProperty('--cg-bg-fg', contrastColor(fBgColor.value)); }
	}
	function updateBorderColor() { setVar(fBorderColor, '--cg-border'); }
	function updateTitleColor()  { setVar(fTitleColor, '--cg-title'); }
	function updateTextColor()   { setVar(fTextColor, '--cg-fg'); }

	function updatePosition() {
		if (fPosition) { root.setAttribute('data-position', fPosition.value); }
	}

	function updateLayout() {
		if (!fLayout) { return; }
		root.setAttribute('data-layout', fLayout.value);
		// Box alignment only applies to the corner-box layout — hide the row
		// otherwise (this replaces the old inline <script> in the settings form).
		if (boxAlignRow) {
			boxAlignRow.style.display = fLayout.value === 'box' ? '' : 'none';
		}
	}

	function updateBoxAlign() {
		if (fBoxAlign) { root.setAttribute('data-box-align', fBoxAlign.value); }
	}

	function updateButtons() {
		if (fDecline && declineBtn) { declineBtn.hidden = !fDecline.checked; }
		if (fPrefs && prefsBtn)     { prefsBtn.hidden   = !fPrefs.checked; }
	}

	function updateLinks() {
		if (!linksEl) { return; }
		var items = [
			{ url: fPrivacy ? fPrivacy.value.trim() : '', label: labels.privacy },
			{ url: fCookie ? fCookie.value.trim() : '',   label: labels.cookie },
			{ url: fTerms ? fTerms.value.trim() : '',     label: labels.terms }
		].filter(function (i) { return i.url !== ''; });

		linksEl.textContent = ''; // clear
		if (items.length === 0) {
			linksEl.hidden = true;
			return;
		}
		linksEl.hidden = false;
		items.forEach(function (item, idx) {
			if (idx > 0) {
				var sep = document.createElement('span');
				sep.className = 'cg-links__sep';
				sep.setAttribute('aria-hidden', 'true');
				sep.textContent = '·';
				linksEl.appendChild(sep);
			}
			var a = document.createElement('a');
			a.href = item.url;         // preview only — not navigated
			a.textContent = item.label;
			a.setAttribute('tabindex', '-1');
			linksEl.appendChild(a);
		});
	}

	// --- Typography & shape. fontStack() mirrors consentinel_font_stack() in PHP
	// so the preview font matches what the live banner will use. ---
	function fontStack(key, custom) {
		switch (key) {
			case 'theme': return 'inherit';
			case 'sans':  return '"Helvetica Neue", Helvetica, Arial, sans-serif';
			case 'serif': return 'Georgia, "Times New Roman", Times, serif';
			case 'mono':  return 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';
			case 'custom':
				var clean = String(custom || '').replace(/[^A-Za-z0-9 ,\-'"]/g, '').trim();
				if (clean) { return clean.slice(0, 200); }
				/* falls through to system when empty */
			default:      return '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif';
		}
	}
	function px(input, fallback) { var n = parseInt(input && input.value, 10); return (isNaN(n) ? fallback : n) + 'px'; }

	function updateFont() {
		if (!fFont) { return; }
		if (fFontCustom) { fFontCustom.hidden = fFont.value !== 'custom'; }
		root.style.setProperty('--cg-font', fontStack(fFont.value, fFontCustom ? fFontCustom.value : ''));
	}
	function updateFontSize()  { if (fFontSize)  { root.style.setProperty('--cg-font-size',  px(fFontSize, 14)); } }
	function updateTitleSize() { if (fTitleSize) { root.style.setProperty('--cg-title-size', px(fTitleSize, 19)); } }
	function updateRadius()    { if (fRadius)    { root.style.setProperty('--cg-radius',     px(fRadius, 12)); } }
	function updateBtnRadius() { if (fBtnRadius) { root.style.setProperty('--cg-btn-radius', px(fBtnRadius, 8)); } }
	function updateBtnCase()   { if (fBtnCase)   { root.style.setProperty('--cg-btn-transform', fBtnCase.value === 'uppercase' ? 'uppercase' : 'none'); } }

	// Bind: 'input' for text/color (live keystrokes), 'change' for selects/checkboxes.
	function bind(el, evt, fn) {
		if (el) { el.addEventListener(evt, fn); }
	}

	bind(fTitle, 'input', updateTitle);
	bind(fMessage, 'input', updateMessage);
	bind(fAccent, 'input', updateAccent);
	bind(fBgColor, 'input', updateBgColor);
	bind(fBorderColor, 'input', updateBorderColor);
	bind(fTitleColor, 'input', updateTitleColor);
	bind(fTextColor, 'input', updateTextColor);
	bind(fPosition, 'change', updatePosition);
	bind(fLayout, 'change', updateLayout);
	bind(fBoxAlign, 'change', updateBoxAlign);
	bind(fDecline, 'change', updateButtons);
	bind(fPrefs, 'change', updateButtons);
	[fPrivacy, fCookie, fTerms].forEach(function (el) { bind(el, 'input', updateLinks); });
	bind(fFont, 'change', updateFont);
	bind(fFontCustom, 'input', updateFont);
	bind(fFontSize, 'input', updateFontSize);
	bind(fTitleSize, 'input', updateTitleSize);
	bind(fRadius, 'input', updateRadius);
	bind(fBtnRadius, 'input', updateBtnRadius);
	bind(fBtnCase, 'change', updateBtnCase);

	// Sync once on load so the preview matches saved settings immediately.
	updateLayout();
	updateFont();
})();
