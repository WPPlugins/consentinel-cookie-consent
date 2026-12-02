import { Button, Notice } from '../ui';
import FormPost from './FormPost';
import { safeHref } from './safe-href';
import { boot, returnFields, withView } from './utils';

/** Admin_Notices tones → the kit's Notice tones. */
const TONE = { error: 'danger', warning: 'warning' };

/**
 * The plugin's own warnings, from `state.notices` (Admin_Notices::collect()).
 * Every string is plain text composed in PHP and rendered as text. A `get`
 * action is a link (the dismiss links reload the page to do their work); a
 * `post` action is a real form, so it reaches its admin-post handler. Both
 * come back to the screen they were used on (withView(), returnFields()),
 * not to the Overview the server's bare URL would land on.
 *
 * @param {Object} props
 * @param {Array}  props.notices { id, tone, title, body, actions }.
 * @param {string} props.view    The current screen ('' for the Overview).
 */
export default function Notices( { notices, view = '' } ) {
	if ( ! Array.isArray( notices ) || ! notices.length ) {
		return null;
	}
	return (
		<div className="cn-banner cn-stack">
			{ notices.map( ( notice ) => (
				<Notice
					key={ notice.id }
					tone={ TONE[ notice.tone ] || 'warning' }
					title={ notice.title || undefined }
					actions={
						notice.actions && notice.actions.length ? (
							<NoticeActions
								actions={ notice.actions }
								view={ view }
							/>
						) : undefined
					}
				>
					{ notice.body }
				</Notice>
			) ) }
		</div>
	);
}

function NoticeActions( { actions, view } ) {
	return actions.map( ( action, i ) => {
		// A target that is not http(s) is dropped, never rendered (safeHref()).
		const url = safeHref( action.url );
		if ( ! url ) {
			return null;
		}
		return 'post' === action.method ? (
			<FormPost
				key={ i }
				action={ url }
				fields={ returnFields( action.fields, boot.pageUrl, view ) }
				label={ action.label }
				size="sm"
			/>
		) : (
			<Button key={ i } size="sm" href={ withView( url, view ) }>
				{ action.label }
			</Button>
		);
	} );
}
