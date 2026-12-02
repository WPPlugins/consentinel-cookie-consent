import {
	createElement as el,
	useCallback,
	useEffect,
	useId,
	useRef,
	useState,
} from '@wordpress/element';

/** The tooltip's width, in pixels (app.css sets the same). */
export const TIP_WIDTH = 280;

/** How long the tooltip waits after the pointer leaves, so it can be reached. */
const CLOSE_DELAY_MS = 200;

/**
 * Where the tooltip goes: 8px below its button, centered on it, and kept 8px
 * inside both edges of the screen.
 *
 * @param {{left:number, width:number, bottom:number}} rect          The button's box.
 * @param {number}                                     viewportWidth Screen width.
 * @return {{top:number, left:number}} Fixed-position coordinates.
 */
export function tipPosition( rect, viewportWidth ) {
	const center = rect.left + rect.width / 2;
	return {
		top: rect.bottom + 8,
		left: Math.max(
			8,
			Math.min( center - TIP_WIDTH / 2, viewportWidth - TIP_WIDTH - 8 )
		),
	};
}

/**
 * An info button that explains something next to it.
 *
 * The text opens on hover, on keyboard focus and on a tap, and is always the
 * button's accessible description, so a screen reader hears it on focus. It
 * stays open while the pointer moves onto it and closes with Escape (WCAG
 * 1.4.13). It is pinned to the screen (`position: fixed`) beside its button,
 * so a scrolling container such as the consent log table cannot clip it; it
 * follows the button when the page or the table scrolls.
 *
 * Written with createElement rather than JSX so the unit tests can import it
 * (the test runner does not compile JSX in .js files).
 *
 * @param {Object}                    props
 * @param {string}                    props.label    The button's accessible name.
 * @param {import("react").ReactNode} props.children The explanation.
 */
export default function InfoTip( { label, children } ) {
	const id = useId();
	const button = useRef( null );
	const timer = useRef( 0 );
	const [ pos, setPos ] = useState( null ); // null: closed.

	const measure = useCallback(
		() =>
			button.current
				? tipPosition(
						button.current.getBoundingClientRect(),
						document.documentElement.clientWidth
					)
				: null,
		[]
	);

	const open = useCallback( () => {
		window.clearTimeout( timer.current );
		setPos( measure() );
	}, [ measure ] );

	const close = useCallback( () => {
		window.clearTimeout( timer.current );
		setPos( null );
	}, [] );

	const closeSoon = useCallback( () => {
		window.clearTimeout( timer.current );
		timer.current = window.setTimeout(
			() => setPos( null ),
			CLOSE_DELAY_MS
		);
	}, [] );

	useEffect( () => {
		if ( ! pos ) {
			return undefined;
		}
		const onKey = ( e ) => {
			if ( 'Escape' === e.key ) {
				close();
			}
		};
		// Follow the button rather than close: Focusing it can itself scroll
		// the table or the page.
		const follow = () => setPos( ( now ) => ( now ? measure() : now ) );
		document.addEventListener( 'keydown', onKey );
		window.addEventListener( 'scroll', follow, true );
		window.addEventListener( 'resize', follow );
		return () => {
			document.removeEventListener( 'keydown', onKey );
			window.removeEventListener( 'scroll', follow, true );
			window.removeEventListener( 'resize', follow );
		};
	}, [ pos, close, measure ] );

	useEffect( () => () => window.clearTimeout( timer.current ), [] );

	return el(
		'span',
		{
			className: 'cn-infotip',
			onMouseEnter: open,
			onMouseLeave: closeSoon,
		},
		el(
			'button',
			{
				ref: button,
				type: 'button',
				className: 'cn-infotip__button',
				'aria-label': label,
				'aria-describedby': id,
				onFocus: open,
				onBlur: close,
				onClick: open,
			},
			el(
				'svg',
				{
					width: 16,
					height: 16,
					viewBox: '0 0 24 24',
					fill: 'none',
					stroke: 'currentColor',
					strokeWidth: 2,
					strokeLinecap: 'round',
					strokeLinejoin: 'round',
					'aria-hidden': 'true',
					focusable: 'false',
				},
				el( 'path', {
					d: 'M12 16v-4M12 8h.01M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z',
				} )
			)
		),
		el(
			'span',
			{
				id,
				role: 'tooltip',
				className: 'cn-infotip__bubble',
				hidden: ! pos,
				style: pos
					? {
							position: 'fixed',
							top: `${ pos.top }px`,
							left: `${ pos.left }px`,
						}
					: { position: 'fixed' },
			},
			children
		)
	);
}
