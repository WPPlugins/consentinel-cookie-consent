import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/**
 * Admin routes (Admin_Rest). The namespace is Consent::REST_NAMESPACE, the
 * bridge's wire contract with Cloud; only the /admin/ routes are called here.
 */
const NS = '/consentinel/v1/admin';

const get = ( path, query ) =>
	apiFetch( { path: addQueryArgs( NS + path, query ) } );
const post = ( path, data ) =>
	apiFetch( { path: NS + path, method: 'POST', data } );

export const api = {
	state: () => get( '/state' ),
	saveSettings: ( settings ) => post( '/settings', { settings } ),
	scan: () => get( '/scan' ),
	// An omitted page list must stay omitted: The route keeps the stored
	// selection when `scan_urls` is absent, and clears it when it is [].
	runScan: ( mode, scanUrls ) =>
		post(
			'/scan',
			undefined === scanUrls ? { mode } : { mode, scan_urls: scanUrls }
		),
	savePages: ( scanUrls ) => post( '/scan/pages', { scan_urls: scanUrls } ),
	// Same rule: An absent map keeps the stored one, so send only what changed.
	saveTrackers: ( overrides, modes ) => {
		const data = {};
		if ( undefined !== overrides ) {
			data.tracker_overrides = overrides;
		}
		if ( undefined !== modes ) {
			data.tracker_modes = modes;
		}
		return post( '/trackers', data );
	},
	log: ( page, perPage ) =>
		get(
			'/log',
			undefined === perPage ? { page } : { page, per_page: perPage }
		),
	clearLog: () => apiFetch( { path: NS + '/log', method: 'DELETE' } ),
	saveUninstall: ( deleteData ) =>
		post( '/uninstall', { delete_data: !! deleteData } ),
	/** @param {'sync'|'refresh'|'disconnect'|'dismiss-stale'} action */
	cloud: ( action ) => post( `/cloud/${ action }` ),
	// The Cloud screen's own status check: The one read that may ask Cloud
	// (the server keeps a 2-minute cache). Every other read uses the cache.
	cloudStatus: () => get( '/cloud' ),
	preview: ( settings ) => post( '/preview', { settings } ),
};

/**
 * Human message from an apiFetch error.
 * @param {Error|string} error
 */
export function errorMessage( error ) {
	if ( error && error.message ) {
		return error.message;
	}
	return String( error || 'Unknown error' );
}
