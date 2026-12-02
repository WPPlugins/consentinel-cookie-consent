import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Select, useUid } from '../../ui';
import { badgeTone } from '../overview';
import {
	CATEGORY_SLUGS,
	foundInParts,
	hasStatusColumn,
	managedParts,
	optionList,
	pagePreview,
} from './model';

/**
 * The category select wears the category chip color: the wrapper carries the
 * `.cn-category--<cat>` modifier (the shared color triple) and the select
 * inside inherits it. An unknown category stays a plain select.
 *
 * @param {string} category Current category slug.
 * @return {string|undefined} Class names.
 */
function chipClass( category ) {
	return CATEGORY_SLUGS.includes( category )
		? `cn-scan-select cn-category--${ category }`
		: undefined;
}

/**
 * A Cloud-managed value, read-only, in place of a select. The label and the
 * "managed by Cloud" tag (or "not gated by Cloud") are composed in PHP.
 *
 * @param {Object} props
 * @param {Object} props.value `{ variant, label, tag }`.
 */
function ManagedValue( { value } ) {
	const { category } = managedParts( value.variant );
	return (
		<>
			{ category ? (
				<span className={ `cn-category cn-category--${ category }` }>
					{ value.label }
				</span>
			) : (
				<Badge>{ value.label }</Badge>
			) }
			<span className="cn-scan-managed__tag">· { value.tag }</span>
		</>
	);
}

/**
 * The pages a tracker loaded on: The first few, then a "+N more" button that
 * shows the rest (and "Show fewer" to fold them again).
 *
 * @param {Object}   props
 * @param {string[]} props.pages Page labels from the live check.
 */
function LivePages( { pages } ) {
	const [ open, setOpen ] = useState( false );
	const { shown, hidden } = pagePreview( pages );
	const listed = open ? shown.concat( hidden ) : shown;
	return (
		<div className="cn-scan-note">
			{ __( 'on:', 'consentinel-cookie-consent' ) }{ ' ' }
			{ listed.join( ', ' ) }
			{ hidden.length > 0 && (
				<>
					{ ' ' }
					<button
						type="button"
						className="cn-scan-more"
						aria-expanded={ open }
						onClick={ () => setOpen( ! open ) }
					>
						{ open
							? __( 'Show fewer', 'consentinel-cookie-consent' )
							: sprintf(
									/* translators: %d: number of further pages */
									__(
										'+%d more',
										'consentinel-cookie-consent'
									),
									hidden.length
								) }
					</button>
				</>
			) }
		</div>
	);
}

/**
 * The tracker table. The vendor sits under the tracker's name rather than in
 * a column of its own. The Status column shows only when the rows carry a
 * status (a bridged site's rows do not); Category and Blocking mode are
 * selects, or read-only managed pills when Cloud owns them. The table scrolls
 * sideways inside its own region, never the page.
 *
 * @param {Object}                                        props
 * @param {Array<Object>}                                 props.rows       `rows` from the payload.
 * @param {Object}                                        props.categories `categories` from the payload.
 * @param {Object}                                        props.modes      `modes` from the payload.
 * @param {{overrides: Object, modes: Object}}            props.table      Current editable state.
 * @param {(kind: string, id: string, v: string) => void} props.onChange   Receives an edit.
 * @param {boolean}                                       props.disabled   A request is in flight.
 */
