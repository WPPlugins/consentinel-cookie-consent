/**
 * Pure helpers behind the Settings screen. No React, no DOM globals and no
 * imports, so every rule here is unit-tested on its own
 * (src/app/__tests__/settings-model.test.js).
 */

/** How long the preview waits after the last edit before it asks again. */
export const PREVIEW_DEBOUNCE_MS = 300;

/**
 * Attributes the preview iframe carries, in one place so a test pins them.
 *
 * `sandbox` is an EMPTY string on purpose: No token at all, so the preview
 * document runs no script, has an opaque origin (no cookie, no storage), and
 * cannot navigate the admin page or open a window. A hostile banner message
 * therefore cannot record a consent event or set `consentinel_v1`. Adding any
 * token, `allow-scripts` above all, breaks that guarantee.
 */
export const PREVIEW_FRAME = {
	sandbox: '',
	'aria-hidden': 'true',
	tabIndex: -1,
};

/**
 * The two switches a bridged site still controls: The app's copy of
 * Bridge::LOCAL_TOGGLES, which the server also sends as `state.bridge.editable`
 * (lockedPayload() sends only keys on both lists). dev/tests/test-admin-service.php
 * checks this copy against the PHP constant.
 */
export const LOCKED_EDITABLE = [ 'auto_block', 'output_buffer_gating' ];

/**
 * The compliance mode actually in force for a stored value, mirroring
 * Settings::compliance_mode(): Only 'optout' is opt-out. Everything else,
 * including the deprecated 'auto', is the opt-in, CIPA-safe posture.
 *
 * @param {string} mode Stored or draft `mode`.
 * @return {'optin'|'optout'} The mode in force.
 */
export function complianceMode( mode ) {
	return 'optout' === mode ? 'optout' : 'optin';
}

/**
 * Whether the CIPA exposure warning applies. Same condition the PHP tab used
 * (`Settings::compliance_mode() !== 'optin'`), applied to the draft.
 *
 * @param {string} mode Draft `mode`.
 * @return {boolean} True when the warning shows.
 */
export function showsCipaWarning( mode ) {
	return 'optin' !== complianceMode( mode );
}

/**
 * The compliance-mode options, in the PHP tab's order: Opt-in, then the
 * deprecated Auto ONLY for a site that stores it (or whose draft still holds
 * it), then Opt-out. Auto is never offered to a site that does not have it,
 * and never silently dropped from one that does: With the option gone the
 * control would show another value than the one stored.
 *
 * @param {Object} labels       `state.options.modes` (Admin_View::mode_labels()).
 * @param {Object} values
 * @param {string} values.saved Stored `mode`.
 * @param {string} values.draft Draft `mode`.
 * @return {Array<{value: string, label: string}>} Select options.
 */
export function modeOptions( labels, { saved, draft } ) {
	const all = labels || {};
	const order = [ 'optin' ];
	if ( 'auto' === saved || 'auto' === draft ) {
		order.push( 'auto' );
	}
	order.push( 'optout' );
	return order
		.filter( ( value ) => 'string' === typeof all[ value ] )
		.map( ( value ) => ( { value, label: all[ value ] } ) );
}

/**
 * Deep equality that ignores object key order. A JSON comparison would call a
 * draft "changed" when only the order of keys differs from what PHP sent.
 *
 * @param {unknown} a
 * @param {unknown} b
 * @return {boolean} True when both hold the same values.
 */
export function sameValue( a, b ) {
	if ( a === b ) {
		return true;
	}
	if (
		null === a ||
		null === b ||
		'object' !== typeof a ||
		'object' !== typeof b
	) {
		return false;
	}
	if ( Array.isArray( a ) !== Array.isArray( b ) ) {
		return false;
	}
	const keysA = Object.keys( a );
	const keysB = Object.keys( b );
	if ( keysA.length !== keysB.length ) {
		return false;
	}
	return keysA.every(
		( key ) =>
			Object.prototype.hasOwnProperty.call( b, key ) &&
			sameValue( a[ key ], b[ key ] )
	);
}

/**
 * Unsaved changes: The draft differs from what the server last stored.
 *
 * @param {Object} draft
 * @param {Object} saved
 * @return {boolean} True while there is something to save.
 */
export function isDirty( draft, saved ) {
	return ! sameValue( draft, saved );
}

/**
 * The draft to show once a save returns. If nothing was edited while the
 * request was in flight, the form takes the stored values (the server may have
 * normalized some, e.g. a clamped number or a cleaned URL), so it is clean. If
 * the operator kept typing, their newer edits stay and the form stays dirty.
 *
 * @param {Object} args
 * @param {Object} args.draft  The draft now.
 * @param {Object} args.sent   The draft as it was when the save was sent.
 * @param {Object} args.stored What the server stored, in the draft's shape.
 * @return {Object} The next draft.
 */
export function afterSave( { draft, sent, stored } ) {
	return sameValue( draft, sent ) ? stored : draft;
}

