import { __ } from '@wordpress/i18n';
import { Button, Spinner } from '../../ui';

/**
 * The scan buttons. While a request runs both are disabled and a spinner with
 * a status line shows; the line is a live region, so the wait is announced.
 * Both buttons show on a bridged site too (ruling R25): The legacy screen
 * rendered Re-verify unconditionally, and the bridged copy refers to it.
 *
 * @param {Object}                 props
 * @param {string}                 props.label    The scan button's label (`scanButton`, composed in PHP).
 * @param {'full'|'live'|null}     props.running  The scan in flight, if any.
 * @param {boolean}                props.disabled Another request is in flight.
 * @param {(mode: string) => void} props.onRun    Starts a scan.
 */
export default function ScanActions( { label, running, disabled, onRun } ) {
	const busy = !! running;
	return (
		<div className="cn-scan-actions" aria-busy={ busy }>
			<Button
				type="button"
				variant="primary"
				icon="radar"
				disabled={ disabled || busy }
				onClick={ () => onRun( 'full' ) }
			>
				{ label }
			</Button>
			<Button
				type="button"
				disabled={ disabled || busy }
				onClick={ () => onRun( 'live' ) }
			>
				{ __(
					'Re-verify only (skip source scan)',
					'consentinel-cookie-consent'
				) }
			</Button>
			<span className="cn-scan-actions__status" role="status">
				{ busy && (
					<>
						<Spinner size={ 16 } />
						<span>
							{ 'live' === running
								? __(
										'Running the live check…',
										'consentinel-cookie-consent'
									)
								: __(
										'Running the scan…',
										'consentinel-cookie-consent'
									) }
						</span>
					</>
				) }
			</span>
		</div>
	);
}
