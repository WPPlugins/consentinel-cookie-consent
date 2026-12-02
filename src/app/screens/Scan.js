import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner, useConfirm } from '../../ui';
import { api, errorMessage } from '../../api';
import CloudPanel from '../scan/CloudPanel';
import BlindSpots from '../scan/BlindSpots';
import ScanActions from '../scan/ScanActions';
import PageSelection from '../scan/PageSelection';
import TrackerTable from '../scan/TrackerTable';
import {
	combineDirty,
	isScanPayload,
	sameSelection,
	scanOutcome,
	selectionFrom,
	splitLabel,
	tableDirty,
	tableFrom,
	trackerMaps,
	withTracker,
} from '../scan/model';

/** The shared "server answered 2xx without what a save returns" message. */
const unconfirmed = () =>
	__(
		'The server did not confirm that the settings were saved. Your changes are still here.',
		'consentinel-cookie-consent'
	);

/**
 * The page head, shared by every state of the screen.
 */
function Head() {
	return (
		<div className="cn-page-head">
			<div>
				<p className="cn-eyebrow">
					{ __( 'Consentinel', 'consentinel-cookie-consent' ) }
				</p>
				<h1 className="cn-page-title cn-scan-title">
					{ __( 'Scan', 'consentinel-cookie-consent' ) }
				</h1>
			</div>
		</div>
	);
}

/**
 * Scan (today's "Tracker scan results"). The payload (Admin_View::scan())
 * carries every sentence about what the scanner found, composed in PHP; this
 * screen lays them out and never words a finding itself.
 *
 * @param {Object}                   props
 * @param {() => Promise<boolean>}   props.refresh  The app refresh (useRefreshApp()).
 * @param {(dirty: boolean) => void} props.setDirty Reports unsaved changes.
 * @param {Object}                   props.toast    Kit toast API.
 */
export default function Scan( { refresh, setDirty, toast } ) {
	const [ data, setData ] = useState( null );
	const [ failure, setFailure ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let live = true;
		setFailure( null );
		api.scan().then(
			( payload ) => {
				if ( ! live ) {
					return;
				}
				if ( isScanPayload( payload ) ) {
					setData( payload );
				} else {
					setFailure(
						__(
							'The scan results could not be loaded.',
							'consentinel-cookie-consent'
						)
					);
				}
			},
			( error ) => live && setFailure( errorMessage( error ) )
		);
		return () => {
			live = false;
		};
	}, [ attempt ] );

	if ( failure ) {
		return (
			<>
				<Head />
				<Notice
					tone="danger"
					actions={
						<Button
							size="sm"
							onClick={ () => setAttempt( ( n ) => n + 1 ) }
						>
							{ __( 'Try again', 'consentinel-cookie-consent' ) }
						</Button>
					}
				>
					{ failure }
				</Notice>
			</>
		);
	}
	if ( ! data ) {
		return (
			<>
				<Head />
				<p className="cn-scan-loading" role="status">
					<Spinner size={ 16 } />
					<span>
						{ __( 'Loading…', 'consentinel-cookie-consent' ) }
					</span>
				</p>
			</>
		);
	}
	return (
		<ScanLoaded
			data={ data }
			setData={ setData }
			refresh={ refresh }
			setDirty={ setDirty }
			toast={ toast }
		/>
	);
}

/**
 * The screen once the payload is here. Two edits are tracked on their own, the
 * page selection and the tracker table, each with its own saved copy: Saving
 * one never resets the other, and only a scan (which replaces the whole
 * payload) resets both.
 *
 * @param {Object}                                           props
 * @param {Object}                                           props.data     The scan payload.
 * @param {(update: Object|((d: Object) => Object)) => void} props.setData  Replaces it.
 * @param {() => Promise<boolean>}                           props.refresh  The app refresh: The Overview's scan card and the settings copy go stale otherwise.
 * @param {(dirty: boolean) => void}                         props.setDirty Reports unsaved changes.
 * @param {Object}                                           props.toast    Kit toast API.
 */