/**
 * The only keys a bridged site may write. Sending anything else is refused
 * whole (403 `consentinel_locked`), so the payload is built from this list,
 * never from the draft's keys.
 *
 * A key goes in only when the draft holds an actual boolean for it. An ABSENT
 * value is never sent as false: The server keeps the stored value of a switch
 * that is not sent, and turning `auto_block` off by omission would switch off
 * all blocking.
 *
 * @param {Object}   draft    Draft settings.
 * @param {string[]} editable `state.bridge.editable`.
 * @return {Object} Subset of `{ auto_block, output_buffer_gating }`, booleans.
 */
export function lockedPayload( draft, editable ) {
	const allowed = Array.isArray( editable ) ? editable : LOCKED_EDITABLE;
	const payload = {};
	LOCKED_EDITABLE.forEach( ( key ) => {
		if (
			allowed.includes( key ) &&
			draft &&
			'boolean' === typeof draft[ key ]
		) {
			payload[ key ] = draft[ key ];
		}
	} );
	return payload;
}

/**
 * Whether a value is a settings object: A plain object, not null, not an
 * array. A screen without one shows that it has nothing, rather than a form
 * of empty fields and switches that read as "off".
 *
 * @param {unknown} value
 * @return {boolean} True for a settings object.
 */
export function isSettingsObject( value ) {
	return (
		null !== value && 'object' === typeof value && ! Array.isArray( value )
	);
}

/**
 * The stored settings a save response carries, or null when it carries none.
 * A 2xx response without a `settings` object did not confirm what was stored,
 * so the screen treats it as a FAILED save (draft kept, still dirty) rather
 * than adopting an empty object as the saved state.
 *
 * @param {unknown} response `POST /admin/settings` response.
 * @return {Object|null} The settings, or null.
 */
export function savedSettings( response ) {
	return response && isSettingsObject( response.settings )
		? response.settings
		: null;
}

/**
 * Turn a category's default switch on or off. Strictly-necessary can never be
 * off, the same rule Admin_Service::sanitize_settings() applies on save.
 *
 * @param {Object}  draft
 * @param {string}  category
 * @param {boolean} on
 * @return {Object} The next draft.
 */
export function withCategory( draft, category, on ) {
	const state = { ...( ( draft && draft.category_state ) || {} ) };
	state[ category ] = on ? 'on' : 'off';
	state.necessary = 'on';
	return { ...draft, category_state: state };
}

/**
 * The value a number input reports, as the draft holds it: A number while the
 * field holds one, '' while it is empty (the form's own validation then asks
 * for a value before anything is sent).
 *
 * @param {string} raw `input.value`.
 * @return {number|string} The draft value.
 */
export function numberInput( raw ) {
	if ( '' === raw || null === raw || undefined === raw ) {
		return '';
	}
	const n = Number( raw );
	return Number.isFinite( n ) ? n : '';
}

/**
 * A stored color as `<input type="color">` can show it. The sanitizer accepts
 * three-digit hex, which the color input cannot display.
 *
 * @param {string} hex Stored color.
 * @return {string} `#rrggbb`.
 */
export function colorValue( hex ) {
	const raw = String( hex || '' ).trim();
	if ( /^#[0-9a-f]{6}$/i.test( raw ) ) {
		return raw.toLowerCase();
	}
	if ( /^#[0-9a-f]{3}$/i.test( raw ) ) {
		const [ r, g, b ] = raw.slice( 1 ).toLowerCase();
		return `#${ r }${ r }${ g }${ g }${ b }${ b }`;
	}
	return '#000000';
}

/**
 * Orders preview responses. Each request takes a number; a response is used
 * only if it is newer than the one on screen, so a slow older request can never
 * replace a newer preview.
 *
 * @return {{next: () => number, accept: (n: number) => boolean}} A sequencer.
 */
export function createSequencer() {
	let issued = 0;
	let shown = 0;
	return {
		next() {
			issued += 1;
			return issued;
		},
		accept( n ) {
			if ( n <= shown ) {
				return false;
			}
			shown = n;
			return true;
		},
	};
}

/**
 * The banner element of the preview markup, ready for the iframe (ruling R21).
 *
 * Admin::preview_html() returns the legacy `.cg-preview` frame, whose banner
 * root is `#cg-preview-root.cg-root`. The real banner.css scopes every rule
 * under `#consentinel-root`, so the root is renamed to that id (class, data-*
 * and style kept) and un-hidden, and ONLY that element goes into the iframe.
 * The frame's label and note are rendered by React around the iframe.
 *
 * @param {string}    html   `POST /admin/preview` → `html`.
 * @param {DOMParser} parser Parser (injected so tests can pass jsdom's).
 * @return {string} The root's outer HTML, or '' when the markup has none.
 */
