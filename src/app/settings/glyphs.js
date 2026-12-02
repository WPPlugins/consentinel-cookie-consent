import { createElement as el } from '@wordpress/element';

/**
 * The banner's shape on a small 20x14 page, one per layout, position and
 * alignment choice. The same geometry as Consentinel Cloud's banner
 * customizer (apps/dashboard/components/banner-customizer.tsx), so a site
 * owner sees the same pictures in both products.
 *
 * These are diagrams of the setting, not pictograms: Each draws the shape the
 * live preview is about to show, in the same place. Each group's pictures are
 * all different; across groups a picture may repeat (Layout's box and Align's
 * center are the same drawing) because the group's label says which question
 * is being answered.
 */
export const BANNER_GLYPHS = {
	bar: { x: 2.4, y: 8.4, width: 15.2, height: 3.2, rx: 1 },
	box: { x: 6.6, y: 7.3, width: 6.8, height: 4.3, rx: 1.2 },
	top: { x: 2.4, y: 2.4, width: 15.2, height: 3.2, rx: 1 },
	bottom: { x: 2.4, y: 8.4, width: 15.2, height: 3.2, rx: 1 },
	left: { x: 2.4, y: 7.3, width: 6.8, height: 4.3, rx: 1.2 },
	center: { x: 6.6, y: 7.3, width: 6.8, height: 4.3, rx: 1.2 },
	right: { x: 10.8, y: 7.3, width: 6.8, height: 4.3, rx: 1.2 },
};

/**
 * One choice's picture. Decorative: The button it sits in carries the name.
 * Written with createElement so the unit tests can import this file.
 *
 * @param {Object} props
 * @param {string} props.name A key of BANNER_GLYPHS.
 */
export function BannerGlyph( { name } ) {
	const shape = BANNER_GLYPHS[ name ];
	return el(
		'svg',
		{
			className: 'cn-banner-glyph',
			viewBox: '0 0 20 14',
			width: 20,
			height: 14,
			'aria-hidden': 'true',
			focusable: 'false',
		},
		el( 'rect', {
			x: 0.6,
			y: 0.6,
			width: 18.8,
			height: 12.8,
			rx: 2,
			fill: 'none',
			stroke: 'currentColor',
			strokeOpacity: 0.3,
			strokeWidth: 1.2,
		} ),
		shape ? el( 'rect', { ...shape, fill: 'currentColor' } ) : null
	);
}
