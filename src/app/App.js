import {
	createInterpolateElement,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { Button, useConfirm, useToast } from '../ui';
import {
	boot,
	readRoute,
	scrollToAnchor,
	stripFlags,
	writeRoute,
} from './utils';
import { useRefreshApp } from './refresh';
import { shouldWarnOnUnload } from './unload';
import Notices from './Notices';
import Overview from './screens/Overview';
import Settings from './screens/Settings';
import Scan from './screens/Scan';
import Log from './screens/Log';
import Cloud from './screens/Cloud';

const VENDOR_URL = 'https://slistudios.com';

/**
 * Screens whose body may use the window's full width instead of the 1240px
 * column: The Scan screen's results table needs the room, while its upper
 * sections keep the column (app.css). The top bar is full width on every
 * screen.
 */
const WIDE_VIEWS = [ 'scan' ];

/** The primary nav, in order. The Overview is the empty view. */
function sections() {
	return [
		{
			view: '',
			icon: 'activity',
			label: __( 'Overview', 'consentinel-cookie-consent' ),
			Screen: Overview,
		},
		{
			view: 'settings',
			icon: 'settings',
			label: __( 'Settings', 'consentinel-cookie-consent' ),
			Screen: Settings,
		},
		{
			view: 'scan',
			icon: 'radar',
			label: __( 'Scan', 'consentinel-cookie-consent' ),
			Screen: Scan,
		},
		{
			view: 'log',
			icon: 'listCheck',
			label: __( 'Log', 'consentinel-cookie-consent' ),
			Screen: Log,
		},
		{
			view: 'cloud',
			icon: 'bridge',
			label: __( 'Cloud', 'consentinel-cookie-consent' ),
			Screen: Cloud,
		},
	];
}

/**
 * Admin URL of a screen, for links that also work without the app.
 * @param {string} view
 */
function urlFor( view ) {
	return view ? addQueryArgs( boot.pageUrl, { view } ) : boot.pageUrl;
}

/**
 * A plain left click is handled in place; a modified or middle click is left
 * to the browser, so "open in a new tab" still works.
 * @param {MouseEvent} e
 */
function inPlace( e ) {
	return ! (
		e.metaKey ||
		e.ctrlKey ||
		e.shiftKey ||
		e.altKey ||
		0 !== e.button
	);
}

export default function App() {
	const [ route, setRoute ] = useState( () => readRoute() );
	const [ state, setState ] = useState( () => boot.bootstrap || {} );
	// The route as of the last committed navigation, readable from listeners
	// (popstate) without re-binding them on every change.
	const routeRef = useRef( route );
	const dirtyRef = useRef( false );
	const flashed = useRef( false );
	// A place on the next screen to bring into view once it has rendered.
	const pendingAnchor = useRef( '' );
	const confirm = useConfirm();
	const toast = useToast();
	// One refresh for every screen (useRefreshApp()): It re-reads the whole
	// state, `bridge` included, so a screen cannot keep a stale lock.
	const refresh = useRefreshApp( setState );

	/** Screens report unsaved changes here; the guard reads it on every exit. */
	const setDirty = useCallback( ( dirty ) => {
		dirtyRef.current = !! dirty;
	}, [] );

	const confirmDiscard = useCallback(
		( from ) =>
			confirm( {
				title: __(
					'Discard unsaved changes?',
					'consentinel-cookie-consent'
				),
				message:
					'settings' === from.view
						? __(
								'Your settings have not been saved. Leaving now discards them.',
								'consentinel-cookie-consent'
							)
						: __(
								'Your changes on this screen have not been saved. Leaving now discards them.',
								'consentinel-cookie-consent'
							),
				confirmLabel: __(
					'Discard changes',
					'consentinel-cookie-consent'
				),
				danger: true,
			} ),
		[ confirm ]
	);

	/** Show another screen. The one being left unmounts, so its draft goes. */
	const show = useCallback( ( next ) => {
		dirtyRef.current = false;
		routeRef.current = next;
		setRoute( next );
	}, [] );

	const navigate = useCallback(
		async (
			next,
			{ replace = false, force = false, anchor = '' } = {}
		) => {
			const target = { view: ( next && next.view ) || '' };
			const current = routeRef.current;
			if ( target.view === current.view ) {
				return true; // Already here: No history entry, draft kept.
			}
			if (
				! force &&
				dirtyRef.current &&
				! ( await confirmDiscard( current ) )
			) {
				return false;
			}
			writeRoute( target, replace );
			pendingAnchor.current = anchor;
			show( target );
			window.scrollTo( { top: 0 } );
			return true;
		},
		[ confirmDiscard, show ]
	);

	// After a screen change, land on the place the link named, if any. It runs
	// once the new screen has rendered; a missing target leaves the screen at
	// the top, where navigate() put it.
	useEffect( () => {
		const id = pendingAnchor.current;
		pendingAnchor.current = '';
		if ( id ) {
			scrollToAnchor( id );
		}
	}, [ route ] );

	// Back / Forward. The URL has already changed when this fires, so keeping
	// the draft means putting the edited screen back on top of the history.
	useEffect( () => {
		const onPop = async () => {
			const next = readRoute();
			const current = routeRef.current;
			if ( next.view === current.view ) {
				return;
			}
			if ( dirtyRef.current && ! ( await confirmDiscard( current ) ) ) {
				writeRoute( current );
				return;
			}
			show( next );
		};
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ confirmDiscard, show ] );

	// Leaving wp-admin entirely (reload, another menu item, closing the tab).
	// An evidence download is not leaving: FormPost marks it (unload.js).
	useEffect( () => {
		const warn = ( e ) => {
			if ( ! shouldWarnOnUnload( dirtyRef.current ) ) {
				return;
			}
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [] );

	// The one-time toast for a redirect back from a bridge action
	// (Admin_View::toast_for_flags()), then drop the flags so a reload does not
	// repeat it.
	useEffect( () => {
		if ( flashed.current ) {
			return;
		}
		flashed.current = true;
		const flash = boot.toast;
		if ( flash && flash.text ) {
			const raise =
				{
					success: toast.success,
					error: toast.error,
					info: toast.info,
				}[ flash.tone ] || toast.success;
			raise( flash.text );
		}
		stripFlags();
	}, [ toast ] );

	const all = sections();
	const current = all.find( ( s ) => s.view === route.view ) || all[ 0 ];
	const cloudConnected = !! ( state.cloud && state.cloud.connected );
	const Screen = current.Screen;

	return (
		<div
			className={
				WIDE_VIEWS.includes( current.view )
					? 'cn-app cn-app--wide'
					: 'cn-app'
			}
		>
			<header className="cn-topbar">
				<div className="cn-topbar__inner">
					<a
						href={ boot.pageUrl }
						className="cn-brand"
						onClick={ ( e ) => {
							if ( inPlace( e ) ) {
								e.preventDefault();
								navigate( { view: '' } );
							}
						} }
					>
						<img
							className="cn-brand__logo"
							src={ boot.logoUrl }
							alt="Consentinel"
							width="150"
							height="25"
						/>
						<span className="cn-brand__version">
							v{ boot.version }
						</span>
					</a>
					<nav
						className="cn-crumbs"
						aria-label={ __(
							'Breadcrumb',
							'consentinel-cookie-consent'
						) }
					>
						<span className="cn-crumbs__sep">/</span>
						<span aria-current="page">{ current.label }</span>
					</nav>
					<div className="cn-topbar__end">
						<nav
							className="cn-sections"
							aria-label={ __(
								'Consentinel',
								'consentinel-cookie-consent'
							) }
						>
							{ all.map( ( section ) => {
								const active = section.view === route.view;
								// The Cloud tab turns green with a dot, like an
								// "On" badge, while the site is connected with
								// nothing to fix (`connected`, decided in PHP).
								const connected =
									'cloud' === section.view && cloudConnected;
								return (
									<Button
										key={ section.view || 'overview' }
										variant="ghost"
										size="sm"
										icon={ section.icon }
										href={ urlFor( section.view ) }
										className={ [
											active ? 'is-active' : '',
											connected ? 'is-connected' : '',
										]
											.filter( Boolean )
											.join( ' ' ) }
										aria-current={
											active ? 'page' : undefined
										}
										onClick={ ( e ) => {
											if ( inPlace( e ) ) {
												e.preventDefault();
												navigate( {
													view: section.view,
												} );
											}
										} }
									>
										{ section.label }
										{ connected && (
											<>
												<span
													className="cn-nav-dot"
													aria-hidden="true"
												/>
												<span className="cn-visually-hidden">
													{ __(
														'(connected)',
														'consentinel-cookie-consent'
													) }
												</span>
											</>
										) }
									</Button>
								);
							} ) }
						</nav>
						<span
							className="cn-topbar__divider"
							aria-hidden="true"
						/>
						<a
							href={ VENDOR_URL }
							className="cn-vendor"
							target="_blank"
							rel="noopener noreferrer"
						>
							<img
								src={ boot.vendorLogo }
								alt={ __(
									'sliStudios Web Development (opens in a new tab)',
									'consentinel-cookie-consent'
								) }
								width="100"
								height="19"
							/>
						</a>
					</div>
				</div>
			</header>

			<main className="cn-main">
				<Notices notices={ state.notices } view={ route.view } />
				<Screen
					key={ route.view || 'overview' }
					state={ state }
					setState={ setState }
					refresh={ refresh }
					setDirty={ setDirty }
					navigate={ navigate }
					toast={ toast }
				/>
			</main>
			<footer className="cn-footer">
				<p className="cn-footer__note">
					Consentinel Cookie Consent{ ' ' }
					<span className="cn-footer__version">
						v{ boot.version }
					</span>
				</p>
				<p className="cn-footer__credit">
					{ createInterpolateElement(
						__(
							'Made with <heart /> in Miami Beach by <link>sliStudios</link>',
							'consentinel-cookie-consent'
						),
						{
							heart: (
								<span
									className="cn-heart"
									role="img"
									aria-label={ __(
										'love',
										'consentinel-cookie-consent'
									) }
								>
									♥
								</span>
							),
							link: (
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- text comes from the translated string.
								<a
									href={ VENDOR_URL }
									target="_blank"
									rel="noopener noreferrer"
								/>
							),
						}
					) }
				</p>
			</footer>
		</div>
	);
}
