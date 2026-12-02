import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	Input,
	Notice,
	Spinner,
	useConfirm,
	useUid,
} from '../../ui';
import { api, errorMessage } from '../../api';
import FormPost from '../FormPost';
import { safeHref } from '../safe-href';
import { boot, writeLogPage } from '../utils';
import LogTable from '../log/LogTable';
import UninstallCard from '../log/UninstallCard';
import PreservationCard from '../log/PreservationCard';
import {
	PER_PAGE,
	clampPage,
	isLogMeta,
	isLogPayload,
	pageCount,
	pageFromSearch,
	pageView,
	parsePageInput,
} from '../log/model';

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
				<h1 className="cn-page-title cn-log-title">
					{ __( 'Log', 'consentinel-cookie-consent' ) }
				</h1>
			</div>
		</div>
	);
}

/**
 * Log (today's "Consent log"): the consent evidence table, the CSV download,
 * clearing the log, the data-on-uninstall preference and the litigation
 * preservation export. The sentences about the log (`meta.summary`,
 * `meta.empty`) are composed in PHP and rendered as text.
 *
 * The downloads stay real form posts (handled on `admin_init`); clearing is
 * irreversible, so it is reachable only through the confirm dialog.
 *
 * After clearing the log or saving the uninstall preference the app state is
 * refreshed, so the Overview's consent-records card does not keep counting
 * records that are gone.
 *
 * @param {Object}                   props
 * @param {() => Promise<boolean>}   props.refresh  The app refresh (useRefreshApp()).
 * @param {(dirty: boolean) => void} props.setDirty Reports an unsaved preference.
 * @param {Object}                   props.toast    Kit toast API.
 */