export function previewRoot( html, parser ) {
	if ( ! html || 'string' !== typeof html || ! parser ) {
		return '';
	}
	const doc = parser.parseFromString( html, 'text/html' );
	const root =
		doc.querySelector( '.cg-preview__stage #cg-preview-root' ) ||
		doc.querySelector( '#cg-preview-root' );
	if ( ! root ) {
		return '';
	}
	root.id = 'consentinel-root';
	root.removeAttribute( 'hidden' );
	return root.outerHTML;
}

/**
 * Escape a value for a double-quoted HTML attribute.
 *
 * @param {string} value
 * @return {string} Escaped value.
 */
function attr( value ) {
	return String( value || '' )
		.replace( /&/g, '&amp;' )
		.replace( /"/g, '&quot;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );
}

/**
 * The directory a stylesheet URL lives in, with a trailing slash and no query
 * string: What a `<link>` to that file resolves its relative `url()`s against.
 *
 * @param {string} cssUrl Stylesheet URL.
 * @return {string} Directory URL.
 */
export function cssDirectory( cssUrl ) {
	const raw = String( cssUrl || '' );
	try {
		return new URL( './', raw ).href;
	} catch {
		const path = raw.split( /[?#]/ )[ 0 ];
		return path.slice( 0, path.lastIndexOf( '/' ) + 1 );
	}
}

/**
 * Stylesheet text that is safe inside a `<style>` element. Every `<` becomes
 * the CSS escape `\3c ` (same character in a CSS string, inert in a comment,
 * never valid CSS outside both), so the text can neither close the element
 * (`</style>`) nor carry a literal `<script`.
 *
 * @param {string} css Stylesheet text.
 * @return {string} Escaped text.
 */
export function inlineCss( css ) {
	return String( css || '' ).replace( /</g, '\\3c ' );
}

/**
 * The banner markup with any script tag turned into inert text. The PHP
 * builder never emits one and the iframe runs no script anyway; this keeps a
 * `<script` out of the document even if either of those ever changes.
 *
 * @param {string} body previewRoot() output.
 * @return {string} Markup.
 */
function inertBody( body ) {
	return String( body || '' ).replace( /<(\/?)(script)/gi, '&lt;$1$2' );
}

/**
 * The iframe's whole document: banner.css and the banner element, nothing
 * else. banner.css is applied only inside this document, never on the admin
 * page itself.
 *
 * The stylesheet is INLINED (ruling R22): A `<link>` from the iframe's opaque
 * origin was not applied in the browser this was checked in. `cssText` is the
 * file as fetched by the admin page, and the `<base>` points at its directory
 * so the relative `url()`s inside it resolve as they would from a `<link>`.
 * Without the text (the fetch failed) the document falls back to the link.
 *
 * @param {Object}      args
 * @param {string}      args.cssUrl  `window.consentinelAdmin.previewCssUrl`.
 * @param {string|null} args.cssText banner.css as text, or null.
 * @param {string}      args.body    previewRoot() output.
 * @return {string} The `srcdoc` document.
 */
export function previewDocument( { cssUrl, cssText, body } ) {
	const styles =
		'string' === typeof cssText
			? `<base href="${ attr( cssDirectory( cssUrl ) ) }">` +
				`<style>${ inlineCss( cssText ) }</style>`
			: `<link rel="stylesheet" href="${ attr( cssUrl ) }">`;
	return (
		'<!doctype html><html><head><meta charset="utf-8">' +
		styles +
		`</head><body>${ inertBody( body ) }</body></html>`
	);
}

/**
 * Make a translated PHP-era string safe for createInterpolateElement.
 *
 * Several labels were moved from PHP with their msgid unchanged, and those
 * msgids carry HTML entities (`&#8217;`, `&lt;script&gt;`) and a bare `<br>`.
 * In PHP the browser decoded the entities; createInterpolateElement renders
 * text as-is and only understands closed tags. So: `&lt;`/`&gt;` become the
 * `<lt/>`/`<gt/>` placeholders (mapped to literal angle brackets, never parsed
 * as markup), `<br>` becomes `<br/>`, and the remaining entities are decoded.
 * `&amp;` is decoded LAST, so `&amp;lt;` stays the text `&lt;`.
 *
 * @param {string} text Translated string.
 * @return {string} String for createInterpolateElement.
 */
export function prepareRich( text ) {
	const named = { quot: '"', apos: "'", nbsp: ' ' };
	return String( text || '' )
		.replace( /&lt;/g, '<lt/>' )
		.replace( /&gt;/g, '<gt/>' )
		.replace( /<br\s*\/?>/gi, '<br/>' )
		.replace( /&#x([0-9a-f]+);/gi, ( m, hex ) =>
			String.fromCodePoint( parseInt( hex, 16 ) )
		)
		.replace( /&#(\d+);/g, ( m, dec ) =>
			String.fromCodePoint( parseInt( dec, 10 ) )
		)
		.replace( /&(quot|apos|nbsp);/g, ( m, name ) => named[ name ] )
		.replace( /&amp;/g, '&' );
}
