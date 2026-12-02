/**
 * Maps the tone PHP puts on an Overview card (Admin_View::card()) onto the
 * kit's Badge tones. The kit has no `error`; its word for it is `danger`.
 * An unknown tone falls back to neutral rather than inventing a claim.
 */
const TONES = {
	success: 'success',
	warning: 'warning',
	error: 'danger',
	neutral: 'neutral',
};

/**
 * @param {string} tone Card tone from the server.
 * @return {string} A kit Badge tone.
 */
export function badgeTone( tone ) {
	return Object.prototype.hasOwnProperty.call( TONES, tone )
		? TONES[ tone ]
		: 'neutral';
}

/**
 * The icon beside each Overview card's heading, keyed by the card id
 * Admin_View::overview() sends. A card with an id not listed here gets no
 * icon rather than a borrowed one.
 */
const ICONS = {
	mode: 'shieldCheck',
	blocking: 'shieldSlash',
	banner: 'banner',
	cloud: 'bridge',
	scan: 'radar',
	consent30d: 'listCheck',
};

/**
 * @param {string} id Card id from the server.
 * @return {string|null} An icon name from the kit's set, or null.
 */
export function cardIcon( id ) {
	return Object.prototype.hasOwnProperty.call( ICONS, id )
		? ICONS[ id ]
		: null;
}
