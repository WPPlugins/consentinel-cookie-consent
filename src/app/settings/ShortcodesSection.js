import { __ } from '@wordpress/i18n';
import { Card } from '../../ui';

/**
 * Elementor's mark: A circle with the "E" of one upright and three bars,
 * drawn here rather than loaded, because the admin loads nothing from outside
 * the plugin.
 */
function ElementorMark() {
	return (
		<svg
			className="cn-integration__icon"
			width="16"
			height="16"
			viewBox="0 0 24 24"
			aria-hidden="true"
			focusable="false"
		>
			<circle cx="12" cy="12" r="12" fill="#92003b" />
			<path
				fill="#fff"
				d="M7.2 6.6h2.4v10.8H7.2zM11.4 6.6h5.4V9h-5.4zM11.4 10.8h5.4v2.4h-5.4zM11.4 15h5.4v2.4h-5.4z"
			/>
		</svg>
	);
}

/**
 * Where else each item exists: A block (class-blocks.php registers all three)
 * and an Elementor widget (elementor-widgets.php, all three). Each badge says
 * where to find them, as a tooltip and for screen readers.
 */
function Integrations() {
	const blockHint = __(
		'Search “Consentinel” in the block inserter.',
		'consentinel-cookie-consent'
	);
	const elementorHint = __(
		'Find them under “Consentinel” in the Elementor panel.',
		'consentinel-cookie-consent'
	);
	return (
		<ul
			className="cn-integrations"
			aria-label={ __(
				'Also available as',
				'consentinel-cookie-consent'
			) }
		>
			<li className="cn-integration" title={ blockHint }>
				<span
					className="dashicons dashicons-block-default"
					aria-hidden="true"
				/>
				{ __( 'Block editor', 'consentinel-cookie-consent' ) }
				<span className="cn-visually-hidden">. { blockHint }</span>
			</li>
			<li className="cn-integration" title={ elementorHint }>
				<ElementorMark />
				{ __( 'Elementor', 'consentinel-cookie-consent' ) }
				<span className="cn-visually-hidden">. { elementorHint }</span>
			</li>
		</ul>
	);
}

/**
 * The shortcode, block and widget reference. No setting lives here, but the
 * Do-Not-Sell placement note is the only in-admin statement of where that
 * California-required link goes. Shortcode names are code, not translated.
 */
export default function ShortcodesSection() {
	return (
		<Card
			title={ __(
				'Shortcodes, Blocks & Widgets',
				'consentinel-cookie-consent'
			) }
			actions={ <Integrations /> }
		>
			<ul className="cn-shortcodes">
				<li>
					<code>[consentinel_preferences]</code>
					<p>
						{ __(
							'Reopens the cookie preferences so visitors can change their choices. Put it in your footer or privacy policy page, because changing your mind must be as easy as consenting (CCPA/CPRA, GDPR).',
							'consentinel-cookie-consent'
						) }
					</p>
				</li>
				<li>
					<code>[consentinel_do_not_sell]</code>
					<p>
						{ __(
							'Shows the "Do Not Sell or Share My Personal Information" link. One click opts the visitor out of analytics, marketing and social trackers.',
							'consentinel-cookie-consent'
						) }
					</p>
					<p className="cn-shortcodes__required">
						{ __(
							'Required for California (CCPA / CPRA): Place it in your site footer on every page. It shows for every visitor, so caching can never hide it from Californians.',
							'consentinel-cookie-consent'
						) }
					</p>
				</li>
				<li>
					<code>
						{ '[consentinel_withdraw label="Withdraw consent"]' }
					</code>
					<p>
						{ __(
							'One click withdraws all consent except strictly necessary. Optional. The label attribute sets the button text.',
							'consentinel-cookie-consent'
						) }
					</p>
				</li>
			</ul>
		</Card>
	);
}
