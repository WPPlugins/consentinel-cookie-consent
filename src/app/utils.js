import { __ } from '@wordpress/i18n';

/** Data the PHP side prints before the app loads (Admin::app_config()). */
export const boot = window.consentinelAdmin || { bootstrap: {} };

/** Every screen besides the Overview, which is the empty view. */
export const VIEWS = [ 'settings', 'scan', 'log', 'cloud' ];

/**
 * One-time query args that must not survive the first paint: The redirect
 * flags behind the config's `toast` (a bridge action's result, or a form
 * from a page opened before the update), the legacy `tab=` (read once, then
 * rewritten as `view=`), and the notice dismiss links' own args
 * (Consent_Health and Asset_Version dismiss by a nonce'd GET to this page).
 * Left in the URL, a reload would show the toast again, or replay a dismiss
 * whose nonce has since expired and land on WordPress's "link has expired".
 */
const FLAGS = [
	'consentinel_bridge',
	'consentinel_sync',
	'consentinel_stale_form',
	'tab',
	'consentinel_dismiss_consent_health',
	'consentinel_dismiss_asset_version',
	'_wpnonce',
];

/**
 * The app state after a fresh `GET /admin/state` (Admin_Rest::state_data()):
 * Every key the server returned replaces the app's copy (`settings`,
 * `options`, `bridge`, `notices`, `overview`, `cloud`, and any key added
 * later), and a key it did not return, or returned as null, keeps the copy
 * the app already holds.
 *
 * Every key, `bridge` included, on purpose. The Settings screen chooses the
 * Cloud-managed view from `state.bridge.locked`, so a refresh that skipped
 * `bridge` would keep showing the managed view on a site that was just
 * disconnected, and its two-switch save would land on an unlocked site.
 *
 * @param {Object} current The app state.
 * @param {Object} fresh   What `GET /admin/state` returned.
 * @return {Object} The next app state (a new object; neither input is changed).
 */
export function mergeState( current, fresh ) {
	const next = { ...( current || {} ) };
	if ( ! fresh || 'object' !== typeof fresh || Array.isArray( fresh ) ) {
		return next;
	}
	Object.keys( fresh ).forEach( ( key ) => {
		if ( undefined !== fresh[ key ] && null !== fresh[ key ] ) {
			next[ key ] = fresh[ key ];
		}
	} );
	return next;
}

export function clone( value ) {
	return JSON.parse( JSON.stringify( value ) );
}

export function isEqual( a, b ) {
	return JSON.stringify( a ) === JSON.stringify( b );
}

/**
 * "3 minutes ago" style text for a Unix timestamp.
 * @param {number} unix
 */
export function timeAgo( unix ) {
	if ( ! unix ) {
		return '—';
	}
	const seconds = Math.round( unix - Date.now() / 1000 );
	const units = [
		[ 'year', 31536000 ],
		[ 'month', 2592000 ],
		[ 'week', 604800 ],
		[ 'day', 86400 ],
		[ 'hour', 3600 ],
		[ 'minute', 60 ],
	];
	const rtf = new Intl.RelativeTimeFormat( undefined, { numeric: 'auto' } );
	for ( const [ unit, size ] of units ) {
		if ( Math.abs( seconds ) >= size ) {
			return rtf.format( Math.round( seconds / size ), unit );
		}
	}
	return __( 'just now', 'consentinel-cookie-consent' );
}

export function dateTime( unix ) {
	if ( ! unix ) {
		return '';
	}
	return new Date( unix * 1000 ).toLocaleString( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} );
}

/**
 * The screen named by the admin page URL. `view=` wins; the legacy `tab=`
 * (bookmarks, Site Health, notices, bridge redirects) maps to the view of the
 * same name. Anything else is the Overview.
 */
export function readRoute() {
	const params = new URLSearchParams( window.location.search );
	const view = params.get( 'view' ) || params.get( 'tab' ) || '';
	return { view: VIEWS.includes( view ) ? view : '' };
}

export function writeRoute( route, replace = false ) {
	const url = new URL( window.location.href );
	if ( route.view ) {
		url.searchParams.set( 'view', route.view );
	} else {
		url.searchParams.delete( 'view' );
	}
	FLAGS.forEach( ( key ) => url.searchParams.delete( key ) );
	// A log page belongs to the Log screen's own entry (writeLogPage()), not
	// to whichever screen comes next.
	url.searchParams.delete( 'lpage' );
	window.history[ replace ? 'replaceState' : 'pushState' ](
		route,
		'',
		url.toString()
	);
}

