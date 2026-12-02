import { __ } from '@wordpress/i18n';
import { Card, Input } from '../../ui';
import { numberInput } from './model';
import { SettingField } from './controls';

/**
 * Data & retention. The bounds are today's: Consent lifetime 1-395 days (the
 * old field's own min/max), log retention 1-24 months (the sanitizer's cap).
 *
 * @param {Object}                                props
 * @param {Object}                                props.draft Draft settings.
 * @param {(key: string, value: unknown) => void} props.set   ( key, value ).
 */
export default function RetentionSection( { draft, set } ) {
	return (
		<Card title={ __( 'Data & Retention', 'consentinel-cookie-consent' ) }>
			<div className="cn-grid-2">
				<SettingField
					label={ __(
						'Consent Lifetime (Days)',
						'consentinel-cookie-consent'
					) }
				>
					{ ( id ) => (
						<Input
							id={ id }
							type="number"
							min={ 1 }
							max={ 395 }
							step={ 1 }
							required
							className="cn-input--number"
							value={ draft.consent_lifetime }
							onChange={ ( e ) =>
								set(
									'consent_lifetime',
									numberInput( e.target.value )
								)
							}
						/>
					) }
				</SettingField>
				<SettingField
					label={ __(
						'Log Retention (Months)',
						'consentinel-cookie-consent'
					) }
					hint={ __(
						'Records older than this are deleted daily. The limit is 24 months.',
						'consentinel-cookie-consent'
					) }
				>
					{ ( id, describedBy ) => (
						<Input
							id={ id }
							type="number"
							min={ 1 }
							max={ 24 }
							step={ 1 }
							required
							className="cn-input--number"
							aria-describedby={ describedBy }
							value={ draft.log_retention_months }
							onChange={ ( e ) =>
								set(
									'log_retention_months',
									numberInput( e.target.value )
								)
							}
						/>
					) }
				</SettingField>
			</div>
		</Card>
	);
}
