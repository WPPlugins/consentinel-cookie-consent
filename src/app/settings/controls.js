/**
 * Building blocks shared by the Settings sections: Labeled controls whose
 * help text is tied to them with aria-describedby, the rich-text helper for
 * labels moved from PHP, and the one Save flow (draft, dirty, save bar).
 */
import {
	createInterpolateElement,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Field, Segmented, cx, useUid } from '../../ui';
import { api, errorMessage } from '../../api';
import { afterSave, isDirty, prepareRich, savedSettings } from './model';

/** Tags a PHP-era msgid may carry, mapped to elements. */
const TAGS = {
	strong: <strong />,
	em: <em />,
	code: <code />,
	br: <br />,
	lt: <>{ '<' }</>,
	gt: <>{ '>' }</>,
};

/**
 * Render a translated string that carried markup in PHP (same msgid).
 *
 * @param {string} text Translated string.
 * @return {Object} Element.
 */
export function rich( text ) {
	return createInterpolateElement( prepareRich( text ), TAGS );
}

/**
 * Label + control + help. `children( id, describedBy )` renders the control;
 * the help text gets an id and the control points at it.
 *
 * @param {Object}                                                  props
 * @param {string}                                                  props.label     Visible label.
 * @param {Object}                                                  props.hint      Help text (node), optional.
 * @param {(id: string, describedBy: (string|undefined)) => Object} props.children  ( id, describedBy ) => control.
 * @param {string}                                                  props.className Extra class.
 */
export function SettingField( { label, hint, children, className } ) {
	return (
		<Field label={ label } className={ className }>
			{ ( id ) => {
				const hintId = hint ? `${ id }-hint` : undefined;
				return (
					<>
						{ children( id, hintId ) }
						{ hint && (
							<div id={ hintId } className="cn-field__hint">
								{ hint }
							</div>
						) }
					</>
				);
			} }
		</Field>
	);
}

/**
 * A labeled group of controls: A row the PHP table gave one heading, such as
 * "Font size" over Body and Title. A `<fieldset>` whose `<legend>` is that
 * heading (ruling R23), plus help text tied to the group. When the controls
 * need the legend's id (to put the group into their own names), pass
 * `children` as a function of it.
 *
 * @param {Object}                                props
 * @param {string}                                props.label     Visible group label.
 * @param {Object}                                props.hint      Help text (node), optional.
 * @param {Object|((legendId: string) => Object)} props.children  Controls.
 * @param {string}                                props.className Extra class on the controls row.
 */
export function SettingGroup( { label, hint, children, className } ) {
	const id = useUid( 'cn-group' );
	const legendId = `${ id }-legend`;
	return (
		<fieldset
			className="cn-fieldset"
			aria-describedby={ hint ? `${ id }-hint` : undefined }
		>
			<legend id={ legendId } className="cn-fieldset__legend">
				{ label }
			</legend>
			<div className={ cx( 'cn-setting-controls', className ) }>
				{ 'function' === typeof children
					? children( legendId )
					: children }
			</div>
			{ hint && (
				<div id={ `${ id }-hint` } className="cn-field__hint">
					{ hint }
				</div>
			) }
		</fieldset>
	);
}

/**
 * A labeled input inside a SettingGroup whose label alone would repeat
 * another one on the screen ("Title" is both a font size and the banner's
 * title text). Its accessible name is the group's legend followed by its own
 * visible label, e.g. "Font size Title".
 *
 * @param {Object}                                   props
 * @param {string}                                   props.legendId  SettingGroup's legend id.
 * @param {string}                                   props.label     Visible label.
 * @param {string}                                   props.className Extra class.
 * @param {(id: string, labelIds: string) => Object} props.children  ( id, labelIds ) => control.
 */
export function GroupedField( { legendId, label, className, children } ) {
	const id = useUid( 'cn-grouped' );
	return (
		<div className={ cx( 'cn-field', className ) }>
			<div className="cn-field__head">
				<label
					id={ `${ id }-label` }
					htmlFor={ id }
					className="cn-field__label"
				>
					{ label }
				</label>
			</div>
			{ children( id, `${ legendId } ${ id }-label` ) }
		</div>
	);
}

/**
 * A kit Segmented control with a visible label. The radiogroup's accessible
 * name is the same text as the label shown above it.
 *
 * @param {Object}                  props
 * @param {string}                  props.label    Visible label.
 * @param {Object}                  props.hint     Help text (node), optional.
 * @param {Array}                   props.options  { value, label }.
 * @param {string}                  props.value    Current value.
 * @param {(value: string) => void} props.onChange Receives the value.
 */
export function SegmentedField( { label, hint, options, value, onChange } ) {
	return (
		<SettingGroup label={ label } hint={ hint }>
			<Segmented
				label={ label }
				options={ options }
				value={ value }
				onChange={ onChange }
			/>
		</SettingGroup>
	);
}

/**
 * An on/off setting: Kit switch markup, plus help that is always visible
 * (`help`, tied with aria-describedby) and help behind "About this setting"
 * (`details`, which follows the switch so the switch comes first in the tab
 * order).
 *
 * @param {Object}                props
 * @param {Object}                props.label       Visible label (the switch's name).
 * @param {Object}                props.description Short description, optional.
 * @param {Object}                props.help        Always-visible help, optional.
 * @param {Object}                props.details     Help behind a disclosure, optional.
 * @param {boolean}               props.checked     On.
 * @param {(on: boolean) => void} props.onChange    Receives the new boolean.
 * @param {boolean}               props.disabled    Read-only.
 */
