import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Card, Notice, Spinner, useConfirm } from '../../ui';
import { api, errorMessage } from '../../api';
import FormPost from '../FormPost';
import CloudAdvantages from '../cloud/CloudAdvantages';
import { boot } from '../utils';
import {
	controlsFor,
	isCloud,
	noticeTone,
	safeLinkUrl,
	toastKind,
} from '../cloud/model';

/**
 * Cloud (today's "Cloud" tab): the site's connection to Consentinel Cloud.
 * Every sentence about the connection is composed in PHP
 * (Admin_View::cloud()) and rendered here as text; this screen lays them out
 * and never words a state itself.
 *
 * Connect and Reconnect stay real form posts (they redirect off-site to
 * Cloud's /connect). Check again, Sync and Disconnect go through REST.
 *
 * The connection status is checked when this screen opens (GET
 * /admin/cloud), and only here: The bootstrap and every other response build
 * the Cloud state from the cached status alone, so they never wait on Cloud.
 * With nothing cached that state is `unchecked`, whose sentence says a check
 * is under way; it is shown only while this screen's check runs.
 *
 * @param {Object}                                           props
 * @param {Object}                                           props.state    App state (bootstrap copy).
 * @param {(update: Object|((s: Object) => Object)) => void} props.setState App state setter.
 * @param {() => Promise<boolean>}                           props.refresh  The app refresh: The shell's notices, the Overview card and the Settings lock follow the connection.
 * @param {Object}                                           props.toast    Kit toast API.
 */
