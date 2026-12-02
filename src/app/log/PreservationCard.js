import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Card, Notice } from '../../ui';
import FormPost from '../FormPost';
import { boot } from '../utils';

/**
 * Litigation preservation. Deliberately shown even when the log is empty: the
 * configuration snapshot is meaningful on its own. The export is a real form
 * post, handled on `admin_init`, which streams the JSON file.
 *
 * @param {Object}  props
 * @param {boolean} props.autoBlockOff `meta.autoBlockOff`: blocking is off.
 */
export default function PreservationCard( { autoBlockOff } ) {
	return (
		<Card
			title={ __(
				'Litigation Preservation',
				'consentinel-cookie-consent'
			) }
		>
			<div className="cn-stack">
				<p className="cn-log-copy">
					{ createInterpolateElement(
						__(
							'Exports a timestamped JSON record of <strong>how this site was configured</strong> to treat trackers right now: compliance mode, whether blocking was actually being enforced, the resolved blocking decision for every tracker, the last scan result, and the consent-log date range. Includes a SHA-256 integrity hash. Intended to be handed to counsel under a litigation hold (CIPA / CCPA).',
							'consentinel-cookie-consent'
						),
						{ strong: <strong /> }
					) }
				</p>
				<p className="cn-log-copy">
					{ createInterpolateElement(
						__(
							'It records <strong>configuration, not observed traffic</strong> — it does not prove which trackers did or did not fire for a given visitor. The file states its own limitations. Consent records themselves are the separate CSV export above. <em>Not legal advice.</em>',
							'consentinel-cookie-consent'
						),
						{ strong: <strong />, em: <em /> }
					) }
				</p>
				{ autoBlockOff && (
					<Notice tone="danger">
						{ createInterpolateElement(
							__(
								'<strong>Heads up before you export:</strong> tracker blocking is currently <strong>OFF</strong>, so no per-tracker blocking mode is being enforced. The export will record that accurately — it will show this site as <em>not</em> blocking. That is the honest state, and it is what the file will say.',
								'consentinel-cookie-consent'
							),
							{ strong: <strong />, em: <em /> }
						) }
					</Notice>
				) }
				<div>
					<FormPost
						action={ boot.pageUrl }
						fields={ {
							consentinel_action: 'export-config',
							_wpnonce: boot.forms?.consentinelSave,
						} }
						download
						variant="primary"
						label={ __(
							'Export configuration snapshot (JSON)',
							'consentinel-cookie-consent'
						) }
					/>
				</div>
			</div>
		</Card>
	);
}