/**
 * A notice's `get` link with the screen it was used on, so a dismiss lands
 * back there instead of on the Overview. The server builds these links on the
 * bare Consentinel URL (Admin_Notices::collect(), which also answers REST
 * requests and so cannot know the screen). Only links to this admin page that
 * name no screen are touched; a link that names one ("Open the Cloud screen")
 * keeps it, and anything else, and every link on the Overview, is left as is.
 *
 * @param {string} url  The action URL.
 * @param {string} view The current screen ('' for the Overview).
 * @return {string} The URL to follow.
 */
export function withView( url, view ) {
	if ( ! view ) {
		return url;
	}
	let parsed;
	try {
		parsed = new URL( url, window.location.href );
	} catch {
		return url;
	}
	if (
		! parsed.pathname.endsWith( '/admin.php' ) ||
		'consentinel' !== parsed.searchParams.get( 'page' ) ||
		parsed.searchParams.has( 'view' ) ||
		parsed.searchParams.has( 'tab' )
	) {
		return url; // Not this page, or a link that already names its screen.
	}
	parsed.searchParams.set( 'view', view );
	return parsed.toString();
}

/**
 * A notice's `post` form fields plus `_wp_http_referer`, which
 * wp_get_referer() reads, so its admin-post handler redirects back to this
 * screen. Without it the return depends on the browser sending a Referer
 * header, and a strict referrer policy lands the admin on the Dashboard. A
 * referer the server already set is kept.
 *
 * @param {Object} fields  The action's hidden fields.
 * @param {string} pageUrl The Consentinel admin URL (`boot.pageUrl`).
 * @param {string} view    The current screen ('' for the Overview).
 * @return {Object} The fields to post.
 */
export function returnFields( fields, pageUrl, view ) {
	if ( fields && fields._wp_http_referer ) {
		return { ...fields };
	}
	const back = new URL( pageUrl, window.location.href );
	if ( view ) {
		back.searchParams.set( 'view', view );
	}
	return { ...( fields || {} ), _wp_http_referer: back.toString() };
}

/**
 * Bring a part of the screen into view and move keyboard focus to it, for a
 * link that names a place on another screen (an Overview card's button).
 * Focus follows so a keyboard or screen-reader user lands there too; the
 * target gets tabindex -1 so it can take focus without joining the Tab order.
 *
 * @param {string} id The element id.
 * @return {boolean} False when there is no such element (nothing happens).
 */
export function scrollToAnchor( id ) {
	const target = id ? document.getElementById( id ) : null;
	if ( ! target ) {
		return false;
	}
	if ( ! target.hasAttribute( 'tabindex' ) ) {
		target.setAttribute( 'tabindex', '-1' );
	}
	target.scrollIntoView( { block: 'start' } );
	target.focus( { preventScroll: true } );
	return true;
}

/**
 * Keep the consent log's page in the URL as `lpage` (the legacy argument), so
 * a reload, a bookmark or Back to the Log reopens that page. It replaces the
 * current entry: Paging is not navigation, so Back leaves the Log instead of
 * stepping back through pages.
 *
 * @param {number} page The page now on screen.
 */
export function writeLogPage( page ) {
	const url = new URL( window.location.href );
	if ( page > 1 ) {
		url.searchParams.set( 'lpage', String( page ) );
	} else {
		url.searchParams.delete( 'lpage' );
	}
	window.history.replaceState( window.history.state, '', url.toString() );
}

/**
 * Drop the one-time flags (and a legacy `tab=`, kept as `view=`) without a new
 * history entry, so neither a reload nor Back repeats the redirect's toast.
 */
export function stripFlags() {
	const url = new URL( window.location.href );
	if ( ! FLAGS.some( ( key ) => url.searchParams.has( key ) ) ) {
		return;
	}
	const route = readRoute();
	FLAGS.forEach( ( key ) => url.searchParams.delete( key ) );
	if ( route.view ) {
		url.searchParams.set( 'view', route.view );
	}
	window.history.replaceState( window.history.state, '', url.toString() );
}
