/**
 * Pure helpers behind the Scan screen. No React, no DOM globals and no
 * imports, so every rule here is unit-tested on its own
 * (src/app/__tests__/scan-model.test.js).
 *
 * The screen never words a finding: Every sentence about what the scanner
 * found is composed in PHP (Admin_View::scan()). These helpers only shape the
 * two things the operator edits, the page selection and the tracker table.
 */

/** Category slugs that have a `.cn-category--<slug>` chip style. */
export const CATEGORY_SLUGS = [
	'necessary',
	'functional',
	'analytics',
	'marketing',
	'social',
];

/** Verdict slugs that have a `.cn-scan-verdict--<slug>` color. */
export const VERDICT_SLUGS = [
	'exposed',
	'functional_tracking',
	'passive_only',
	'protected',
	'clean',
];

/**
 * A { value: label } map from the payload as select options, in its order.
 *
 * @param {Object} map `categories` or `modes` from the payload.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function optionList( map ) {
	return Object.keys( map || {} ).map( ( value ) => ( {
		value,
		label: String( map[ value ] ),
	} ) );
}

/**
 * The page selection as the form shows it: The stored URLs that are in the
 * discovered list, in the discovered list's order. A stored URL that is no
 * longer discovered (an unpublished page) has no checkbox, so it is not part
 * of the editable selection, exactly as the form posted it before.
 *
 * @param {Array<{url: string}>} discovered `pages.discovered`.
 * @param {string[]}             selected   `pages.selected`.
 * @return {string[]} Selected URLs, discovered order.
 */
export function selectionFrom( discovered, selected ) {
	const chosen = new Set( selected || [] );
	return ( discovered || [] )
		.map( ( page ) => page.url )
		.filter( ( url ) => chosen.has( url ) );
}

/**
 * Tick or untick one page.
 *
 * @param {Array<{url: string}>} discovered `pages.discovered`.
 * @param {string[]}             current    Current selection.
 * @param {string}               url        The page toggled.
 * @param {boolean}              on         New state.
 * @return {string[]} New selection, discovered order.
 */
export function toggleSelection( discovered, current, url, on ) {
	const chosen = new Set( current );
	if ( on ) {
		chosen.add( url );
	} else {
		chosen.delete( url );
	}
	return selectionFrom( discovered, [ ...chosen ] );
}

/**
 * Whether two selections hold the same pages, whatever their order.
 *
 * @param {string[]} a One selection.
 * @param {string[]} b Another.
 * @return {boolean} True when equal as sets.
 */
export function sameSelection( a, b ) {
	if ( a.length !== b.length ) {
		return false;
	}
	const other = new Set( b );
	return a.every( ( url ) => other.has( url ) );
}

/**
 * The editable table state from the payload's rows: One category and one
 * mode per tracker. A Cloud-managed value (`categoryManaged` / `modeManaged`
 * set) has no control, so it is not part of the editable state.
 *
 * @param {Array<Object>} rows `rows` from the payload.
 * @return {{overrides: Object, modes: Object}} Table state.
 */
export function tableFrom( rows ) {
	const overrides = {};
	const modes = {};
	( rows || [] ).forEach( ( row ) => {
		if ( ! row.categoryManaged ) {
			overrides[ row.id ] = row.category;
		}
		if ( ! row.modeManaged ) {
			modes[ row.id ] = row.mode;
		}
	} );
	return { overrides, modes };
}

/**
 * Change one tracker's category or mode.
 *
 * @param {{overrides: Object, modes: Object}} table Table state.
 * @param {'overrides'|'modes'}                kind  Which map.
 * @param {string}                             id    Tracker id.
 * @param {string}                             value New value.
 * @return {{overrides: Object, modes: Object}} New table state.
 */
export function withTracker( table, kind, id, value ) {
	return { ...table, [ kind ]: { ...table[ kind ], [ id ]: value } };
}

/**
 * The two maps POST /admin/trackers receives. BOTH are sent every time, from
 * the whole table: The server assigns both maps, so sending one alone would
 * be a different statement than the table shows.
 *
 * @param {{overrides: Object, modes: Object}} table Table state.
 * @return {{overrides: Object, modes: Object}} Fresh copies of the maps.
 */
export function trackerMaps( table ) {
	return { overrides: { ...table.overrides }, modes: { ...table.modes } };
}

/**
 * @param {Object} a A flat map.
 * @param {Object} b Another.
 * @return {boolean} Same keys, same values.
 */
function sameMap( a, b ) {
	const keys = Object.keys( a );
	return (
		keys.length === Object.keys( b ).length &&
		keys.every(
			( key ) =>
				Object.prototype.hasOwnProperty.call( b, key ) &&
				a[ key ] === b[ key ]
		)
	);
}

/**
 * Whether the table differs from what was last saved or loaded.
 *
 * @param {{overrides: Object, modes: Object}} table Current.
 * @param {{overrides: Object, modes: Object}} saved Last saved.
 * @return {boolean} True when there is something to save.
 */
export function tableDirty( table, saved ) {
	return (
		! sameMap( table.overrides, saved.overrides ) ||
		! sameMap( table.modes, saved.modes )
	);
}