export default function Cloud( { state, setState, refresh, toast } ) {
	const confirm = useConfirm();
	const [ busy, setBusy ] = useState( '' );
	// The status check this screen makes when it opens. True from the first
	// render, so an `unchecked` state never shows without a check under way.
	const [ checking, setChecking ] = useState( true );
	const [ checkFailure, setCheckFailure ] = useState( '' );
	const cloud = state.cloud;

	const check = useCallback( async () => {
		setChecking( true );
		setCheckFailure( '' );
		try {
			const res = await api.cloudStatus();
			if ( ! res || ! isCloud( res.cloud ) ) {
				throw new Error(
					__(
						'The server did not return the connection state.',
						'consentinel-cookie-consent'
					)
				);
			}
			setState( ( s ) => ( { ...s, cloud: res.cloud } ) );
			// The Overview card and the notices follow the checked status.
			refresh();
		} catch ( error ) {
			setCheckFailure( errorMessage( error ) );
		} finally {
			setChecking( false );
		}
	}, [ refresh, setState ] );

	useEffect( () => {
		check();
	}, [ check ] );

	const run = useCallback(
		async ( action ) => {
			if ( busy || checking ) {
				return;
			}
			setBusy( action );
			try {
				const res = await api.cloud( action );
				if ( ! res || ! isCloud( res.cloud ) ) {
					throw new Error(
						__(
							'The server did not return the connection state.',
							'consentinel-cookie-consent'
						)
					);
				}
				setState( ( s ) => ( { ...s, cloud: res.cloud } ) );
				if ( res.toast && res.toast.text ) {
					toast[ toastKind( res.toast.tone ) ]( res.toast.text );
				}
				await refresh();
			} catch ( error ) {
				toast.error( errorMessage( error ) );
			} finally {
				setBusy( '' );
			}
		},
		[ busy, checking, refresh, setState, toast ]
	);

	const onDisconnect = useCallback( async () => {
		if ( busy || checking ) {
			return;
		}
		const ok = await confirm( {
			title: __( 'Disconnect', 'consentinel-cookie-consent' ),
			message: __(
				'Disconnect this site from Consentinel Cloud? This site will go back to using its own Consentinel banner and blocking settings. You can reconnect at any time.',
				'consentinel-cookie-consent'
			),
			confirmLabel: __( 'Disconnect', 'consentinel-cookie-consent' ),
			danger: true,
		} );
		if ( ok ) {
			run( 'disconnect' );
		}
	}, [ busy, checking, confirm, run ] );

	const head = (
		<div className="cn-page-head">
			<div>
				<p className="cn-eyebrow">
					{ __( 'Consentinel', 'consentinel-cookie-consent' ) }
				</p>
				<h1 className="cn-page-title cn-cloud-title">
					{ __( 'Cloud', 'consentinel-cookie-consent' ) }
				</h1>
			</div>
		</div>
	);

	if ( ! isCloud( cloud ) ) {
		return (
			<>
				{ head }
				<Notice tone="danger">
					{ __(
						'The Cloud connection state could not be loaded.',
						'consentinel-cookie-consent'
					) }
				</Notice>
			</>
		);
	}

	const controls = controlsFor( cloud );
	const { message } = cloud;
	const connectFields = {
		action: 'consentinel_connect',
		_wpnonce: boot.forms?.connect,
	};
	const unchecked = 'unchecked' === cloud.state;
	const locked = !! busy || checking;

	return (
		<>
			{ head }
			<div className="cn-stack-lg">
				<Card title={ __( 'Cloud', 'consentinel-cookie-consent' ) }>
					<div className="cn-stack" aria-busy={ locked }>
						{ checkFailure && (
							<Notice
								tone="danger"
								actions={
									<Button
										size="sm"
										disabled={ locked }
										onClick={ check }
									>
										{ __(
											'Try again',
											'consentinel-cookie-consent'
										) }
									</Button>
								}
							>
								{ checkFailure }
							</Notice>
						) }
						{ unchecked && checking && (
							<p className="cn-cloud-checking" role="status">
								<Spinner size={ 16 } />
								<span>{ message.text }</span>
							</p>
						) }
						{ ! unchecked && (
							<Notice tone={ noticeTone( message.tone ) }>
								{ message.text }
								{ message.link && (
									<>
										{ ' ' }
										{ safeLinkUrl( message.link.url ) ? (
											<a
												href={ safeLinkUrl(
													message.link.url
												) }
												target="_blank"
												rel="noopener noreferrer"
											>
												<strong>
													{ message.link.label }
												</strong>
											</a>
										) : (
											<strong>
												{ message.link.label }
											</strong>
										) }
										{ message.link.suffix
											? ` ${ message.link.suffix }`
											: '' }
									</>
								) }
							</Notice>
						) }

						{ cloud.lastChecked && (
							<p className="cn-cloud-copy">
								{ cloud.lastChecked }
							</p>
						) }
						{ cloud.configLine && (
							<p className="cn-cloud-copy">
								{ cloud.configLine }
							</p>
						) }

						<div className="cn-cloud-actions">
							{ controls.connect && (
								<FormPost
									action={ boot.adminPostUrl }
									fields={ connectFields }
									variant="primary"
									disabled={ locked }
									label={ __(
										'Connect to Consentinel Cloud',
										'consentinel-cookie-consent'
									) }
								/>
							) }
							{ controls.connect && (
								<CloudAdvantages
									action={ boot.adminPostUrl }
									fields={ connectFields }
									disabled={ locked }
								/>
							) }
							{ controls.check && (
								<Button
									loading={ 'refresh' === busy }
									disabled={ locked }
									onClick={ () => run( 'refresh' ) }
								>
									{ __(
										'Check again',
										'consentinel-cookie-consent'
									) }
								</Button>
							) }
							{ controls.sync && (
								<Button
									loading={ 'sync' === busy }
									disabled={ locked }
									onClick={ () => run( 'sync' ) }
								>
									{ __(
										'Sync config now',
										'consentinel-cookie-consent'
									) }
								</Button>
							) }
							{ controls.reconnect && (
								<FormPost
									action={ boot.adminPostUrl }
									fields={ connectFields }
									disabled={ locked }
									label={ __(
										'Reconnect',
										'consentinel-cookie-consent'
									) }
								/>
							) }
							{ controls.disconnect && (
								<Button
									variant={ controls.disconnect }
									loading={ 'disconnect' === busy }
									disabled={ locked }
									onClick={ onDisconnect }
								>
									{ __(
										'Disconnect',
										'consentinel-cookie-consent'
									) }
								</Button>
							) }
						</div>
					</div>
				</Card>
				<p className="cn-muted">
					{ __(
						'Compliance tooling, not legal advice.',
						'consentinel-cookie-consent'
					) }
				</p>
			</div>
		</>
	);
}
