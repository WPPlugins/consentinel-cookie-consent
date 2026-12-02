/**
 * The leave-page guard's one exception: An evidence download.
 *
 * A download is a real form post, so the browser fires `beforeunload` before
 * it knows the response is a file, and the page then stays. With an unsaved
 * change on screen the guard would ask "Leave site?" for a page that is not
 * being left. FormPost calls allowNextUnload() just before a download submits,
 * and the guard skips the one `beforeunload` that follows. The skip expires
 * quickly and is used up by the first unload, so a real departure afterwards
 * still asks.
 *
 * No imports and no DOM globals, so the rule is unit-tested on its own
 * (src/app/__tests__/unload.test.js).
 */

/** How long a download's skip lasts, in milliseconds. */
export const UNLOAD_SKIP_MS = 2000;

let skipUntil = 0;

/**
 * Let the next `beforeunload` pass without asking.
 *
 * @param {number} now The current time in milliseconds.
 */
export function allowNextUnload( now = Date.now() ) {
	skipUntil = now + UNLOAD_SKIP_MS;
}

/**
 * Whether leaving now should ask first.
 *
 * @param {boolean} dirty Whether a screen has unsaved changes.
 * @param {number}  now   The current time in milliseconds.
 * @return {boolean} True to ask.
 */
export function shouldWarnOnUnload( dirty, now = Date.now() ) {
	if ( ! dirty ) {
		return false;
	}
	if ( now <= skipUntil ) {
		skipUntil = 0;
		return false;
	}
	return true;
}
