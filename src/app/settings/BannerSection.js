import { __ } from '@wordpress/i18n';
import { Card } from '../../ui';
import { SwitchSetting } from './controls';

/**
 * Banner: Whether it shows, the floating button, the "Powered by" link and
 * the Preferences button. "Reject all" has no switch since counsel's A8
 * review (`show_decline` is deprecated and not rendered); the statement that
 * replaced its checkbox is a plain paragraph above the one button that is
 * still optional, tied to no control.
 *
 * @param {Object}                                props
 * @param {Object}                                props.draft Draft settings.
 * @param {(key: string, value: unknown) => void} props.set   ( key, value ).
 */
export default function BannerSection( { draft, set } ) {
	return (
		<Card
			id="cn-settings-banner"
			title={ __( 'Banner', 'consentinel-cookie-consent' ) }
		>
			<SwitchSetting
				label={ __( 'Show Banner', 'consentinel-cookie-consent' ) }
				description={ __(
					'Show the consent banner automatically to new visitors.',
					'consentinel-cookie-consent'
				) }
				help={
					<p>
						{ __(
							'Off = banner is suppressed, but shortcodes and the modal still work.',
							'consentinel-cookie-consent'
						) }
					</p>
				}
				checked={ !! draft.banner_enabled }
				onChange={ ( on ) => set( 'banner_enabled', on ) }
			/>
			<SwitchSetting
				label={ __( 'Floating Button', 'consentinel-cookie-consent' ) }
				description={ __(
					'Show a floating cookie button that reopens the preferences modal.',
					'consentinel-cookie-consent'
				) }
				help={
					<p>
						{ __(
							'Sits in the bottom-left corner. When it is off, the [consentinel_preferences] shortcode still reopens preferences.',
							'consentinel-cookie-consent'
						) }
					</p>
				}
				checked={ !! draft.floating_button }
				onChange={ ( on ) => set( 'floating_button', on ) }
			/>
			<SwitchSetting
				label={ __(
					'Powered by Consentinel',
					'consentinel-cookie-consent'
				) }
				description={ __(
					'Show a small “Powered by Consentinel” link on the banner and preferences modal.',
					'consentinel-cookie-consent'
				) }
				help={
					<p>
						{ __(
							'Off by default. When on, the logo links to consentinel.co and the link includes your site’s domain, so we can see where visits come from.',
							'consentinel-cookie-consent'
						) }
					</p>
				}
				checked={ !! draft.show_branding }
				onChange={ ( on ) => set( 'show_branding', on ) }
			/>
			{ /*
			 * The "Reject all" statement is its own paragraph, NOT the
			 * Preferences switch's description: Wired to that switch it would
			 * tell assistive tech that the optional button is "required".
			 */ }
			<div className="cn-setting">
				<p className="cn-setting__statement">
					<strong>
						{ __(
							'"Reject all" is always shown',
							'consentinel-cookie-consent'
						) }
					</strong>{ ' ' }
					&mdash;{ ' ' }
					{ __(
						'at equal weight to "Accept all", as valid consent requires.',
						'consentinel-cookie-consent'
					) }
				</p>
				<SwitchSetting
					label={ __(
						'Show "Preferences" Button',
						'consentinel-cookie-consent'
					) }
					checked={ !! draft.show_preferences }
					onChange={ ( on ) => set( 'show_preferences', on ) }
				/>
			</div>
		</Card>
	);
}