export default function TrackerTable( {
	rows,
	categories,
	modes,
	table,
	onChange,
	disabled,
} ) {
	const id = useUid( 'cn-scan-table' );
	const captionId = `${ id }-caption`;
	const showStatus = hasStatusColumn( rows );
	const categoryOptions = optionList( categories );
	const modeOptions = optionList( modes );

	return (
		<div
			className="cn-scan-table-wrap"
			role="region"
			aria-labelledby={ captionId }
			// A scrollable region must be reachable by keyboard.

			tabIndex={ 0 }
		>
			<table className="cn-table cn-scan-table">
				<caption id={ captionId } className="cn-visually-hidden">
					{ __(
						'Trackers detected in your theme and plugins',
						'consentinel-cookie-consent'
					) }
				</caption>
				<thead>
					<tr>
						<th scope="col">
							{ __( 'Tracker', 'consentinel-cookie-consent' ) }
						</th>
						{ showStatus && (
							<th scope="col">
								{ __( 'Status', 'consentinel-cookie-consent' ) }
							</th>
						) }
						<th scope="col">
							{ __( 'Category', 'consentinel-cookie-consent' ) }
						</th>
						<th scope="col">
							{ __(
								'Blocking Mode',
								'consentinel-cookie-consent'
							) }
						</th>
						<th scope="col">
							{ __(
								'Personal Data',
								'consentinel-cookie-consent'
							) }
						</th>
						<th scope="col">
							{ __( 'Found In', 'consentinel-cookie-consent' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ rows.map( ( row ) => {
						const category = table.overrides[ row.id ];
						const mode = table.modes[ row.id ];
						return (
							<tr key={ row.id }>
								<td className="cn-scan-col--tracker">
									<strong>{ row.name }</strong>
									{ row.vendor && (
										<div className="cn-scan-vendor">
											{ row.vendor }
										</div>
									) }
									{ row.risk && (
										<div
											className={ `cn-scan-risk cn-scan-risk--${ row.risk.level }` }
										>
											{ row.risk.label }
										</div>
									) }
								</td>
								{ showStatus && (
									<td>
										{ row.status && (
											<Badge
												tone={ badgeTone(
													row.status.tone
												) }
												dot
											>
												{ row.status.label }
											</Badge>
										) }
										{ row.liveOn &&
											row.liveOn.length > 0 && (
												<LivePages
													pages={ row.liveOn }
												/>
											) }
									</td>
								) }
								<td className="cn-scan-col--category">
									{ row.categoryManaged ? (
										<ManagedValue
											value={ row.categoryManaged }
										/>
									) : (
										<Select
											className={ chipClass( category ) }
											aria-label={ sprintf(
												/* translators: %s: tracker name, e.g. "Google Analytics" */
												__(
													'Category for %s',
													'consentinel-cookie-consent'
												),
												row.name
											) }
											options={ categoryOptions }
											value={ category }
											disabled={ disabled }
											onChange={ ( value ) =>
												onChange(
													'overrides',
													row.id,
													value
												)
											}
										/>
									) }
								</td>
								<td className="cn-scan-col--mode">
									{ row.modeManaged ? (
										<ManagedValue
											value={ row.modeManaged }
										/>
									) : (
										<>
											<Select
												className={
													row.notes.includes(
														'not_enforced'
													)
														? 'is-inert'
														: undefined
												}
												aria-label={ sprintf(
													/* translators: %s: tracker name, e.g. "Google Analytics" */
													__(
														'Blocking mode for %s',
														'consentinel-cookie-consent'
													),
													row.name
												) }
												options={ modeOptions }
												value={ mode }
												disabled={ disabled }
												onChange={ ( value ) =>
													onChange(
														'modes',
														row.id,
														value
													)
												}
											/>
											{ row.notes.includes(
												'not_enforced'
											) && (
												<div className="cn-scan-note cn-scan-note--warn">
													{ __(
														'Not enforced — tracker blocking is off',
														'consentinel-cookie-consent'
													) }
												</div>
											) }
											{ ! row.notes.includes(
												'not_enforced'
											) &&
												row.notes.includes(
													'tag_only'
												) && (
													<div className="cn-scan-note">
														{ __(
															'Tag-only — no runtime domain to block',
															'consentinel-cookie-consent'
														) }
													</div>
												) }
										</>
									) }
								</td>
								<td>{ row.personalData }</td>
								<td className="cn-scan-col--found">
									{ ( row.foundIn || [] ).map( ( entry ) => {
										const { label, rest } =
											foundInParts( entry );
										return (
											<div key={ entry }>
												<strong>{ label }</strong>
												{ rest }
											</div>
										);
									} ) }
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
		</div>
	);
}
