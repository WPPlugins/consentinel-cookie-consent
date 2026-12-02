import { useCallback } from '@wordpress/element';
import { api } from '../api';
import { mergeState } from './utils';

/**
 * The one app refresh every screen calls after an action that can change
 * what another part of the app shows: Re-read `GET /admin/state` and merge
 * every key it returns (mergeState()). Scan, Cloud, Log and Settings all use
 * this, so none of them can forget a key the others need, `bridge` above all.
 *
 * Best effort: A failed refresh leaves the app state as it was, since the
 * action's own result already stands and the next page load reads it again.
 *
 * @param {(update: (s: Object) => Object) => void} setState The app's state setter.
 * @return {() => Promise<boolean>} Resolves true when the state was refreshed.
 */
export function useRefreshApp( setState ) {
	return useCallback( async () => {
		try {
			const fresh = await api.state();
			setState( ( s ) => mergeState( s, fresh ) );
			return true;
		} catch {
			return false;
		}
	}, [ setState ] );
}
