import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Badge, Button, Dialog, Icon } from '../../ui';
import FormPost from '../FormPost';
import { advantages, PRICING_URL } from './advantages';

/**
 * The "Advantages of Consentinel Cloud" button and the dialog it opens. The
 * Cloud screen shows it only while this site is not connected: The plugin
 * cannot tell which plan a connected site is on, so it never pitches an
 * upgrade to someone who may already pay. Its words live in advantages.js.
 *
 * @param {Object}  props
 * @param {string}  props.action   Form action for Connect (admin-post.php).
 * @param {Object}  props.fields   Connect's hidden fields, nonce included.
 * @param {boolean} props.disabled Another request is in flight.
 */
export default function Advantages( { action, fields, disabled } ) {
	const [ open, setOpen ] = useState( false );
	const words = advantages();
	const title = __(
		'Advantages of Consentinel Cloud',
		'consentinel-cookie-consent'
	);

	return (
		<>
			<Button icon="bridge" onClick={ () => setOpen( true ) }>
				{ title }
			</Button>
			<Dialog
				open={ open }
				onClose={ () => setOpen( false ) }
				title={ title }
				description={ words.intro }
				size="lg"
				footer={
					<>
						<Button
							href={ PRICING_URL }
							target="_blank"
							rel="noopener noreferrer"
							iconRight="external"
						>
							{ __(
								'See Plans and Pricing',
								'consentinel-cookie-consent'
							) }
						</Button>
						<FormPost
							action={ action }
							fields={ fields }
							variant="primary"
							disabled={ disabled }
							label={ __(
								'Connect to Consentinel Cloud',
								'consentinel-cookie-consent'
							) }
						/>
					</>
				}
			>
				<div className="cn-advantages">
					<ul className="cn-advantages__featured">
						{ words.featured.map( ( item ) => (
							<li
								key={ item.title }
								className="cn-advantages__feature"
							>
								<div className="cn-advantages__feature-head">
									<span className="cn-advantages__icon">
										<Icon name={ item.icon } size={ 22 } />
									</span>
									<h3 className="cn-advantages__title">
										{ item.title }
									</h3>
									<Badge tone="neutral">{ item.plan }</Badge>
								</div>
								<p className="cn-advantages__body">
									{ item.body }
								</p>
							</li>
						) ) }
					</ul>
					{ words.groups.map( ( group ) => (
						<section
							key={ group.title }
							className="cn-advantages__group"
						>
							<h3 className="cn-eyebrow">{ group.title }</h3>
							<ul className="cn-advantages__list">
								{ group.items.map( ( item ) => (
									<li key={ item.title }>
										<strong className="cn-advantages__title">
											{ item.title }
										</strong>
										<p className="cn-advantages__body">
											{ item.body }
										</p>
									</li>
								) ) }
							</ul>
						</section>
					) ) }
					<p className="cn-muted">
						{ __(
							'Compliance tooling, not legal advice.',
							'consentinel-cookie-consent'
						) }
					</p>
				</div>
			</Dialog>
		</>
	);
}