export function SwitchSetting( {
	label,
	description,
	help,
	details,
	checked,
	onChange,
	disabled = false,
} ) {
	const id = useUid( 'cn-switch' );
	const describedBy =
		[ description && `${ id }-desc`, help && `${ id }-help` ]
			.filter( Boolean )
			.join( ' ' ) || undefined;
	return (
		<div className="cn-setting">
			<div
				className={ cx(
					'cn-switch-row',
					'cn-setting__row',
					disabled && 'is-disabled'
				) }
			>
				<div className="cn-switch-row__text">
					<label htmlFor={ id } className="cn-switch-row__label">
						{ label }
					</label>
					{ description && (
						<p
							id={ `${ id }-desc` }
							className="cn-switch-row__desc"
						>
							{ description }
						</p>
					) }
					{ help && (
						<div id={ `${ id }-help` } className="cn-setting__help">
							{ help }
						</div>
					) }
				</div>
				<button
					id={ id }
					type="button"
					role="switch"
					aria-checked={ !! checked }
					aria-describedby={ describedBy }
					disabled={ disabled }
					className={ cx( 'cn-switch', checked && 'is-on' ) }
					onClick={ () => onChange( ! checked ) }
				>
					<span className="cn-switch__thumb" />
				</button>
			</div>
			{ details && (
				<details className="cn-disclosure cn-setting__details">
					<summary>
						{ __(
							'About This Setting',
							'consentinel-cookie-consent'
						) }
					</summary>
					<div className="cn-setting__help">{ details }</div>
				</details>
			) }
		</div>
	);
}

/**
 * Draft, saved copy and the one Save. Shared by the editable and the bridged
 * (locked) Settings views; they differ only in what is sent.
 *
 * @param {Object}                                           args
 * @param {Object}                                           args.initial  Draft to start from (already in draft shape).
 * @param {(draft: Object) => Object}                        args.payload  draft → what POST /admin/settings receives.
 * @param {(settings: Object) => Object}                     args.pick     Response settings → draft shape.
 * @param {(dirty: boolean) => void}                         args.setDirty App's dirty reporter.
 * @param {(update: Object|((s: Object) => Object)) => void} args.setState App's state setter.
 * @param {() => Promise<boolean>}                           args.refresh  The app refresh (useRefreshApp()).
 * @param {Object}                                           args.toast    Kit toast API.
 * @return {Object} { draft, setDraft, saved, dirty, saving, save }.
 */
export function useSettingsSave( {
	initial,
	payload,
	pick,
	setDirty,
	setState,
	refresh,
	toast,
} ) {
	const [ saved, setSaved ] = useState( initial );
	const [ draft, setDraft ] = useState( initial );
	const [ saving, setSaving ] = useState( false );
	// Guards a second submit fired before React re-renders with `saving`.
	const inFlight = useRef( false );
	const dirty = isDirty( draft, saved );

	useEffect( () => {
		setDirty( dirty );
	}, [ dirty, setDirty ] );

	const save = useCallback(
		async ( event ) => {
			if ( event ) {
				event.preventDefault();
			}
			if ( inFlight.current || ! dirty ) {
				return;
			}
			const sent = draft;
			inFlight.current = true;
			setSaving( true );
			try {
				const res = await api.saveSettings( payload( sent ) );
				const settings = savedSettings( res );
				if ( ! settings ) {
					// A 2xx without the stored settings confirmed nothing:
					// Failed save, draft kept, still dirty.
					toast.error(
						__(
							'The server did not confirm that the settings were saved. Your changes are still here.',
							'consentinel-cookie-consent'
						)
					);
					return;
				}
				const stored = pick( settings );
				setSaved( stored );
				setDraft( ( now ) =>
					afterSave( { draft: now, sent, stored } )
				);
				setState( ( s ) => ( {
					...s,
					settings,
					notices: res.notices || s.notices,
					overview: res.overview || s.overview,
				} ) );
				toast.success( __( 'Saved.', 'consentinel-cookie-consent' ) );
				// The save answers with settings, notices and the overview, not
				// the bridge lock. Re-read everything, so the screen re-derives
				// which view it shows from the CURRENT lock: A Cloud-managed view
				// saved on a site that was disconnected meanwhile becomes the
				// full form (and the reverse).
				refresh();
			} catch ( error ) {
				// The draft stays as typed, so the form stays dirty and the
				// unsaved-changes guard stays armed.
				toast.error( errorMessage( error ) );
				// Refused because Cloud took this site over since the screen
				// loaded: Re-read, so the screen shows the Cloud-managed view
				// instead of a form whose every save will be refused.
				if ( error && 'consentinel_locked' === error.code ) {
					refresh();
				}
			} finally {
				inFlight.current = false;
				setSaving( false );
			}
		},
		[ dirty, draft, payload, pick, refresh, setState, toast ]
	);

	return { draft, setDraft, saved, dirty, saving, save };
}

/**
 * The sticky bar at the foot of the form with its one Save. It is the form's
 * submit button, so the browser's own validation (number bounds, URL fields)
 * runs before anything is sent.
 *
 * @param {Object}  props
 * @param {boolean} props.dirty  Something to save.
 * @param {boolean} props.saving Save in flight.
 */
export function SaveBar( { dirty, saving } ) {
	return (
		<div className="cn-savebar">
			<Button
				type="submit"
				variant="primary"
				loading={ saving }
				disabled={ ! dirty || saving }
			>
				{ __( 'Save changes', 'consentinel-cookie-consent' ) }
			</Button>
		</div>
	);
}
