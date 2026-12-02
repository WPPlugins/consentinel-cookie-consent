/**
 * Pure helpers behind the Log screen. No React, no DOM globals and no
 * imports, so every rule is unit-tested on its own
 * (src/app/__tests__/log-model.test.js).
 */

/** Rows per page: the legacy table's own page size. */
export const PER_PAGE = 50;

/**
 * One GPC value as the legacy table showed it: `1`, `0`, or a dash for NULL.
 * A NULL means "not reported" (or a row from before 0.2.81) and must never
 * read as "no", so it is never coerced through truthiness.
 *
 * @param {boolean|number|string|null|undefined} value `gpc` / `gpc_signal`.
 * @return {string} '1', '0' or '–'.
 */
export function gpcCell( value ) {
	if ( null === value || undefined === value ) {
		return '–';
	}
	return Number( value ) ? '1' : '0';
}

/**
 * The GPC column: the header value, then the browser signal, "header / signal".
 *
 * @param {Object} row A log row.
 * @return {string} E.g. '1 / –'.
 */
export function gpcPair( row ) {
	return gpcCell( row.gpc ) + ' / ' + gpcCell( row.gpc_signal );
}

/**
 * The Choices column: each category with its state as text ("✓ analytics ·
 * ✗ marketing"), in stored order, so it never relies on color alone.
 *
 * @param {Object|null|undefined} choices `{ category: boolean }`.
 * @return {string} The joined text; '' when there are none.
 */
export function choicesText( choices ) {
	if ( ! choices || 'object' !== typeof choices ) {
		return '';
	}
	return Object.entries( choices )
		.map( ( [ category, on ] ) => ( on ? '✓ ' : '✗ ' ) + category )
		.join( ' · ' );
}

/**
 * The Choices column as parts, so the table can color each mark (a green
 * check, a red cross) while keeping the same text as choicesText(): Each
 * state is read the same way, so the color can never disagree with the mark.
 *
 * @param {Object|null|undefined} choices `{ category: boolean }`.
 * @return {Array<{category:string, on:boolean}>} In stored order; [] when there are none.
 */
export function choiceParts( choices ) {
	if ( ! choices || 'object' !== typeof choices ) {
		return [];
	}
	return Object.entries( choices ).map( ( [ category, on ] ) => ( {
		category,
		on: !! on,
	} ) );
}

/**
 * The IP hash column: its first eight characters and an ellipsis.
 *
 * @param {string} hash Stored hash.
 * @return {string} Shortened hash.
 */
export function shortHash( hash ) {
	return String( hash || '' ).slice( 0, 8 ) + '…';
}

/**
 * How many pages the log has; at least one, so "Page 1 of 1" is never 0.
 *
 * @param {number} total   Total records.
 * @param {number} perPage Page size.
 * @return {number} Page count.
 */
export function pageCount( total, perPage = PER_PAGE ) {
	const size = perPage > 0 ? perPage : PER_PAGE;
	return Math.max( 1, Math.ceil( ( Number( total ) || 0 ) / size ) );
}

/**
 * A page number held inside 1..pageCount.
 *
 * @param {number} page    Wanted page.
 * @param {number} total   Total records.
 * @param {number} perPage Page size.
 * @return {number} A valid page.
 */
export function clampPage( page, total, perPage = PER_PAGE ) {
	const last = pageCount( total, perPage );
	return Math.min( last, Math.max( 1, Math.floor( Number( page ) ) || 1 ) );
}

/**
 * The log page an admin URL names. `lpage` is the legacy table's own argument,
 * so a bookmark or an old link opens the page it pointed at. Anything that is
 * not a whole number above zero is page 1. It is not held to the last page
 * here, because the total is not known yet: The first load clamps it.
 *
 * @param {string} search `window.location.search`.
 * @return {number} A page of 1 or more.
 */
export function pageFromSearch( search ) {
	const match = /[?&]lpage=([^&#]*)/.exec( String( search || '' ) );
	const value = match ? match[ 1 ] : '';
	return /^[1-9]\d*$/.test( value ) ? Number( value ) : 1;
}

/**
 * The page a "Go to page" entry asks for: A whole number, held inside
 * 1..pages, or null when the text is not a whole number (nothing loads).
 *
 * @param {string} text  What was typed.
 * @param {number} pages The page count.
 * @return {number|null} The page to load, or null.
 */
export function parsePageInput( text, pages ) {
	const value = String( text ?? '' ).trim();
	if ( ! /^\d+$/.test( value ) ) {
		return null;
	}
	return Math.min( Math.max( 1, Number( value ) ), Math.max( 1, pages ) );
}

/**
 * Whether a response is a log page this screen can render.
 *
 * @param {unknown} payload `GET /admin/log` body.
 * @return {boolean} True when rows and meta are usable.
 */
export function isLogPayload( payload ) {
	return (
		!! payload &&
		Array.isArray( payload.rows ) &&
		Number.isFinite( payload.total ) &&
		isLogMeta( payload.meta )
	);
}

/**
 * Whether `meta` carries what the cards render from.
 *
 * @param {unknown} meta `Admin_View::log_meta()`.
 * @return {boolean} True when usable.
 */
export function isLogMeta( meta ) {
	return (
		!! meta &&
		'string' === typeof meta.summary &&
		'string' === typeof meta.table &&
		'boolean' === typeof meta.uninstallArmed
	);
}

/**
 * What the table and pager show. The page LABEL is always the page whose rows
 * are on screen (`data.page`), never the one being requested: While page 2
 * loads, page 1's rows stay up under "Page 1 of N" and the table is busy; if
 * page 2 fails, they stay up, still labeled page 1, with the error beside them.
 *
 * @param {{page:number}}                                   data    The page on screen.
 * @param {{page:number, status:'idle'|'loading'|'failed'}} request The latest fetch.
 * @return {{page:number, busy:boolean, failed:boolean}} View state.
 */
export function pageView( data, request ) {
	return {
		page: data.page,
		busy: 'loading' === request.status,
		failed: 'failed' === request.status,
	};
}
