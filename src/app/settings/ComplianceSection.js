import { __ } from '@wordpress/i18n';
import { Card, Notice, Select } from '../../ui';
import { modeOptions, showsCipaWarning } from './model';
import { SettingField, SettingGroup, SwitchSetting, rich } from './controls';

/**
 * Help behind "About this setting" for "Block trackers". The PHP msgid ended
 * "Saved instantly.", which was true of the old autosaving switch and is false
 * here (one explicit Save), so that sentence is not carried over.
 */
export function autoBlockDetails() {
	return (
		<p>
			{ rich(
				__(
					'<strong>This powers all tracker blocking.</strong> Consentinel stops tracker requests in the browser, following the Scan screen&#8217;s blocking modes. Scripts tagged <code>type="text/plain"</code> and <code>data-consent="analytics"</code> (or another category) run once the visitor consents.<br><strong>If this is off, nothing is blocked</strong>, so trackers run before consent.',
					'consentinel-cookie-consent'
				)
			) }
		</p>
	);
}

/** Help behind "About this setting" for "Gate printed tags (advanced)". */
export function outputBufferDetails() {
	return (
		<>
			<p>
				{ rich(
					__(
						'Some plugins, such as Beehive Analytics, print their Google tag straight into the page instead of registering it with WordPress, so the server cannot hold it back. This option checks the finished page and holds those tags back too. Requires <strong>Block Trackers</strong>.',
						'consentinel-cookie-consent'
					)
				) }
			</p>
			<p>
				{ rich(
					__(
						'<strong>Leave this off unless you need it,</strong> and try it on a staging copy first. <strong>If you use page caching, clear the cache after turning it on,</strong> then check that a cached page shows those tags blocked.',
						'consentinel-cookie-consent'
					)
				) }
			</p>
		</>
	);
}

/**
 * The two host switches, shared with the bridged view, where they are the
 * only settings that stay local.
 *
 * @param {Object}                                props
 * @param {Object}                                props.draft    Draft settings.
 * @param {(key: string, value: unknown) => void} props.set      ( key, value ).
 * @param {(key: string) => boolean}              props.disabled key → true when the switch is read-only.
 */
export function BlockingSwitches( { draft, set, disabled = () => false } ) {
	return (
		<>
			<SwitchSetting
				label={ __( 'Block Trackers', 'consentinel-cookie-consent' ) }
				description={ __(
					'Block third-party trackers before the visitor consents.',
					'consentinel-cookie-consent'
				) }
				details={ autoBlockDetails() }
				checked={ !! draft.auto_block }
				disabled={ disabled( 'auto_block' ) }
				onChange={ ( on ) => set( 'auto_block', on ) }
			/>
			<SwitchSetting
				label={ __(
					'Gate Printed Tags (Advanced)',
					'consentinel-cookie-consent'
				) }
				description={ __(
					'Also stop tracker scripts that plugins print directly into the page.',
					'consentinel-cookie-consent'
				) }
				details={ outputBufferDetails() }
				checked={ !! draft.output_buffer_gating }
				disabled={ disabled( 'output_buffer_gating' ) }
				onChange={ ( on ) => set( 'output_buffer_gating', on ) }
			/>
		</>
	);
}

/**
 * The description under the compliance mode. The deprecated-Auto paragraph
 * shows while the draft still holds Auto, as the PHP tab showed it while the
 * stored value was Auto.
 *
 * @param {Object} props
 * @param {string} props.mode Draft mode.
 */
