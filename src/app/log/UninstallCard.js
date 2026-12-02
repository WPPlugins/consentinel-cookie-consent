import {
	createInterpolateElement,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Notice, Switch, useConfirm } from '../../ui';
import { api, errorMessage } from '../../api';
import { isLogMeta } from './model';

/**
 * Data on uninstall. The switch is a draft; the "Armed" / "kept" copy below
 * reads the SERVER's state (`meta.uninstallArmed`, as of the last save), never
 * the unsaved switch. Turning deletion ON asks first (today's confirm text);
 * turning it off does not.
 *
 * @param {Object}                   props
 * @param {Object}                   props.meta     `meta` from `GET /admin/log`.
 * @param {(meta: Object) => void}   props.onMeta   Receives the fresh meta after a save.
 * @param {(dirty: boolean) => void} props.setDirty Reports an unsaved switch.
 * @param {Object}                   props.toast    Kit toast API.
 */
export default function UninstallCard( { meta, onMeta, setDirty, toast } ) {
	const confirm = useConfirm();
	const [ draft, setDraft ] = useState( meta.uninstallArmed );
	const [ saving, setSaving ] = useState( false );
	const dirty = draft !== meta.uninstallArmed;

	useEffect( () => {
		setDirty( dirty );
		return () => setDirty( false );
	}, [ dirty, setDirty ] );

	const save = async ( e ) => {
		e.preventDefault();
		if ( saving ) {
			return;
		}
		if (
			draft &&
			! ( await confirm( {
				title: __( 'Data on Uninstall', 'consentinel-cookie-consent' ),
				message: __(
					'Permanently destroy the consent log when this plugin is deleted? Download the CSV first if you may need these records.',
					'consentinel-cookie-consent'
				),
				confirmLabel: __(
					'Save uninstall preference',
					'consentinel-cookie-consent'
				),
				danger: true,
			} ) )
		) {
			return;
		}
		setSaving( true );
		try {
			const res = await api.saveUninstall( draft );
			if ( ! res || ! isLogMeta( res.meta ) ) {
				throw new Error(
					__(
						'The server did not confirm that the preference was saved.',
						'consentinel-cookie-consent'
					)
				);
			}
			onMeta( res.meta );
			setDraft( res.meta.uninstallArmed );
			toast.success( __( 'Saved.', 'consentinel-cookie-consent' ) );
		} catch ( error ) {
			toast.error( errorMessage( error ) );
		} finally {
			setSaving( false );
		}
	};

	return (
		<Card title={ __( 'Data on Uninstall', 'consentinel-cookie-consent' ) }>
			<div className="cn-stack">
				<p className="cn-log-copy">
					{ createInterpolateElement(
						sprintf(
							/* translators: %s: database table name */
							__(
								'Deleting this plugin removes its settings, but <strong>keeps your consent log</strong> (%s). Those records are your proof of consent — they are not reproducible by reinstalling, so they are preserved by default.',
								'consentinel-cookie-consent'
							),
							'<code>' + meta.table + '</code>'
						),
						{ strong: <strong />, code: <code /> }
					) }
				</p>

				<form className="cn-stack" onSubmit={ save }>
					<Switch
						checked={ draft }
						onChange={ setDraft }
						disabled={ saving }
						label={ __(
							'Also delete the consent log when this plugin is deleted',
							'consentinel-cookie-consent'
						) }
						description={ __(
							'Leave this off unless you are certain you no longer need the records. Deletion is permanent and cannot be undone from within WordPress.',
							'consentinel-cookie-consent'
						) }
					/>
					<div>
						<Button type="submit" loading={ saving }>
							{ __(
								'Save uninstall preference',
								'consentinel-cookie-consent'
							) }
						</Button>
					</div>
				</form>

				{ meta.uninstallArmed ? (
					<Notice tone="warning">
						{ createInterpolateElement(
							__(
								'<strong>Armed:</strong> deleting this plugin will permanently destroy the consent log. Download the CSV above first if these records could ever be needed — once the plugin is deleted they are gone. <em>Not legal advice.</em>',
								'consentinel-cookie-consent'
							),
							{ strong: <strong />, em: <em /> }
						) }
					</Notice>
				) : (
					<p className="cn-log-copy">
						{ createInterpolateElement(
							sprintf(
								/* translators: %s: database table name */
								__(
									'The table <code>%s</code> will remain in your database after deletion. Reinstalling the plugin picks the records back up; if you later want them gone, drop that table directly or re-enable this option before deleting.',
									'consentinel-cookie-consent'
								),
								meta.table
							),
							{ code: <code /> }
						) }
					</p>
				) }
			</div>
		</Card>
	);
}
