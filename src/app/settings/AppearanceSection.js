import { __ } from '@wordpress/i18n';
import { Card, Field, Input, Select } from '../../ui';
import { BannerGlyph } from './glyphs';
import { colorValue, numberInput } from './model';
import {
	GroupedField,
	SegmentedField,
	SettingField,
	SettingGroup,
} from './controls';

/**
 * A color setting: The native color input, labeled, with optional help.
 *
 * @param {Object}                props
 * @param {string}                props.label    Visible label.
 * @param {string}                props.hint     Help text, optional.
 * @param {string}                props.value    Stored hex.
 * @param {(hex: string) => void} props.onChange Receives the hex.
 */
function ColorField( { label, hint, value, onChange } ) {
	return (
		<SettingField label={ label } hint={ hint }>
			{ ( id, describedBy ) => (
				<Input
					id={ id }
					type="color"
					className="cn-input--color"
					aria-describedby={ describedBy }
					value={ colorValue( value ) }
					onChange={ ( e ) => onChange( e.target.value ) }
				/>
			) }
		</SettingField>
	);
}

/**
 * A pixel value with today's bounds (the sanitizer clamps to the same). It sits
 * in a SettingGroup and is named by the group's legend plus its own label
 * ("Font size Title"), since "Title" alone is also the banner title's label.
 *
 * @param {Object}                           props
 * @param {string}                           props.legendId SettingGroup's legend id.
 * @param {string}                           props.label    Visible label.
 * @param {number}                           props.min      Lowest value.
 * @param {number}                           props.max      Highest value.
 * @param {number}                           props.value    Draft value.
 * @param {(value: (number|string)) => void} props.onChange Receives the draft value.
 */
function PixelField( { legendId, label, min, max, value, onChange } ) {
	return (
		<GroupedField
			legendId={ legendId }
			label={ label }
			className="cn-field--pixel"
		>
			{ ( id, labelIds ) => (
				<Input
					id={ id }
					aria-labelledby={ labelIds }
					type="number"
					min={ min }
					max={ max }
					step={ 1 }
					required
					suffix="px"
					value={ value }
					onChange={ ( e ) =>
						onChange( numberInput( e.target.value ) )
					}
				/>
			) }
		</GroupedField>
	);
}

/**
 * Appearance: Layout, position and box alignment as pictures (as in
 * Consentinel Cloud), then the five colors, font, sizes, radii and button
 * text.
 *
 * @param {Object}                                props
 * @param {Object}                                props.draft   Draft settings.
 * @param {Object}                                props.options `state.options`.
 * @param {(key: string, value: unknown) => void} props.set     ( key, value ).
 */
