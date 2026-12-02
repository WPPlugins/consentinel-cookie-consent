import { __ } from '@wordpress/i18n';
import { Card, Field, Input, Textarea } from '../../ui';
import { SettingGroup } from './controls';

/**
 * Content: Title, message, the three policy links and the Do-Not-Sell text,
 * in the PHP tab's order.
 *
 * @param {Object}                                props
 * @param {Object}                                props.draft Draft settings.
 * @param {(key: string, value: unknown) => void} props.set   ( key, value ).
 */
export default function TextSection( { draft, set } ) {
	const text = ( key ) => ( e ) => set( key, e.target.value );
	const links = [
		[ 'privacy_url', __( 'Privacy Policy', 'consentinel-cookie-consent' ) ],
		[
			'cookie_policy_url',
			__( 'Cookie Policy', 'consentinel-cookie-consent' ),
		],
		[ 'terms_url', __( 'Terms of Use', 'consentinel-cookie-consent' ) ],
	];

	return (
		<Card title={ __( 'Content', 'consentinel-cookie-consent' ) }>
			<div className="cn-stack-lg">
				<Field label={ __( 'Title', 'consentinel-cookie-consent' ) }>
					{ ( id ) => (
						<Input
							id={ id }
							value={ draft.banner_title }
							onChange={ text( 'banner_title' ) }
						/>
					) }
				</Field>

				<Field label={ __( 'Message', 'consentinel-cookie-consent' ) }>
					{ ( id ) => (
						<Textarea
							id={ id }
							rows={ 3 }
							value={ draft.banner_message }
							onChange={ text( 'banner_message' ) }
						/>
					) }
				</Field>

				<SettingGroup
					label={ __( 'Policy URLs', 'consentinel-cookie-consent' ) }
					hint={ __(
						'Each link only appears in the banner if a URL is set. Links open in a new tab.',
						'consentinel-cookie-consent'
					) }
					className="cn-stack"
				>
					{ links.map( ( [ key, label ] ) => (
						<Field key={ key } label={ label }>
							{ ( id ) => (
								<Input
									id={ id }
									type="url"
									placeholder="https://"
									value={ draft[ key ] }
									onChange={ text( key ) }
								/>
							) }
						</Field>
					) ) }
				</SettingGroup>

				<Field
					label={ __(
						'CCPA Do-Not-Sell Text',
						'consentinel-cookie-consent'
					) }
				>
					{ ( id ) => (
						<Input
							id={ id }
							value={ draft.do_not_sell_text }
							onChange={ text( 'do_not_sell_text' ) }
						/>
					) }
				</Field>
			</div>
		</Card>
	);
}