/**
 * The screen is dirty when either edit is: One flag goes to App.
 *
 * @param {...boolean} flags Each independent dirty state.
 * @return {boolean} True when any is set.
 */
export function combineDirty( ...flags ) {
	return flags.some( Boolean );
}

/**
 * Whether the Status column shows. The column is the live-check result, which
 * a bridged site does not have: The server sends `status: null` on every row.
 *
 * @param {Array<Object>} rows `rows` from the payload.
 * @return {boolean} True when any row carries a status.
 */
export function hasStatusColumn( rows ) {
	return ( rows || [] ).some( ( row ) => !! row.status );
}

/**
 * Split a managed-value variant ('cat-analytics', 'mode-until') into its kind
 * and slug. The slug only gets a color class when it is a known category.
 *
 * @param {string} variant `variant` from `categoryManaged` / `modeManaged`.
 * @return {{kind: string, slug: string, category: string}} category is '' unless it is a known category slug.
 */
export function managedParts( variant ) {
	const text = String( variant || '' );
	const at = text.indexOf( '-' );
	const kind = at < 0 ? text : text.slice( 0, at );
	const slug = at < 0 ? '' : text.slice( at + 1 );
	return {
		kind,
		slug,
		category: 'cat' === kind && CATEGORY_SLUGS.includes( slug ) ? slug : '',
	};
}

/**
 * @param {string} verdict Cloud's stored verdict.
 * @return {string} The verdict when it has a color, else ''.
 */
export function verdictSlug( verdict ) {
	return VERDICT_SLUGS.includes( verdict ) ? verdict : '';
}

/**
 * The path of a page URL, for the list. Falls back to the URL itself.
 *
 * @param {string} url Page URL.
 * @return {string} Path.
 */
export function pathOf( url ) {
	try {
		return new URL( url ).pathname || url;
	} catch {
		return url;
	}
}

/**
 * Whether a payload has the shape the screen renders. A 2xx without it
 * confirmed nothing, so the screen keeps what it had.
 *
 * @param {Object|null|undefined} payload A scan payload.
 * @return {boolean} True when usable.
 */
export function isScanPayload( payload ) {
	return (
		!! payload &&
		'object' === typeof payload &&
		Array.isArray( payload.rows ) &&
		!! payload.pages &&
		Array.isArray( payload.pages.discovered ) &&
		Array.isArray( payload.pages.selected )
	);
}

/**
 * What a finished scan actually did, for its completion toast. The server
 * answers with the scan payload, whose `locked` is the same predicate that
 * decides whether the source scan chains a live check
 * (Scanner::should_run_live_check(), Bridge::frontend_locked()): Bridged and
 * published, "Scan source files" runs the source scan ONLY, so a toast that
 * named a live check would claim a check that never ran. "Re-verify only"
 * (`live`) forces a live check in either state.
 *
 * @param {'full'|'live'} mode   The mode that was run.
 * @param {boolean}       locked The payload's `locked`.
 * @return {'source'|'sourceAndLive'|'live'} Which completion message is true.
 */
export function scanOutcome( mode, locked ) {
	if ( 'live' === mode ) {
		return 'live';
	}
	return locked ? 'source' : 'sourceAndLive';
}

/**
 * Splits a composed line such as "Last Source Scan: 6 days ago. …" into its
 * label and the rest, so the label can be set in bold. The words are the
 * server's, unchanged. A line without a short label before its first colon
 * (a sentence, or a translation that uses another mark) comes back whole.
 *
 * @param {string} line A sentence composed in PHP.
 * @return {{label: string, rest: string}} `label` includes the colon; empty when there is none.
 */
export function splitLabel( line ) {
	const text = String( line );
	const at = text.indexOf( ':' );
	if ( at < 1 || at > 40 || ! /\s/.test( text.charAt( at + 1 ) ) ) {
		return { label: '', rest: text };
	}
	return { label: text.slice( 0, at + 1 ), rest: text.slice( at + 1 ) };
}

/** How many pages the Status column lists before "+N more". */
export const PAGES_SHOWN = 3;

/**
 * Splits the pages a tracker loaded on into the ones the Status column lists
 * and the ones behind "+N more". A list only one longer than the limit shows
 * whole: "+1 more" would take as much room as the page it hides.
 *
 * @param {string[]} pages Page labels, in the server's order.
 * @param {number}   limit Pages to list before the toggle.
 * @return {{shown: string[], hidden: string[]}} The two parts, in order.
 */
export function pagePreview( pages, limit = PAGES_SHOWN ) {
	const list = Array.isArray( pages ) ? pages : [];
	if ( list.length <= limit + 1 ) {
		return { shown: list, hidden: [] };
	}
	return { shown: list.slice( 0, limit ), hidden: list.slice( limit ) };
}

/**
 * One "Found In" entry, split so its label can be set in bold: "Plugins:"
 * before a list, or the whole entry when it names one place ("Active theme",
 * "Must-use plugins"). The words are the server's, unchanged.
 *
 * @param {string} entry An entry from a row's `foundIn`.
 * @return {{label: string, rest: string}} `label` is never empty for a non-empty entry.
 */
export function foundInParts( entry ) {
	const split = splitLabel( entry );
	return split.label ? split : { label: String( entry ), rest: '' };
}
