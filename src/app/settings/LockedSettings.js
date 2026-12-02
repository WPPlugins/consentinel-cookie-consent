import { useCallback } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, Notice } from '../../ui';
import { LOCKED_EDITABLE, lockedPayload } from './model';
import { BlockingSwitches } from './ComplianceSection';
import { SaveBar, useSettingsSave } from './controls';

/**
 * The two host switches of a settings object, each only if it holds a boolean:
 * An absent value stays absent in the draft (so it is never sent) rather than
 * becoming false.
 *
 * @param {Object} settings Settings.
 * @return {Object} `{ auto_block, output_buffer_gating }`.
 */
const pickSwitches = ( settings ) => lockedPayload( settings, LOCKED_EDITABLE );

/**
 * Bridged and published: Consentinel Cloud owns the banner, categories,
 * tracker modes and appearance, so this view shows the Cloud notice and ONLY
 * the two host switches that still act on this server (Bridge::LOCAL_TOGGLES).
 *
 * No other setting is shown, not even read-only: The values stored on this
 * site are not what Cloud serves, so displaying them here would state the
 * wrong configuration. The save sends the two switches and nothing else; the
 * server refuses any other key on a bridged site (403 `consentinel_locked`).
 *
 * @param {Object}                                           props
 * @param {Object}                                           props.state    App state.
 * @param {(update: Object|((s: Object) => Object)) => void} props.setState App state setter.
 * @param {() => Promise<boolean>}                           props.refresh  The app refresh (useRefreshApp()).
 * @param {(dirty: boolean) => void}                         props.setDirty Reports unsaved changes.
 * @param {Object}                                           props.toast    Kit toast API.
 */
export default function LockedSettings( {
	state,
	setState,
	refresh,
	setDirty,
	toast,
} ) {
	const editable =
		( state.bridge && state.bridge.editable ) || LOCKED_EDITABLE;
	// The form holds both switches (so each shows its stored value); the
	// request carries only those the server lists as editable.
	const payload = useCallback(
		( values ) => lockedPayload( values, editable ),
		[ editable ]
	);
	const { draft, setDraft, dirty, saving, save } = useSettingsSave( {
		// Settings.js renders this only with a settings object in hand.
		initial: pickSwitches( state.settings ),
		payload,
		pick: pickSwitches,
		setDirty,
		setState,
		refresh,
		toast,
	} );
	const set = ( key, value ) =>
		setDraft( ( d ) => ( { ...d, [ key ]: value } ) );

	return (
		<>
			<div className="cn-page-head">
				<div>
					<p className="cn-eyebrow">
						{ __( 'Consentinel', 'consentinel-cookie-consent' ) }
					</p>
					<h1 className="cn-page-title cn-settings-title">
						{ __( 'Settings', 'consentinel-cookie-consent' ) }
					</h1>
				</div>
			</div>

			<form className="cn-settings" onSubmit={ save }>
				<div className="cn-stack-lg">
					<Notice
						tone="info"
						title={ __(
							'Managed by Consentinel Cloud.',
							'consentinel-cookie-consent'
						) }
					>
						{ __(
							'This site’s banner, categories and tracker blocking are managed in the Cloud dashboard. The two switches below stay here because they control how this server blocks trackers.',
							'consentinel-cookie-consent'
						) }
					</Notice>

					<Card
						id="cn-settings-compliance"
						title={ __(
							'Compliance & Consent',
							'consentinel-cookie-consent'
						) }
					>
						<div id="cn-settings-blocking">
							<BlockingSwitches
								draft={ draft }
								set={ set }
								disabled={ ( key ) =>
									! editable.includes( key )
								}
							/>
						</div>
					</Card>
				</div>
				<SaveBar dirty={ dirty } saving={ saving } />
			</form>
		</>
	);
}
