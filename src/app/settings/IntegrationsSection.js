import { __ } from '@wordpress/i18n';
import { Card } from '../../ui';
import { SwitchSetting, rich } from './controls';

/**
 * Integrations & infrastructure: Forwarded IP headers and Google Consent
 * Mode v2.
 *
 * @param {Object}                                props
 * @param {Object}                                props.draft Draft settings.
 * @param {(key: string, value: unknown) => void} props.set   ( key, value ).
 */
export default function IntegrationsSection( { draft, set } ) {
	return (
		<Card
			title={ __(
				'Integrations & Infrastructure',
				'consentinel-cookie-consent'
			) }
		>
			<SwitchSetting
				label={ __(
					'Reverse Proxy / CDN',
					'consentinel-cookie-consent'
				) }
				description={ __(
					'Trust forwarded IP headers (X-Forwarded-For / X-Azure-ClientIP)',
					'consentinel-cookie-consent'
				) }
				help={
					<p>
						{ __(
							'Turn on only behind a proxy or CDN, such as Cloudflare, so the log records real visitor IP addresses. Otherwise leave it off, because these headers can be faked. If your server is also reachable directly, allow only your CDN’s IP addresses.',
							'consentinel-cookie-consent'
						) }
					</p>
				}
				checked={ !! draft.trust_proxy }
				onChange={ ( on ) => set( 'trust_proxy', on ) }
			/>
			<SwitchSetting
				label={ __(
					'Google Consent Mode v2',
					'consentinel-cookie-consent'
				) }
				description={ __(
					'Send Google Consent Mode v2 signals (gtag consent + dataLayer)',
					'consentinel-cookie-consent'
				) }
				details={
					<p>
						{ rich(
							__(
								'On by default. Google’s tags (Analytics, Ads, Tag Manager) wait for consent before setting cookies or collecting data, which Google requires for EU measurement. Also sends a <code>consentinel_update</code> event for Tag Manager. Leave it on unless Site Kit, GTM4WP or another plugin manages Consent Mode.',
								'consentinel-cookie-consent'
							)
						) }
					</p>
				}
				checked={ !! draft.google_consent_mode }
				onChange={ ( on ) => set( 'google_consent_mode', on ) }
			/>
		</Card>
	);
}
