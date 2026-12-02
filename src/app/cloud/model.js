/**
 * Pure helpers for the Cloud screen. Every sentence about the connection is
 * composed in PHP (Admin_View::cloud()); these only decide what to lay out.
 */

const NOTICE_TONES = [ 'info', 'success', 'warning', 'danger' ];

/**
 * Whether a value is a usable Admin_View::cloud() payload.
 *
 * @param {unknown} cloud Candidate payload.
 * @return {boolean} True when it carries a message with text.
 */
export function isCloud( cloud ) {
	return (
		!! cloud &&
		'object' === typeof cloud &&
		!! cloud.message &&
		'string' === typeof cloud.message.text
	);
}

/**
 * Maps the server's message tone onto the kit's Notice tones. The server says
 * `neutral` for "not connected"; the kit's word for it is `info`. Unknown
 * tones fall back to `info` rather than inventing a claim.
 *
 * @param {string} tone Tone from the server.
 * @return {string} A kit Notice tone.
 */
export function noticeTone( tone ) {
	if ( 'error' === tone ) {
		return 'danger';
	}
	return NOTICE_TONES.includes( tone ) ? tone : 'info';
}

/**
 * Maps a server toast tone onto the kit toast API method name.
 *
 * @param {string} tone Tone from the server.
 * @return {string} `success`, `error` or `info`.
 */
export function toastKind( tone ) {
	if ( 'error' === tone || 'danger' === tone ) {
		return 'error';
	}
	return 'success' === tone ? 'success' : 'info';
}

/**
 * Which controls a payload shows.
 *
 * @param {Object} cloud Admin_View::cloud() payload.
 * @return {{connect: boolean, check: boolean, sync: boolean, reconnect: boolean, disconnect: ''|'secondary'|'danger'}} The control matrix.
 */
export function controlsFor( cloud ) {
	if ( ! cloud || ! cloud.bridged ) {
		return {
			connect: true,
			check: false,
			sync: false,
			reconnect: false,
			disconnect: '',
		};
	}
	return {
		connect: false,
		check: true,
		sync: true,
		reconnect: !! cloud.reconnect,
		disconnect: cloud.promoteDisconnect ? 'secondary' : 'danger',
	};
}

/**
 * Admits only absolute http(s) URLs for the message link; anything else
 * (javascript:, relative, empty, non-string) returns '' so the label renders
 * as plain text instead of a link.
 *
 * @param {unknown} url Candidate URL from the server.
 * @return {string} The URL, or '' when it is not safe to link.
 */
export function safeLinkUrl( url ) {
	if ( 'string' !== typeof url ) {
		return '';
	}
	try {
		const parsed = new URL( url );
		return 'https:' === parsed.protocol || 'http:' === parsed.protocol
			? url
			: '';
	} catch {
		return '';
	}
}
