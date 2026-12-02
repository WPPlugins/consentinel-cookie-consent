/**
 * Keyboard rule for a radio group (the WAI-ARIA radio pattern): Right and
 * Down move to the next option, Left and Up to the previous one, both
 * wrapping; Home and End go to the first and last. Any other key is left to
 * the browser, so Tab still leaves the group and Space still chooses.
 *
 * No imports and no DOM globals, so it is unit-tested on its own
 * (src/app/__tests__/segmented-keys.test.js).
 *
 * @param {string} key   KeyboardEvent.key.
 * @param {number} index The focused option.
 * @param {number} count How many options there are.
 * @return {number} The option to move to, or -1 to do nothing.
 */
export function radioTargetIndex( key, index, count ) {
	if ( count < 1 ) {
		return -1;
	}
	switch ( key ) {
		case 'ArrowRight':
		case 'ArrowDown':
			return ( index + 1 ) % count;
		case 'ArrowLeft':
		case 'ArrowUp':
			return ( index - 1 + count ) % count;
		case 'Home':
			return 0;
		case 'End':
			return count - 1;
		default:
			return -1;
	}
}
