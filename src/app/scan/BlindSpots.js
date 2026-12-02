import { Button, Notice } from '../../ui';
import { safeHref } from '../safe-href';

/**
 * The site-specific blind spots, one Notice each, in the payload's order and
 * tone. Titles and bodies are composed in PHP; a body can hold several
 * paragraphs, separated by a blank line. An action is a link to Cloud, so it
 * opens in a new tab.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.spots `blindSpots` from the scan payload.
 */
export default function BlindSpots( { spots } ) {
	if ( ! spots || ! spots.length ) {
		return null;
	}
	return (
		<>
			{ spots.map( ( spot ) => (
				<Notice
					key={ spot.id }
					tone={ spot.tone }
					title={ spot.title }
					actions={
						spot.action && safeHref( spot.action.url ) ? (
							<Button
								size="sm"
								href={ safeHref( spot.action.url ) }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ spot.action.label }
							</Button>
						) : undefined
					}
				>
					{ String( spot.body || '' )
						.split( '\n\n' )
						.map( ( paragraph, index ) => (
							<p
								// A static, ordered list of paragraphs.

								key={ index }
								className="cn-scan-para"
							>
								{ paragraph }
							</p>
						) ) }
				</Notice>
			) ) }
		</>
	);
}