export default function Log( { refresh, setDirty, toast } ) {
	const confirm = useConfirm();
	const [ data, setData ] = useState( null );
	const [ meta, setMeta ] = useState( null );
	const [ failure, setFailure ] = useState( null );
	// The latest fetch: Which page it asked for, and where it stands. The
	// displayed page is `data.page` (see pageView), never this.
	const [ request, setRequest ] = useState( {
		page: 1,
		status: 'loading',
	} );
	const [ clearing, setClearing ] = useState( false );
	// The "Go to page" entry, as typed.
	const [ jump, setJump ] = useState( '' );
	const jumpId = useUid( 'cn-log-jump' );
	const latest = useRef( 0 );

	const load = useCallback( ( wanted ) => {
		const token = ++latest.current;
		setRequest( { page: wanted, status: 'loading' } );
		setFailure( null );
		api.log( wanted ).then(
			( payload ) => {
				if ( token !== latest.current ) {
					return;
				}
				if ( ! isLogPayload( payload ) ) {
					setRequest( { page: wanted, status: 'failed' } );
					setFailure(
						__(
							'The consent log could not be loaded.',
							'consentinel-cookie-consent'
						)
					);
					return;
				}
				// The log shrank under us (cleared elsewhere): Move to the
				// last page that exists rather than show an empty one.
				const last = clampPage( wanted, payload.total, PER_PAGE );
				if ( last !== wanted && payload.total > 0 ) {
					load( last );
					return;
				}
				setData( payload );
				setMeta( payload.meta );
				setRequest( { page: wanted, status: 'idle' } );
				// A reload, a bookmark or Back to this screen reopens this page.
				writeLogPage( wanted );
			},
			( error ) => {
				if ( token === latest.current ) {
					setRequest( { page: wanted, status: 'failed' } );
					setFailure( errorMessage( error ) );
				}
			}
		);
	}, [] );

	// Invalidates any request still in flight, so a late response is dropped.
	const cancelPending = useCallback( () => {
		latest.current++;
	}, [] );

	// Opens on the page the URL names (`lpage`, the legacy argument too), so
	// old links and a reload land where they pointed. load() clamps a page past
	// the end to the last one.
	useEffect( () => {
		load( pageFromSearch( window.location.search ) );
		return cancelPending;
	}, [ load, cancelPending ] );

	const onClear = useCallback( async () => {
		if ( clearing || 'loading' === request.status ) {
			return;
		}
		const ok = await confirm( {
			title: __( 'Clear Consent Log', 'consentinel-cookie-consent' ),
			message: __(
				'Permanently delete all consent log records?',
				'consentinel-cookie-consent'
			),
			confirmLabel: __(
				'Clear Consent Log',
				'consentinel-cookie-consent'
			),
			danger: true,
		} );
		if ( ! ok ) {
			return;
		}
		setClearing( true );
		try {
			const res = await api.clearLog();
			if ( ! res || ! isLogMeta( res.meta ) ) {
				throw new Error(
					__(
						'The server did not confirm that the log was cleared.',
						'consentinel-cookie-consent'
					)
				);
			}
			setMeta( res.meta );
			setData( { total: 0, page: 1, per_page: PER_PAGE, rows: [] } );
			writeLogPage( 1 );
			latest.current++;
			setFailure( null );
			setRequest( { page: 1, status: 'idle' } );
			toast.success(
				__( 'Consent log cleared.', 'consentinel-cookie-consent' )
			);
			refresh();
		} catch ( error ) {
			toast.error( errorMessage( error ) );
		} finally {
			setClearing( false );
		}
	}, [ clearing, confirm, refresh, request.status, toast ] );

	const onUninstallSaved = useCallback(
		( fresh ) => {
			setMeta( fresh );
			refresh();
		},
		[ refresh ]
	);

	// Nothing to show yet: the first load, or a first load that failed.
	if ( ! data || ! meta ) {
		return (
			<>
				<Head />
				{ failure ? (
					<Notice
						tone="danger"
						actions={
							<Button
								size="sm"
								onClick={ () => load( request.page ) }
							>
								{ __(
									'Try again',
									'consentinel-cookie-consent'
								) }
							</Button>
						}
					>
						{ failure }
					</Notice>
				) : (
					<p className="cn-log-loading" role="status">
						<Spinner size={ 16 } />
						<span>
							{ __( 'Loading…', 'consentinel-cookie-consent' ) }
						</span>
					</p>
				) }
			</>
		);
	}

	const { page, busy } = pageView( data, request );
	const pages = pageCount( data.total, PER_PAGE );
	const empty = 0 === data.total;

	return (
		<>
			<Head />
			<div className="cn-stack-lg">
				<Card
					title={ __( 'Consent Log', 'consentinel-cookie-consent' ) }
				>
					<div
						className={ `cn-stack${ busy ? ' is-busy' : '' }` }
						aria-busy={ busy }
					>
						{ meta.cloud && (
							<Notice
								tone="info"
								actions={
									safeHref( meta.cloud.url ) ? (
										<Button
											size="sm"
											href={ safeHref( meta.cloud.url ) }
											target="_blank"
											rel="noopener noreferrer"
											iconRight="external"
										>
											{ meta.cloud.label }
											<span className="cn-visually-hidden">
												{ __(
													'(opens in a new tab)',
													'consentinel-cookie-consent'
												) }
											</span>
										</Button>
									) : null
								}
							>
								{ meta.cloud.text }
							</Notice>
						) }
						<p className="cn-log-copy">{ meta.summary }</p>

						{ failure && (
							<Notice
								tone="danger"
								actions={
									<Button
										size="sm"
										onClick={ () => load( request.page ) }
									>
										{ __(
											'Try again',
											'consentinel-cookie-consent'
										) }
									</Button>
								}
							>
								{ failure }
							</Notice>
						) }

						{ empty ? (
							<p className="cn-log-copy">
								{ meta.empty ||
									__(
										'No consent has been recorded yet.',
										'consentinel-cookie-consent'
									) }
							</p>
						) : (
							<>
								<LogTable
									rows={ data.rows }
									page={ page }
									pages={ pages }
								/>
								{ pages > 1 && (
									<nav
										className="cn-log-pager"
										aria-label={ __(
											'Consent log pages',
											'consentinel-cookie-consent'
										) }
									>
										<Button
											size="sm"
											disabled={ busy || page <= 1 }
											onClick={ () => load( 1 ) }
										>
											{ __(
												'First',
												'consentinel-cookie-consent'
											) }
										</Button>
										<Button
											size="sm"
											disabled={ busy || page <= 1 }
											onClick={ () => load( page - 1 ) }
										>
											{ __(
												'Previous',
												'consentinel-cookie-consent'
											) }
										</Button>
										<span className="cn-log-pager__status">
											{ busy && <Spinner size={ 14 } /> }
											{ sprintf(
												/* translators: 1: current page, 2: number of pages */
												__(
													'Page %1$d of %2$d',
													'consentinel-cookie-consent'
												),
												page,
												pages
											) }
										</span>
										<Button
											size="sm"
											disabled={ busy || page >= pages }
											onClick={ () => load( page + 1 ) }
										>
											{ __(
												'Next',
												'consentinel-cookie-consent'
											) }
										</Button>
										<Button
											size="sm"
											disabled={ busy || page >= pages }
											onClick={ () => load( pages ) }
										>
											{ __(
												'Last',
												'consentinel-cookie-consent'
											) }
										</Button>
										<form
											className="cn-log-pager__jump"
											onSubmit={ ( e ) => {
												e.preventDefault();
												const target = parsePageInput(
													jump,
													pages
												);
												if ( null === target ) {
													return;
												}
												setJump( '' );
												if ( target !== page ) {
													load( target );
												}
											} }
										>
											<label htmlFor={ jumpId }>
												{ __(
													'Go to page',
													'consentinel-cookie-consent'
												) }
											</label>
											<Input
												id={ jumpId }
												inputMode="numeric"
												size={ 5 }
												value={ jump }
												onChange={ ( e ) =>
													setJump( e.target.value )
												}
											/>
											<Button
												size="sm"
												type="submit"
												disabled={ busy }
											>
												{ __(
													'Go',
													'consentinel-cookie-consent'
												) }
											</Button>
										</form>
									</nav>
								) }
								<div className="cn-log-actions">
									<FormPost
										action={ boot.pageUrl }
										fields={ {
											consentinel_action: 'download-log',
											_wpnonce:
												boot.forms?.consentinelSave,
										} }
										download
										icon="download"
										label={ __(
											'Download CSV',
											'consentinel-cookie-consent'
										) }
									/>
									<Button
										variant="ghost"
										loading={ clearing }
										disabled={ busy }
										onClick={ onClear }
									>
										{ __(
											'Clear Consent Log',
											'consentinel-cookie-consent'
										) }
									</Button>
								</div>
							</>
						) }
					</div>
				</Card>

				<UninstallCard
					meta={ meta }
					onMeta={ onUninstallSaved }
					setDirty={ setDirty }
					toast={ toast }
				/>
				<PreservationCard autoBlockOff={ !! meta.autoBlockOff } />
			</div>
		</>
	);
}