function ScanLoaded( { data, setData, refresh, setDirty, toast } ) {
	const confirm = useConfirm();
	const [ selection, setSelection ] = useState( () =>
		selectionFrom( data.pages.discovered, data.pages.selected )
	);
	const [ savedSelection, setSavedSelection ] = useState( selection );
	const [ table, setTable ] = useState( () => tableFrom( data.rows ) );
	const [ savedTable, setSavedTable ] = useState( table );
	// 'full' | 'live' | 'pages' | 'trackers' | null: One request at a time.
	const [ busy, setBusy ] = useState( null );
	// Guards a second request fired before React re-renders with `busy`.
	const inFlight = useRef( false );

	const pagesDirty = ! sameSelection( selection, savedSelection );
	const editsDirty = tableDirty( table, savedTable );

	useEffect( () => {
		setDirty( combineDirty( pagesDirty, editsDirty ) );
	}, [ pagesDirty, editsDirty, setDirty ] );

	/**
	 * Run one request at a time. `work` returns the success toast; a throw
	 * toasts the error and leaves everything as it was.
	 */
	const guarded = useCallback(
		async ( kind, work ) => {
			if ( inFlight.current ) {
				return;
			}
			inFlight.current = true;
			setBusy( kind );
			try {
				const message = await work();
				if ( message ) {
					toast.success( message );
				}
			} catch ( error ) {
				toast.error( errorMessage( error ) );
			} finally {
				inFlight.current = false;
				setBusy( null );
			}
		},
		[ toast ]
	);

	const run = useCallback(
		async ( mode ) => {
			// The new payload replaces the table, so unsaved edits go with it.
			if (
				editsDirty &&
				! ( await confirm( {
					title: __(
						'Discard unsaved changes?',
						'consentinel-cookie-consent'
					),
					message: __(
						'Your category and blocking-mode changes have not been saved. Running a scan replaces them.',
						'consentinel-cookie-consent'
					),
					confirmLabel: __(
						'Discard changes',
						'consentinel-cookie-consent'
					),
					danger: true,
				} ) )
			) {
				return;
			}
			await guarded( mode, async () => {
				const res = await api.runScan( mode, selection );
				if ( ! isScanPayload( res ) ) {
					throw new Error(
						__(
							'The scan results could not be loaded.',
							'consentinel-cookie-consent'
						)
					);
				}
				const chosen = selectionFrom(
					res.pages.discovered,
					res.pages.selected
				);
				const fresh = tableFrom( res.rows );
				setData( res );
				setSelection( chosen );
				setSavedSelection( chosen );
				setTable( fresh );
				setSavedTable( fresh );
				refresh();
				// From the payload's `locked`, never the request: Bridged, the
				// source scan does not chain a live check (scanOutcome()).
				return {
					source: __(
						'Source scan complete.',
						'consentinel-cookie-consent'
					),
					sourceAndLive: __(
						'Source scan + live check complete.',
						'consentinel-cookie-consent'
					),
					live: __(
						'Live check complete.',
						'consentinel-cookie-consent'
					),
				}[ scanOutcome( mode, !! res.locked ) ];
			} );
		},
		[ confirm, editsDirty, guarded, refresh, selection, setData ]
	);

	const savePages = useCallback(
		() =>
			guarded( 'pages', async () => {
				const res = await api.savePages( selection );
				if ( ! res || ! Array.isArray( res.selected ) ) {
					throw new Error( unconfirmed() );
				}
				const kept = selectionFrom(
					data.pages.discovered,
					res.selected
				);
				setSelection( kept );
				setSavedSelection( kept );
				setData( ( d ) => ( {
					...d,
					pages: { ...d.pages, selected: res.selected },
				} ) );
				return __( 'Saved.', 'consentinel-cookie-consent' );
			} ),
		[ data.pages.discovered, guarded, selection, setData ]
	);

	const saveTable = useCallback(
		( event ) => {
			if ( event ) {
				event.preventDefault();
			}
			if ( ! editsDirty ) {
				return;
			}
			return guarded( 'trackers', async () => {
				const { overrides, modes } = trackerMaps( table );
				const res = await api.saveTrackers( overrides, modes );
				if ( ! isScanPayload( res ) ) {
					throw new Error( unconfirmed() );
				}
				const stored = tableFrom( res.rows );
				// Only the table is adopted: An unsaved page selection stays.
				setData( res );
				setTable( stored );
				setSavedTable( stored );
				refresh();
				return __( 'Saved.', 'consentinel-cookie-consent' );
			} );
		},
		[ editsDirty, guarded, refresh, setData, table ]
	);

	const running = 'full' === busy || 'live' === busy ? busy : null;
	const locked = !! data.locked;
	const rows = data.rows;
	const hasRows = rows.length > 0;

	return (
		<>
			<Head />
			<div className="cn-stack-lg cn-scan" aria-busy={ !! busy }>
				{ data.cloudPanel && <CloudPanel panel={ data.cloudPanel } /> }

				{ /* The scan buttons and what the last scans found, with the two
				   explainers beside them on wide screens (app.css). */ }
				<div className="cn-scan-top">
					<div className="cn-scan-top__main">
						<ScanActions
							label={ data.scanButton }
							running={ running }
							disabled={ !! busy }
							onRun={ run }
						/>
						<section className="cn-scan-summary">
							{ ( data.summary || [] ).map( ( line ) => {
								const { label, rest } = splitLabel( line );
								return (
									<p key={ line } className="cn-muted">
										{ label && <strong>{ label }</strong> }
										{ rest }
									</p>
								);
							} ) }
							{ ( data.warnings || [] ).map( ( warning ) => (
								<Notice key={ warning } tone="warning">
									{ warning }
								</Notice>
							) ) }
						</section>
					</div>
					<aside
						className="cn-scan-about"
						aria-labelledby="cn-scan-about-title"
					>
						<h2
							id="cn-scan-about-title"
							className="cn-eyebrow cn-scan-about__title"
						>
							{ __(
								'About This Scan',
								'consentinel-cookie-consent'
							) }
						</h2>
						<details className="cn-disclosure cn-scan-disclosure">
							<summary>
								{ __(
									'How Detection Works',
									'consentinel-cookie-consent'
								) }
							</summary>
							{ ( data.howItWorks || [] ).map( ( paragraph ) => (
								<p key={ paragraph } className="cn-scan-para">
									{ paragraph }
								</p>
							) ) }
						</details>
						<details className="cn-disclosure cn-scan-disclosure">
							<summary>
								{ __(
									'This scan is a discovery aid, not a complete legal audit.',
									'consentinel-cookie-consent'
								) }
							</summary>
							<p className="cn-scan-para">
								{ sprintf(
									/* translators: %d: max number of pages checked per live-check run */
									__(
										'The live check reads server-rendered HTML from up to %d pages on your site — your home page, any pages you select below, and pages WordPress already knows about. It does NOT execute JavaScript, so it cannot see tags injected at runtime by Google Tag Manager or a header-snippet plugin (the raw HTML shows only the loader, not what it injects), or cookies set after a visitor interacts. Checking more pages does not change that.',
										'consentinel-cookie-consent'
									),
									data.pages.max
								) }
							</p>
							<p className="cn-scan-para">
								{ __(
									"Use these results to help build and gate your tracker inventory — but verify GTM-loaded and multi-page trackers separately, and have your counsel confirm your overall compliance. California's CIPA (and CCPA/CPRA) — plus GDPR/ePrivacy for EU visitors — require you to know your trackers and block non-essential ones before consent; no scan alone discharges that duty.",
									'consentinel-cookie-consent'
								) }
							</p>
						</details>
					</aside>
				</div>

				<BlindSpots spots={ data.blindSpots } />

				<PageSelection
					pages={ data.pages }
					selected={ selection }
					onChange={ setSelection }
					dirty={ pagesDirty }
					disabled={ !! busy }
					saving={ 'pages' === busy }
					onSave={ savePages }
				/>

				{ hasRows && (
					<form className="cn-scan-results" onSubmit={ saveTable }>
						{ data.tableIntro && (
							<div className="cn-scan-intro">
								<h2 className="cn-scan-heading">
									{ data.tableIntro.title }
								</h2>
								<p className="cn-muted">
									{ data.tableIntro.body }
								</p>
							</div>
						) }
						<TrackerTable
							rows={ rows }
							categories={ data.categories }
							modes={ data.modes }
							table={ table }
							disabled={ !! busy }
							onChange={ ( kind, id, value ) =>
								setTable( ( t ) =>
									withTracker( t, kind, id, value )
								)
							}
						/>
						{ data.notes && data.notes[ 0 ] && (
							<p className="cn-muted cn-mt-12">
								{ data.notes[ 0 ] }
							</p>
						) }
						{ data.notes && data.notes.length > 1 && (
							<div className="cn-scan-notes">
								{ data.notes.slice( 1 ).map( ( note ) => (
									<Notice key={ note } tone="warning">
										{ note }
									</Notice>
								) ) }
							</div>
						) }
						{ ! locked && (
							<div className="cn-savebar">
								<Button
									type="submit"
									variant="primary"
									loading={ 'trackers' === busy }
									disabled={ ! editsDirty || !! busy }
								>
									{ __(
										'Save categories & blocking modes',
										'consentinel-cookie-consent'
									) }
								</Button>
							</div>
						) }
					</form>
				) }

				{ ! hasRows && data.empty && <p>{ data.empty }</p> }
			</div>
		</>
	);
}
