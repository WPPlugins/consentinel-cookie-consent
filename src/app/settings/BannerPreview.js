import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { api } from '../../api';
import { boot } from '../utils';
import {
	PREVIEW_DEBOUNCE_MS,
	PREVIEW_FRAME,
	createSequencer,
	previewDocument,
	previewRoot,
} from './model';

/**
 * banner.css as text, fetched ONCE per page load and shared by every mount.
 * Resolves to null when it cannot be read, and the preview then falls back to
 * a `<link>`. No credentials: It is a public plugin asset.
 */
const stylesheets = new Map();

/**
 * @param {string} url `previewCssUrl`.
 * @return {Promise<string|null>} The stylesheet text, or null.
 */
function loadStylesheet( url ) {
	if ( ! url ) {
		return Promise.resolve( null );
	}
	if ( ! stylesheets.has( url ) ) {
		stylesheets.set(
			url,
			// Inside a promise chain, so even a synchronous throw from fetch
			// ends in the null fallback rather than an uncaught error.
			Promise.resolve()
				.then( () => window.fetch( url, { credentials: 'omit' } ) )
				.then( ( res ) => ( res && res.ok ? res.text() : null ) )
				.catch( () => null )
		);
	}
	return stylesheets.get( url );
}

/**
 * The live banner preview: The UNSAVED draft, rendered by the same PHP builder
 * the real banner's settings go through (POST /admin/preview, which saves
 * nothing), styled by the real banner.css (inlined, ruling R22), inside an
 * isolated iframe.
 *
 * banner.js never runs here, so the preview cannot write the admin's
 * `consentinel_v1` cookie or record a consent event. The iframe attributes
 * come from PREVIEW_FRAME, which a test pins.
 *
 * Requests are debounced; a failed one keeps the last good preview, and a slow
 * older one can never replace a newer one.
 *
 * @param {Object} props
 * @param {Object} props.settings Draft settings.
 */
export default function BannerPreview( { settings } ) {
	const [ body, setBody ] = useState( '' );
	// undefined while loading, then the text or null (failed).
	const [ css, setCss ] = useState( undefined );
	const sequence = useRef( null );
	const first = useRef( true );
	const alive = useRef( true );
	if ( null === sequence.current ) {
		sequence.current = createSequencer();
	}

	useEffect( () => {
		alive.current = true;
		loadStylesheet( boot.previewCssUrl ).then( ( text ) => {
			if ( alive.current ) {
				setCss( text );
			}
		} );
		return () => {
			alive.current = false;
		};
	}, [] );

	// The draft as a string, so the effect runs when a value changes rather
	// than on every render.
	const draft = JSON.stringify( settings || {} );

	useEffect( () => {
		const delay = first.current ? 0 : PREVIEW_DEBOUNCE_MS;
		first.current = false;
		const timer = window.setTimeout( () => {
			const n = sequence.current.next();
			api.preview( JSON.parse( draft ) )
				.then( ( res ) => {
					const root = previewRoot(
						res && res.html,
						new window.DOMParser()
					);
					// A response without a banner root is a failure too.
					if (
						root &&
						alive.current &&
						sequence.current.accept( n )
					) {
						setBody( root );
					}
				} )
				.catch( () => {
					// Keep the last good preview.
				} );
		}, delay );
		return () => window.clearTimeout( timer );
	}, [ draft ] );

	return (
		<div className="cn-preview">
			<div className="cn-preview__head" aria-hidden="true">
				<span className="cn-preview__dot" />
				<span className="cn-preview__dot" />
				<span className="cn-preview__dot" />
				<span className="cn-eyebrow cn-preview__label">
					{ __( 'Live Preview', 'consentinel-cookie-consent' ) }
				</span>
			</div>
			<iframe
				{ ...PREVIEW_FRAME }
				title={ __( 'Live Preview', 'consentinel-cookie-consent' ) }
				className="cn-preview__frame"
				srcDoc={ previewDocument( {
					cssUrl: boot.previewCssUrl,
					cssText: css,
					// Nothing is drawn until the stylesheet is settled, so
					// the banner never flashes unstyled.
					body: undefined === css ? '' : body,
				} ) }
			/>
			<p className="cn-preview__note">
				{ __(
					'Approximate preview — updates live as you edit. The “Powered by Consentinel” strip and the preferences modal are not shown here; the message renders as plain text.',
					'consentinel-cookie-consent'
				) }
			</p>
		</div>
	);
}