function ModeDescription( { mode } ) {
	return (
		<div className="cn-setting__help cn-setting__help--flush">
			<p>
				<strong>
					{ __(
						'Block until consent (recommended):',
						'consentinel-cookie-consent'
					) }
				</strong>
				<br />
				{ __(
					'No non-essential tracker runs for any visitor until they consent, which defends against California CIPA claims. US visitors also get the Do-Not-Sell link and GPC (CCPA/CPRA); EU visitors get GDPR opt-in.',
					'consentinel-cookie-consent'
				) }
			</p>
			{ 'auto' === mode && (
				<p>
					<strong>
						{ __(
							'Auto (deprecated):',
							'consentinel-cookie-consent'
						) }
					</strong>
					<br />
					{ __(
						'This site still has the old Auto mode saved, and it now works exactly like "Block until consent": A page cache serves one copy of each page to everyone, so Auto could not follow each visitor’s country. Choose a mode above to clear this note.',
						'consentinel-cookie-consent'
					) }
				</p>
			) }
		</div>
	);
}

/**
 * Compliance & consent: Mode, the two blocking switches and the default
 * category positions.
 *
 * @param {Object}                                  props
 * @param {Object}                                  props.draft       Draft settings.
 * @param {Object}                                  props.saved       Stored settings.
 * @param {Object}                                  props.options     `state.options`.
 * @param {(key: string, value: unknown) => void}   props.set         ( key, value ).
 * @param {(category: string, on: boolean) => void} props.setCategory ( category, on ).
 */
export default function ComplianceSection( {
	draft,
	saved,
	options,
	set,
	setCategory,
} ) {
	const categories = options.categories || {};
	const state = draft.category_state || {};

	return (
		<Card
			id="cn-settings-compliance"
			title={ __( 'Compliance & Consent', 'consentinel-cookie-consent' ) }
		>
			<div className="cn-stack">
				{ /* Above the control, so the copy's "below" stays true. */ }
				{ showsCipaWarning( draft.mode ) && (
					<Notice
						tone="warning"
						title={ __(
							'CIPA exposure: US visitors are not fully protected in this mode.',
							'consentinel-cookie-consent'
						) }
					>
						<p>
							{ __(
								'California’s Invasion of Privacy Act (CIPA) is behind a wave of lawsuits against sites that load trackers before the visitor consents. The strongest defense is blocking trackers until consent.',
								'consentinel-cookie-consent'
							) }
						</p>
						<p className="cn-mt-4">
							{ __(
								'Choose “Block until consent — everyone” below. Your current setting only meets the CCPA opt-out model for US visitors.',
								'consentinel-cookie-consent'
							) }
						</p>
					</Notice>
				) }

				<SettingField
					label={ __(
						'Compliance Mode',
						'consentinel-cookie-consent'
					) }
					hint={ <ModeDescription mode={ draft.mode } /> }
				>
					{ ( id, describedBy ) => (
						<Select
							id={ id }
							aria-describedby={ describedBy }
							options={ modeOptions( options.modes, {
								saved: saved.mode,
								draft: draft.mode,
							} ) }
							value={ draft.mode }
							onChange={ ( value ) => set( 'mode', value ) }
						/>
					) }
				</SettingField>
			</div>

			<div id="cn-settings-blocking" className="cn-mt-12">
				<BlockingSwitches draft={ draft } set={ set } />
			</div>

			<div className="cn-setting cn-setting--group">
				<SettingGroup
					label={ __(
						'Default Category State',
						'consentinel-cookie-consent'
					) }
					hint={ __(
						'For opt-out (CCPA) mode, you may want analytics on by default. Strictly-necessary is always on.',
						'consentinel-cookie-consent'
					) }
					className="cn-setting-categories"
				>
					{ Object.keys( categories ).map( ( key ) => {
						const locked = 'necessary' === key;
						return (
							<SwitchSetting
								key={ key }
								label={
									locked ? (
										<>
											{ categories[ key ] }{ ' ' }
											<em>
												(
												{ __(
													'Locked',
													'consentinel-cookie-consent'
												) }
												)
											</em>
										</>
									) : (
										categories[ key ]
									)
								}
								checked={ locked || 'on' === state[ key ] }
								disabled={ locked }
								onChange={ ( on ) => setCategory( key, on ) }
							/>
						);
					} ) }
				</SettingGroup>
			</div>
		</Card>
	);
}
