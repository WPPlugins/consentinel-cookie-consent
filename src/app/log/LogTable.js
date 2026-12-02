import { Fragment } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { InfoTip, useUid } from '../../ui';
import { choiceParts, gpcPair, shortHash } from './model';

/**
 * The consent records, newest first. A real table in a focusable, labeled
 * region that scrolls sideways at narrow widths.
 *
 * Each choice is a mark and a category ("✓ analytics"), the mark colored
 * green or red. The color only repeats what the mark says, so nothing relies
 * on color alone. Each GPC cell reads "header / signal" with a dash for NULL,
 * and the column header's info tooltip says what that means.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.rows  `rows` from `GET /admin/log`.
 * @param {number}        props.page  Current page.
 * @param {number}        props.pages Page count.
 */
export default function LogTable( { rows, page, pages } ) {
	const id = useUid( 'cn-log-table' );
	const captionId = `${ id }-caption`;

	return (
		<>
			<div
				className="cn-log-wrap"
				role="region"
				aria-labelledby={ captionId }
				// A scrollable region must be reachable by keyboard.

				tabIndex={ 0 }
			>
				<table className="cn-table cn-log-table">
					<caption id={ captionId } className="cn-visually-hidden">
						{ __( 'Consent Log', 'consentinel-cookie-consent' ) }
						{ pages > 1 &&
							' — ' +
								sprintf(
									/* translators: 1: current page, 2: number of pages */
									__(
										'Page %1$d of %2$d',
										'consentinel-cookie-consent'
									),
									page,
									pages
								) }
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{ __(
									'When (UTC)',
									'consentinel-cookie-consent'
								) }
							</th>
							<th scope="col">
								{ __( 'Region', 'consentinel-cookie-consent' ) }
							</th>
							<th scope="col">
								{ __( 'Method', 'consentinel-cookie-consent' ) }
							</th>
							<th scope="col">
								{ __(
									'Choices',
									'consentinel-cookie-consent'
								) }
							</th>
							<th scope="col">
								<span className="cn-log-th-tip">
									{ __(
										'GPC',
										'consentinel-cookie-consent'
									) }
									<InfoTip
										label={ __(
											'About the GPC column',
											'consentinel-cookie-consent'
										) }
									>
										{ __(
											'Global Privacy Control (GPC) is a browser setting a visitor turns on to ask websites not to sell or share their personal data.',
											'consentinel-cookie-consent'
										) }{ ' ' }
										{ __(
											'Each cell shows two readings: The GPC header sent with the request, then the GPC signal the page read in the browser.',
											'consentinel-cookie-consent'
										) }{ ' ' }
										{ __(
											'1 means GPC was on, 0 means it was not, and a dash means it was not recorded.',
											'consentinel-cookie-consent'
										) }
									</InfoTip>
								</span>
							</th>
							<th scope="col">
								{ __(
									'IP Hash',
									'consentinel-cookie-consent'
								) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( row ) => (
							<tr key={ row.id }>
								<td>{ row.created_at }</td>
								<td>
									<code>{ row.jurisdiction }</code>
								</td>
								<td>
									<code>{ row.method }</code>
								</td>
								<td>
									{ choiceParts( row.choices ).map(
										( part, i ) => (
											<Fragment key={ part.category }>
												{ i > 0 && ' · ' }
												<span
													className={
														part.on
															? 'cn-choice cn-choice--on'
															: 'cn-choice cn-choice--off'
													}
												>
													{ part.on ? '✓' : '✗' }
												</span>{ ' ' }
												{ part.category }
											</Fragment>
										)
									) }
								</td>
								<td>
									<code>{ gpcPair( row ) }</code>
								</td>
								<td>
									<code>{ shortHash( row.ip_hash ) }</code>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
		</>
	);
}
