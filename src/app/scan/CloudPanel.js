import { Button, Card, Stat } from '../../ui';
import { safeHref } from '../safe-href';
import { verdictSlug } from './model';

/**
 * Cloud's deep-crawl verdict, at the top of a bridged Scan screen. Every
 * sentence and number is Cloud's, composed in PHP (Admin_View::cloud_panel()):
 * The verdict title and blurb are echoed, never mapped here, because those
 * strings are legally load-bearing.
 *
 * @param {Object} props
 * @param {Object} props.panel `cloudPanel` from the scan payload.
 */
export default function CloudPanel( { panel } ) {
	const slug = verdictSlug( panel.verdict );
	const action = panel.action || {};
	const actionUrl = safeHref( action.url );
	return (
		<Card className="cn-scan-cloud">
			<h2 className="cn-eyebrow">{ panel.eyebrow }</h2>
			{ panel.empty ? (
				<p className="cn-scan-cloud__empty">{ panel.empty }</p>
			) : (
				<>
					<h3
						className={
							'cn-scan-verdict' +
							( slug ? ` cn-scan-verdict--${ slug }` : '' )
						}
					>
						{ panel.title }
					</h3>
					<p className="cn-scan-cloud__blurb">{ panel.blurb }</p>
					<div className="cn-stats">
						{ ( panel.stats || [] ).map( ( stat ) => (
							<Stat
								key={ stat.key }
								label={ stat.label }
								value={ stat.value }
							/>
						) ) }
					</div>
					{ panel.meta && (
						<p className="cn-muted cn-scan-cloud__meta">
							{ panel.meta }
						</p>
					) }
				</>
			) }
			<div className="cn-scan-cloud__actions">
				{ actionUrl && (
					<Button
						variant="primary"
						href={ actionUrl }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ action.label }
					</Button>
				) }
				{ panel.actionNote && (
					<span className="cn-muted">{ panel.actionNote }</span>
				) }
			</div>
			{ panel.disclaimer && (
				<p className="cn-muted cn-scan-cloud__disclaimer">
					{ panel.disclaimer }
				</p>
			) }
		</Card>
	);
}
