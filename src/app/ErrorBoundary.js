import { Component, createElement as el } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { safeHref } from './safe-href';

/**
 * The last line of defense for this screen. If the app throws while
 * rendering, React empties the whole root, and with it the plugin's own
 * warnings ("a consent record could not be saved" among them) on exactly the
 * screen an operator opens to investigate. This puts the essentials back:
 * A plain message, those warnings as text, and the two evidence downloads,
 * which are plain form posts served by Admin::maybe_handle_post() and need
 * nothing from the app.
 *
 * It mirrors the server-built fallback in Admin::render(), which covers the
 * other failure (the app never starting at all). Unlike that one it shows at
 * once: `cn-crashed`, not the delayed `cn-fallback`.
 *
 * Plain elements and WordPress's own notice and button classes only, never
 * the UI kit, which may be what failed. Written with createElement rather
 * than JSX so the unit tests can import it directly (the test runner does not
 * compile JSX in .js files).
 */
export default class AppErrorBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	render() {
		if ( ! this.state.failed ) {
			return this.props.children;
		}
		return el( Crashed, { boot: this.props.boot || {} } );
	}
}

/**
 * @param {Object} props
 * @param {Object} props.boot `window.consentinelAdmin`.
 */
function Crashed( { boot } ) {
	const notices = Array.isArray( boot.bootstrap?.notices )
		? boot.bootstrap.notices
		: [];
	return el(
		'div',
		{ className: 'cn-crashed' },
		el( 'h1', null, __( 'Consentinel', 'consentinel-cookie-consent' ) ),
		el(
			'div',
			{ className: 'notice notice-error' },
			el(
				'p',
				null,
				el(
					'strong',
					null,
					__(
						'The Consentinel screen stopped with an error.',
						'consentinel-cookie-consent'
					)
				),
				' ',
				__(
					'Your settings have not changed. Reload the page. If this keeps happening, check for a JavaScript error from another plugin.',
					'consentinel-cookie-consent'
				)
			)
		),
		...notices.map( ( notice, i ) =>
			el( PlainNotice, { key: notice.id || i, notice } )
		),
		el( 'h2', null, __( 'Consent Records', 'consentinel-cookie-consent' ) ),
		el(
			'p',
			null,
			__(
				'The consent log and the configuration snapshot can still be downloaded here.',
				'consentinel-cookie-consent'
			)
		),
		el( DownloadForm, {
			boot,
			action: 'download-log',
			label: __(
				'Download consent log (CSV)',
				'consentinel-cookie-consent'
			),
		} ),
		el( DownloadForm, {
			boot,
			action: 'export-config',
			label: __(
				'Export configuration snapshot (JSON)',
				'consentinel-cookie-consent'
			),
		} )
	);
}

/**
 * One Admin_Notices entry as a WordPress notice, every string as text. A
 * `get` action is a link, a `post` action a real form with its fields.
 *
 * @param {Object} props
 * @param {Object} props.notice { tone, title, body, actions }.
 */
function PlainNotice( { notice } ) {
	const tone = 'error' === notice.tone ? 'error' : 'warning';
	// A target that is not http(s) is dropped, never rendered (safeHref()).
	const actions = (
		Array.isArray( notice.actions ) ? notice.actions : []
	).filter( ( action ) => safeHref( action.url ) );
	return el(
		'div',
		{ className: `notice notice-${ tone }` },
		el(
			'p',
			null,
			notice.title ? el( 'strong', null, notice.title ) : null,
			notice.title ? ' ' : null,
			notice.body || ''
		),
		...actions.map( ( action, i ) =>
			'post' === action.method
				? el(
						'form',
						{
							key: i,
							method: 'post',
							action: safeHref( action.url ),
						},
						...Object.entries( action.fields || {} ).map(
							( [ name, value ] ) =>
								el( 'input', {
									key: name,
									type: 'hidden',
									name,
									value: String( value ),
								} )
						),
						el(
							'button',
							{ type: 'submit', className: 'button-link' },
							action.label
						)
					)
				: el(
						'p',
						{ key: i },
						el(
							'a',
							{ href: safeHref( action.url ) },
							action.label
						)
					)
		)
	);
}

/**
 * An evidence download, the same post the app's own buttons send.
 *
 * @param {Object} props
 * @param {Object} props.boot   `window.consentinelAdmin`.
 * @param {string} props.action `download-log` or `export-config`.
 * @param {string} props.label  Button text.
 */
function DownloadForm( { boot, action, label } ) {
	return el(
		'form',
		{ method: 'post', action: boot.pageUrl },
		el( 'input', {
			type: 'hidden',
			name: 'consentinel_action',
			value: action,
		} ),
		el( 'input', {
			type: 'hidden',
			name: '_wpnonce',
			value: boot.forms?.consentinelSave || '',
		} ),
		el( 'button', { type: 'submit', className: 'button' }, label )
	);
}
