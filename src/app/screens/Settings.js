import { useCallback } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice } from '../../ui';
import { clone } from '../utils';
import { isSettingsObject, withCategory } from '../settings/model';
import { SaveBar, useSettingsSave } from '../settings/controls';
import ComplianceSection from '../settings/ComplianceSection';
import IntegrationsSection from '../settings/IntegrationsSection';
import RetentionSection from '../settings/RetentionSection';
import BannerSection from '../settings/BannerSection';
import AppearanceSection from '../settings/AppearanceSection';
import TextSection from '../settings/TextSection';
import ShortcodesSection from '../settings/ShortcodesSection';
import BannerPreview from '../settings/BannerPreview';
import LockedSettings from '../settings/LockedSettings';

/**
 * The whole draft is sent. The server keeps the stored value of any field a
 * save leaves out, but this form owns every field, so it sends them all.
 *
 * @param {Object} settings Draft settings.
 * @return {Object} The same object.
 */
const whole = ( settings ) => settings;

/**
 * Settings (today's "Consent mode & Banner" tab). Every stored setting,
 * edited as one draft with one Save, and the live banner preview beside it.
 * A bridged and published site gets the Cloud-managed view instead. Which
 * view shows is read from `state.bridge.locked` on every render, and every
 * save refreshes that state, so a saved screen always matches the CURRENT
 * lock rather than the one it was opened with.
 *
 * `show_decline` is never rendered (deprecated since counsel's A8 review) but
 * stays in the draft exactly as stored, so every save carries it unchanged.
 *
 * @param {Object} props App screen props.
 */
export default function Settings( props ) {
	const state = props.state || {};
	// No settings object: Say so, rather than render every switch "off" and
	// every field empty from a stand-in, which a save could then write.
	if ( ! isSettingsObject( state.settings ) ) {
		return <SettingsUnavailable />;
	}
	const bridge = state.bridge || {};
	if ( bridge.locked ) {
		return <LockedSettings { ...props } />;
	}
	return <SettingsForm { ...props } />;
}

/**
 * The page when the app holds no settings object to edit. Nothing is shown
 * as a value, so nothing reads as "off" and nothing can be saved.
 */
function SettingsUnavailable() {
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
			<Notice tone="danger">
				{ __(
					'Settings could not be loaded, so none are shown. Reload the page to try again.',
					'consentinel-cookie-consent'
				) }
			</Notice>
		</>
	);
}

/**
 * @param {Object}                                           props
 * @param {Object}                                           props.state    App state.
 * @param {(update: Object|((s: Object) => Object)) => void} props.setState App state setter.
 * @param {() => Promise<boolean>}                           props.refresh  The app refresh (useRefreshApp()).
 * @param {(dirty: boolean) => void}                         props.setDirty Reports unsaved changes.
 * @param {Object}                                           props.toast    Kit toast API.
 */
function SettingsForm( { state, setState, refresh, setDirty, toast } ) {
	const options = state.options || {};
	const { draft, setDraft, saved, dirty, saving, save } = useSettingsSave( {
		initial: clone( state.settings ),
		payload: whole,
		pick: clone,
		setDirty,
		setState,
		refresh,
		toast,
	} );

	const set = useCallback(
		( key, value ) => setDraft( ( d ) => ( { ...d, [ key ]: value } ) ),
		[ setDraft ]
	);
	const setCategory = useCallback(
		( category, on ) =>
			setDraft( ( d ) => withCategory( d, category, on ) ),
		[ setDraft ]
	);
	const section = { draft, saved, options, set, setCategory };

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
				<div className="cn-settings__layout">
					<div className="cn-stack-lg cn-settings__form">
						<ComplianceSection { ...section } />
						<IntegrationsSection { ...section } />
						<RetentionSection { ...section } />
						<BannerSection { ...section } />
						<AppearanceSection { ...section } />
						<TextSection { ...section } />
						<ShortcodesSection />
					</div>
					<div className="cn-settings__preview">
						<BannerPreview settings={ draft } />
					</div>
				</div>
				<SaveBar dirty={ dirty } saving={ saving } />
			</form>
		</>
	);
}