export default function AppearanceSection( { draft, options, set } ) {
	const presets = options.fontPresets || {};
	const fonts = Object.keys( presets ).map( ( value ) => ( {
		value,
		label: presets[ value ],
	} ) );
	const layouts = [
		{
			value: 'bar',
			label: __( 'Full-Width Bar', 'consentinel-cookie-consent' ),
			glyph: <BannerGlyph name="bar" />,
		},
		{
			value: 'box',
			label: __( 'Corner Box', 'consentinel-cookie-consent' ),
			glyph: <BannerGlyph name="box" />,
		},
	];
	const positions = [
		{
			value: 'top',
			label: __( 'Top', 'consentinel-cookie-consent' ),
			glyph: <BannerGlyph name="top" />,
		},
		{
			value: 'bottom',
			label: __( 'Bottom', 'consentinel-cookie-consent' ),
			glyph: <BannerGlyph name="bottom" />,
		},
	];
	const aligns = [
		{
			value: 'left',
			label: __( 'Left', 'consentinel-cookie-consent' ),
			glyph: <BannerGlyph name="left" />,
		},
		{
			value: 'center',
			label: __( 'Center', 'consentinel-cookie-consent' ),
			glyph: <BannerGlyph name="center" />,
		},
		{
			value: 'right',
			label: __( 'Right', 'consentinel-cookie-consent' ),
			glyph: <BannerGlyph name="right" />,
		},
	];

	return (
		<Card title={ __( 'Appearance', 'consentinel-cookie-consent' ) }>
			<div className="cn-stack-lg">
				{ /* Three picture groups in one row, as in Consentinel Cloud's
				   customizer. Align (box) always shows, as there. */ }
				<div className="cn-banner-place">
					<SegmentedField
						label={ __( 'Layout', 'consentinel-cookie-consent' ) }
						value={ draft.banner_layout }
						onChange={ ( value ) => set( 'banner_layout', value ) }
						options={ layouts }
					/>
					<SegmentedField
						label={ __( 'Position', 'consentinel-cookie-consent' ) }
						value={ draft.banner_position }
						onChange={ ( value ) =>
							set( 'banner_position', value )
						}
						options={ positions }
					/>
					<SegmentedField
						label={ __(
							'Align (Box)',
							'consentinel-cookie-consent'
						) }
						value={ draft.banner_box_align }
						onChange={ ( value ) =>
							set( 'banner_box_align', value )
						}
						options={ aligns }
					/>
				</div>

				<div className="cn-grid-2">
					<ColorField
						label={ __(
							'Accent Color',
							'consentinel-cookie-consent'
						) }
						hint={ __(
							'Links and the primary "Accept all" button.',
							'consentinel-cookie-consent'
						) }
						value={ draft.accent_color }
						onChange={ ( value ) => set( 'accent_color', value ) }
					/>
					<ColorField
						label={ __(
							'Background Color',
							'consentinel-cookie-consent'
						) }
						value={ draft.banner_bg_color }
						onChange={ ( value ) =>
							set( 'banner_bg_color', value )
						}
					/>
					<ColorField
						label={ __(
							'Border Color',
							'consentinel-cookie-consent'
						) }
						hint={ __(
							'Banner edge, and the outline of the "Decline" / "Preferences" buttons.',
							'consentinel-cookie-consent'
						) }
						value={ draft.banner_border_color }
						onChange={ ( value ) =>
							set( 'banner_border_color', value )
						}
					/>
					<ColorField
						label={ __(
							'Title Color',
							'consentinel-cookie-consent'
						) }
						value={ draft.banner_title_color }
						onChange={ ( value ) =>
							set( 'banner_title_color', value )
						}
					/>
					<ColorField
						label={ __(
							'Text Color',
							'consentinel-cookie-consent'
						) }
						hint={ __(
							'The message, the × close button and the secondary button labels. Use a light color on a dark background.',
							'consentinel-cookie-consent'
						) }
						value={ draft.banner_text_color }
						onChange={ ( value ) =>
							set( 'banner_text_color', value )
						}
					/>
				</div>

				<SettingField
					label={ __( 'Font Family', 'consentinel-cookie-consent' ) }
					hint={ __(
						'The banner uses its own font so it looks the same everywhere. Choose "Inherit from theme" to use your site’s font.',
						'consentinel-cookie-consent'
					) }
				>
					{ ( id, describedBy ) => (
						<Select
							id={ id }
							aria-describedby={ describedBy }
							options={ fonts }
							value={ draft.banner_font }
							onChange={ ( value ) =>
								set( 'banner_font', value )
							}
						/>
					) }
				</SettingField>
				{ 'custom' === draft.banner_font && (
					// The custom stack's label is the preset that reveals it.
					<Field label={ presets.custom }>
						{ ( id ) => (
							<Input
								id={ id }
								value={ draft.banner_font_custom }
								placeholder='"Poppins", sans-serif'
								onChange={ ( e ) =>
									set( 'banner_font_custom', e.target.value )
								}
							/>
						) }
					</Field>
				) }

				<SettingGroup
					label={ __( 'Font Size', 'consentinel-cookie-consent' ) }
					className="cn-setting-controls--pixels"
				>
					{ ( legendId ) => (
						<>
							<PixelField
								legendId={ legendId }
								label={ __(
									'Body',
									'consentinel-cookie-consent'
								) }
								min={ 11 }
								max={ 24 }
								value={ draft.banner_font_size }
								onChange={ ( value ) =>
									set( 'banner_font_size', value )
								}
							/>
							<PixelField
								legendId={ legendId }
								label={ __(
									'Title',
									'consentinel-cookie-consent'
								) }
								min={ 14 }
								max={ 40 }
								value={ draft.banner_title_size }
								onChange={ ( value ) =>
									set( 'banner_title_size', value )
								}
							/>
						</>
					) }
				</SettingGroup>

				<SettingGroup
					label={ __(
						'Corner Radius',
						'consentinel-cookie-consent'
					) }
					className="cn-setting-controls--pixels"
				>
					{ ( legendId ) => (
						<>
							<PixelField
								legendId={ legendId }
								label={ __(
									'Banner / Card',
									'consentinel-cookie-consent'
								) }
								min={ 0 }
								max={ 40 }
								value={ draft.banner_radius }
								onChange={ ( value ) =>
									set( 'banner_radius', value )
								}
							/>
							<PixelField
								legendId={ legendId }
								label={ __(
									'Buttons',
									'consentinel-cookie-consent'
								) }
								min={ 0 }
								max={ 40 }
								value={ draft.banner_button_radius }
								onChange={ ( value ) =>
									set( 'banner_button_radius', value )
								}
							/>
						</>
					) }
				</SettingGroup>

				<SegmentedField
					label={ __( 'Button Text', 'consentinel-cookie-consent' ) }
					value={ draft.banner_button_case }
					onChange={ ( value ) => set( 'banner_button_case', value ) }
					options={ [
						{
							value: 'none',
							label: __( 'Normal', 'consentinel-cookie-consent' ),
						},
						{
							value: 'uppercase',
							label: __(
								'UPPERCASE',
								'consentinel-cookie-consent'
							),
						},
					] }
				/>

				<p className="cn-muted">
					{ __(
						'The banner keeps its own styling, so your theme and page builder cannot change how it looks. Use the controls above to match your brand.',
						'consentinel-cookie-consent'
					) }
				</p>
			</div>
		</Card>
	);
}
