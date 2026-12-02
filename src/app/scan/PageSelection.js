import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, useUid } from '../../ui';
import { pathOf, splitLabel, toggleSelection } from './model';

/**
 * Which pages the live check reads. The home page is always scanned (a
 * checked, disabled box); the rest come from WordPress's published pages and
 * posts. The list is a fieldset, and Save writes the selection alone, so it
 * never touches unsaved edits in the tracker table.
 *
 * @param {Object}                   props
 * @param {Object}                   props.pages    `pages` from the scan payload.
 * @param {string[]}                 props.selected Current selection.
 * @param {(next: string[]) => void} props.onChange Receives the new selection.
 * @param {boolean}                  props.dirty    Selection differs from the saved one.
 * @param {boolean}                  props.disabled A request is in flight.
 * @param {boolean}                  props.saving   The page save is in flight.
 * @param {() => void}               props.onSave   Saves the selection.
 */
export default function PageSelection( {
	pages,
	selected,
	onChange,
	dirty,
	disabled,
	saving,
	onSave,
} ) {
	const id = useUid( 'cn-scan-pages' );
	const max = pages.max;
	const discovered = pages.discovered;
	// Open at first when the operator already chose pages. Read once: Later
	// saves must not open or close the disclosure under the operator.
	const [ startOpen ] = useState( () => pages.selected.length > 0 );
	const heading = splitLabel(
		sprintf(
			/* translators: 1: number of operator-selected pages, 2: max pages checked per run */
			__(
				'Pages to Scan: Home, %1$d selected, and published pages (up to %2$d)',
				'consentinel-cookie-consent'
			),
			selected.length,
			max
		)
	);
	return (
		<details
			className="cn-disclosure cn-scan-pages"
			open={ startOpen || undefined }
		>
			<summary>
				<span>
					{ heading.label && <strong>{ heading.label }</strong> }
					{ heading.rest }
				</span>
			</summary>
			<p className="cn-muted cn-scan-pages__help">
				{ sprintf(
					/* translators: %1$d: max pages checked per run */
					__(
						'The home page and your published pages and posts are checked automatically, up to %1$d per scan. Select a page below to make sure it is checked first. The check reads page HTML and does not run JavaScript, so tags added by Google Tag Manager will not show.',
						'consentinel-cookie-consent'
					),
					max
				) }
			</p>

			<fieldset className="cn-fieldset cn-scan-pages__set">
				<legend className="cn-visually-hidden">
					{ __( 'Pages to Scan', 'consentinel-cookie-consent' ) }
				</legend>
				<label
					htmlFor={ `${ id }-home` }
					className="cn-scan-pages__item cn-scan-pages__home"
				>
					<input
						id={ `${ id }-home` }
						type="checkbox"
						checked
						disabled
						readOnly
					/>
					<span>
						<strong>
							{ __( 'Home', 'consentinel-cookie-consent' ) }
						</strong>{ ' ' }
						{ pages.home }{ ' ' }
						<em>
							(
							{ __(
								'always scanned',
								'consentinel-cookie-consent'
							) }
							)
						</em>
					</span>
				</label>
				{ discovered.length ? (
					<div className="cn-scan-pages__list">
						{ discovered.map( ( page, index ) => (
							<label
								key={ page.url }
								htmlFor={ `${ id }-${ index }` }
								className="cn-scan-pages__item"
							>
								<input
									id={ `${ id }-${ index }` }
									type="checkbox"
									checked={ selected.includes( page.url ) }
									disabled={ disabled }
									onChange={ ( e ) =>
										onChange(
											toggleSelection(
												discovered,
												selected,
												page.url,
												e.target.checked
											)
										)
									}
								/>
								<span>
									{ page.title }{ ' ' }
									<span className="cn-muted">
										— { pathOf( page.url ) }
									</span>
								</span>
							</label>
						) ) }
					</div>
				) : (
					<p>
						{ __(
							'No published pages or posts found.',
							'consentinel-cookie-consent'
						) }
					</p>
				) }
			</fieldset>

			<div className="cn-scan-pages__save">
				<Button
					type="button"
					loading={ saving }
					disabled={ ! dirty || disabled || saving }
					onClick={ onSave }
				>
					{ __(
						'Save page selection',
						'consentinel-cookie-consent'
					) }
				</Button>
				<span className="cn-muted">{ pages.hint }</span>
			</div>
		</details>
	);
}
