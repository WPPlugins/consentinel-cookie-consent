import { __ } from '@wordpress/i18n';
import { Badge, Button, Card, Icon } from '../../ui';
import { badgeTone, cardIcon } from '../overview';
import { safeHref } from '../safe-href';

/**
 * The landing page: one card per Admin_View::overview() entry. Every string on
 * a card is composed and translated server-side and rendered here as plain
 * text; nothing is reworded or computed in JS.
 *
 * @param {Object}                                                                    root0
 * @param {Object}                                                                    root0.state    App state (bootstrap copy).
 * @param {(target: {view: string}, options?: {anchor?: string}) => Promise<boolean>} root0.navigate App navigate().
 */
export default function Overview( { state, navigate } ) {
	const cards = ( state.overview && state.overview.cards ) || [];

	return (
		<>
			<div className="cn-page-head">
				<div>
					<p className="cn-eyebrow">
						{ __( 'Consentinel', 'consentinel-cookie-consent' ) }
					</p>
					<h1 className="cn-page-title cn-overview-title">
						{ __( 'Overview', 'consentinel-cookie-consent' ) }
					</h1>
				</div>
			</div>

			<ul className="cn-overview-grid">
				{ cards.map( ( card ) => (
					<li key={ card.id } className="cn-overview-item">
						<Card className="cn-overview-card">
							<div className="cn-overview-card__head">
								{ cardIcon( card.id ) && (
									<span className="cn-overview-card__icon">
										<Icon
											name={ cardIcon( card.id ) }
											size={ 22 }
										/>
									</span>
								) }
								<h2 className="cn-eyebrow cn-overview-card__eyebrow">
									{ card.eyebrow }
								</h2>
							</div>
							<p className="cn-overview-card__value">
								<Badge tone={ badgeTone( card.tone ) } dot>
									{ card.value }
								</Badge>
							</p>
							<p className="cn-overview-card__detail">
								{ card.detail }
							</p>
							{ safeHref( card.href ) ? (
								// A card whose records live in Consentinel Cloud
								// opens them there, in a new tab.
								<Button
									variant="secondary"
									size="sm"
									className="cn-overview-card__link"
									href={ safeHref( card.href ) }
									target="_blank"
									rel="noopener noreferrer"
									iconRight="external"
								>
									{ card.link }
									<span className="cn-visually-hidden">
										{ __(
											'(opens in a new tab)',
											'consentinel-cookie-consent'
										) }
									</span>
								</Button>
							) : (
								<Button
									variant="secondary"
									size="sm"
									className="cn-overview-card__link"
									iconRight="arrowRight"
									onClick={ () =>
										navigate(
											{ view: card.view },
											{ anchor: card.anchor }
										)
									}
								>
									{ card.link }
								</Button>
							) }
						</Card>
					</li>
				) ) }
			</ul>

			<p className="cn-muted cn-mt-12">
				{ __(
					'Compliance tooling, not legal advice.',
					'consentinel-cookie-consent'
				) }
			</p>
		</>
	);
}
