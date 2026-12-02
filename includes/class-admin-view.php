<?php
/**
 * Admin_View — the admin screens' state, as plain data.
 *
 * Every sentence the admin shows that states a FACT about this site (scan
 * results, blind spots, status chips, Cloud state, the log summary, the
 * overview cards) is composed here, in PHP, and handed to the React app as
 * plain translated text. The app lays it out and never composes a claim, so
 * each claim stays next to the conditions that decide it and the tests that
 * pin it. The sentences were moved from the old PHP renderers with the same
 * msgids, placeholders and branch conditions; where one wrapped text in
 * <strong>, <a> or <code>, the plain sentence is returned (a link becomes a
 * `link` / `action` field). test-scan-tab-bridged.php and test-admin-view.php
 * pin them exactly. Nothing here escapes: that happens once, at output.
 *
 * @package Consentinel
 */

namespace Consentinel;

defined( 'ABSPATH' ) || exit;

/**
 * Server-composed state for the Overview, Scan, Log and Cloud screens.
 */
class Admin_View {

	/** The "Run a free Cloud scan" link on the tag-manager blind spot. */
	const CLOUD_SCAN_PROMO_URL = 'https://app.consentinel.co/login?utm_source=wp_plugin&utm_medium=scan_blind_spot&utm_campaign=gtm_container';

	/* ---------- Chips and pills ---------- */

	/**
	 * Scanner::status_for()'s three values as copy an operator can trust.
	 * Same labels and plural rule as the removed Admin::status_chip_html().
	 *
	 * 'dormant' names the page count rather than claiming absence: It means "not
	 * found in the pages this run fetched", never "verified absent".
	 *
	 * @param string $status 'active' | 'dormant' | 'unverified' (any other value
	 *                       falls through to the 'unverified' label).
	 * @param array  $report Scanner::get_report() shape; only
	 *                       'live_pages_scanned' is read.
	 * @return array{label:string, tone:string} tone is 'success'|'neutral'|'warning'.
	 */
	public static function status_chip( string $status, array $report ): array {
		switch ( $status ) {
			case 'active':
				return [
					'label' => __( 'Active', 'consentinel-cookie-consent' ),
					'tone'  => 'success',
				];
			case 'dormant':
				$pages = (int) ( $report['live_pages_scanned'] ?? 0 );
				return [
					'label' => sprintf(
						/* translators: %d: number of pages the live check fetched */
						_n( 'Not seen on the %d page checked', 'Not seen on the %d pages checked', $pages, 'consentinel-cookie-consent' ),
						$pages
					),
					'tone'  => 'neutral',
				];
			default:
				return [
					'label' => __( 'Unverified — no live check has run', 'consentinel-cookie-consent' ),
					'tone'  => 'warning',
				];
		}
	}

	/**
	 * A Cloud-locked value shown read-only, in place of a control. Same content
	 * as the removed Admin::managed_value_html(): The value label plus a
	 * "· managed by Cloud" tag. A null $tag resolves to that default here, so the
	 * attribution claim is composed in PHP like every other.
	 *
	 * @param string      $variant Color modifier, e.g. 'cat-analytics' / 'mode-until'.
	 * @param string      $label   Resolved value label (already localized).
	 * @param string|null $tag     Overrides the "managed by Cloud" tag.
	 * @return array{variant:string, label:string, tag:string}
	 */
	public static function managed_value( string $variant, string $label, ?string $tag = null ): array {
		return [
			'variant' => $variant,
			'label'   => $label,
			'tag'     => null === $tag ? __( 'managed by Cloud', 'consentinel-cookie-consent' ) : $tag,
		];
	}

	/* ---------- Scan ---------- */

	/**
	 * Is the local config-authoring surface locked because Cloud's published
	 * config drives this site? Same predicate as Admin_Service::locked(),
	 * which guards the saves.
	 */
	protected static function locked(): bool {
		return class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked();
	}

	/**
	 * The Scan screen.
	 *
	 * Keys, in the screen's order:
	 *  - `locked`, `scanButton`: Bridged, the button scans source files and does NOT
	 *    chain a live check (Scanner::should_run_live_check()), so it must not
	 *    promise "+ verify". The page-selection hint names the same label.
	 *  - `cloudPanel`: Cloud's crawl verdict, bridged only (see cloud_panel()).
	 *  - `howItWorks`: The "How detection works" paragraphs.
	 *  - `blindSpots`: A list of {id, tone, title, body, action}. `body` paragraphs
	 *    are separated by a blank line ("\n\n").
	 *  - `summary`: The source-scan line, then the live-check line when one ran.
	 *  - `warnings`: Fetch errors, budget-skipped pages, pages over the cap.
	 *  - `pages`: {home, max, discovered, selected, hint}.
	 *  - `tableIntro`: {title, body} above the table, bridged only.
	 *  - `rows`: One per source hit. `status` is null when locked: The column is
	 *    the live-check result, which Cloud's crawl answers instead.
	 *  - `notes`: Below the table, [0] the blocking-mode description, [1] the
	 *    CDN-injection note, [2] the web-font note (both warnings).
	 *  - `empty`: The sentence for a scan that found nothing, else null.
	 *  - `categories`, `modes`: Labels for the selects.
	 *
	 * The "Tracker blocking is OFF" warning is not here: It is global
	 * (Admin_Notices::autoblock_notice()).
	 */
	public static function scan(): array {
		$opts   = Settings::get();
		$report = Scanner::get_report();
		$locked = self::locked();

		$scan_button = $locked
			? __( 'Scan source files', 'consentinel-cookie-consent' )
			: __( 'Scan + Verify', 'consentinel-cookie-consent' );

		$has_hits = ! empty( $report['hits'] );

		return [
			'locked'     => $locked,
			'scanButton' => $scan_button,
			'cloudPanel' => $locked ? self::cloud_panel() : null,
			'howItWorks' => self::how_it_works( $locked ),
			'blindSpots' => self::blind_spots( $report, $locked ),
			'summary'    => self::scan_summary( $report, $locked ),
			'warnings'   => self::scan_warnings( $report ),
			'pages'      => [
				'home'       => home_url( '/' ),
				'max'        => (int) Scanner::MAX_SCAN_URLS,
				'discovered' => Admin_Service::discover_pages(),
				'selected'   => array_values( (array) $opts['scan_urls'] ),
				'hint'       => sprintf(
					/* translators: %s: the label of the scan button above, e.g. "Scan + Verify" */
					__( 'Or just click "%s" — your selection is applied automatically.', 'consentinel-cookie-consent' ),
					$scan_button
				),
			],
			'tableIntro' => ( $has_hits && $locked ) ? [
				'title' => __( 'Tracker Code in This Site’s Theme and Plugins', 'consentinel-cookie-consent' ),
				'body'  => __( 'This list comes from reading the files installed on this server — it shows what tracker code is present, not what visitors received. Consentinel Cloud\'s crawl above measures what actually loaded in a real browser. Neither can see what the other sees: this scan cannot tell you whether a tracker fired, and the crawl cannot see code that never ran.', 'consentinel-cookie-consent' ),
			] : null,
			'rows'       => $has_hits ? self::scan_rows( $report, $opts, $locked ) : [],
			'notes'      => $has_hits ? self::table_notes( $locked ) : [],
			'empty'      => ( ! $has_hits && $report['generated'] )
				? __( 'No known trackers were detected in your active theme or plugins.', 'consentinel-cookie-consent' )
				: null,
			'categories' => self::category_titles(),
			'modes'      => consentinel_blocking_modes(),
		];
	}

	/**
	 * "How detection works". Bridged, the local copy is false in two places
	 * (the local scan no longer feeds the visitor modal, and the source scan no
	 * longer chains a live check), so it has its own two paragraphs.
	 *
	 * @param bool $locked Whether the site is bridged + published.
	 * @return string[]
	 */
	protected static function how_it_works( bool $locked ): array {
		if ( $locked ) {
			return [
				__( 'The scan below looks for known tracker signatures inside the source code of your active theme and plugins. A match means the tracker code is present in a file — it does NOT mean the tracker is actively loading on your pages, and this scan never executes JavaScript, so it cannot tell you what any visitor actually received. What visitors receive is measured by Consentinel Cloud, in the panel above: a real browser across your site, twice, before and after consent. While this site is connected to Cloud, Cloud also builds the visitor preferences modal from its own published configuration — not from this scan.', 'consentinel-cookie-consent' ),
				__( 'The source scan runs automatically once a week and after activation, and you can re-run it any time after changing plugin configs. It no longer chains a local live check while this site is connected to Consentinel Cloud — Cloud\'s crawl above is the measurement that is kept current. "Re-verify only" still forces a local live check on demand if you specifically want one.', 'consentinel-cookie-consent' ),
			];
		}
		return [
			__( 'The scanner looks for known tracker signatures inside the source code of your active theme and plugins. A match means the tracker code is present in a file — it does NOT always mean the tracker is actively loading on your pages. The follow-up live check fetches your home page and other pages on your site and confirms which trackers actually render there; only those are shown to visitors in the preferences modal. It reads server-rendered HTML only and never runs JavaScript, so a tag injected at runtime by Google Tag Manager or a header-snippet plugin stays invisible no matter how many pages it checks — that is why "not seen" below is not the same as "confirmed absent."', 'consentinel-cookie-consent' ),
			__( 'Both steps run automatically once a week and after activation. Source scan also auto-triggers a live check, so you only need one click. Re-run manually any time after changing plugin configs.', 'consentinel-cookie-consent' ),
		];
	}

	/**
	 * Site-specific blind spots from consentinel_blind_spots().
	 *
	 * 'unverified' is SUPPRESSED when locked: The live check no longer runs on a
	 * bridged + published site, so the spot would be a permanent instruction to
	 * click a button that cannot comply, directly beneath Cloud's own verdict.
	 * 'container' is kept: It fires only on a verified-loading tag manager.
	 *
	 * @param array $report Scanner::get_report() shape.
	 * @param bool  $locked Whether the site is bridged + published.
	 * @return array<int, array{id:string, tone:string, title:string, body:string, action:?array}>
	 */
	protected static function blind_spots( array $report, bool $locked ): array {
		$out = [];
		foreach ( consentinel_blind_spots( $report ) as $spot ) {
			if ( $locked && 'unverified' === $spot['id'] ) {
				continue;
			}
			if ( 'unverified' === $spot['id'] ) {
				$out[] = [
					'id'     => 'unverified',
					'tone'   => 'info',
					'title'  => __( 'These results are source-only so far.', 'consentinel-cookie-consent' ),
					'body'   => __( 'The source scan found tracker code in your theme or plugins, but the live check has not run yet — so nothing here is confirmed to actually load for a visitor. Click "Scan + Verify" to check.', 'consentinel-cookie-consent' ),
					'action' => null,
				];
			} elseif ( 'container' === $spot['id'] ) {
				$out[] = [
					'id'     => 'container',
					'tone'   => 'warning',
					'title'  => sprintf(
						/* translators: %s: comma-separated tag manager names, e.g. "Google Tag Manager" */
						__( 'This scan found %s — and cannot see what it loads.', 'consentinel-cookie-consent' ),
						implode( ', ', (array) $spot['trackers'] )
					),
					'body'   => __( 'A tag manager loads its tags from the vendor at runtime, chosen by whoever manages the container. This check reads server HTML and does not execute JavaScript, so those tags are invisible to it — including any that fire before consent. Your tracker list below is therefore incomplete by an amount this scan cannot measure.', 'consentinel-cookie-consent' )
						. "\n\n"
						. __( 'Consentinel Cloud runs a real browser across your site, twice — before and after consent — and reports what actually fires. The free tier covers 100 pages.', 'consentinel-cookie-consent' ),
					'action' => [
						'label' => __( 'Run a free Cloud scan', 'consentinel-cookie-consent' ),
						'url'   => self::CLOUD_SCAN_PROMO_URL,
					],
				];
			}
		}
		return $out;
	}

	/**
	 * The source-scan line, then the live-check line when a live check ran.
	 *
	 * Bridged, the live check no longer runs on its own, so its figures are
	 * frozen at the last run while the source-scan line stays current. That line
	 * names the pause and reports the figures in the past tense.
	 *
	 * @param array $report Scanner::get_report() shape.
	 * @param bool  $locked Whether the site is bridged + published.
	 * @return string[]
	 */
	protected static function scan_summary( array $report, bool $locked ): array {
		$out = [];
		if ( $report['generated'] ) {
			$out[] = sprintf(
				/* translators: 1: time ago, 2: count */
				__( 'Last Source Scan: %1$s ago. Found %2$d tracker(s) in the active theme and plugins.', 'consentinel-cookie-consent' ),
				human_time_diff( $report['generated'] ),
				count( $report['hits'] )
			);
		} else {
			$out[] = __( 'No scan has been run yet.', 'consentinel-cookie-consent' );
		}

		if ( ! empty( $report['live_checked'] ) ) {
			if ( $locked ) {
				$out[] = sprintf(
					/* translators: 1: time ago, 2: tracker count, 3: page count */
					__( 'Last Local Live Check: %1$s ago — paused while this site is connected to Consentinel Cloud, so these figures are frozen at that run and do not describe the site now. It found %2$d tracker(s) loading across %3$d page(s) at the time.', 'consentinel-cookie-consent' ),
					human_time_diff( $report['live_checked'] ),
					count( (array) $report['live_hits'] ),
					(int) $report['live_pages_scanned']
				);
			} else {
				$out[] = sprintf(
					/* translators: 1: time ago, 2: tracker count, 3: page count */
					__( 'Last Live Check: %1$s ago. %2$d tracker(s) verified loading across %3$d page(s).', 'consentinel-cookie-consent' ),
					human_time_diff( $report['live_checked'] ),
					count( (array) $report['live_hits'] ),
					(int) $report['live_pages_scanned']
				);
			}
		}
		return $out;
	}

	/**
	 * Fetch errors, pages the time budget skipped, and pages the cap left out.
	 * Three different facts, each its own sentence, in the renderer's order.
	 *
	 * @param array $report Scanner::get_report() shape.
	 * @return string[]
	 */
	protected static function scan_warnings( array $report ): array {
		$out = [];
		if ( ! empty( $report['live_errors'] ) ) {
			$msgs = [];
			foreach ( (array) $report['live_errors'] as $e ) {
				$msgs[] = $e['url'] . ' — ' . $e['error'];
			}
			$out[] = sprintf(
				/* translators: %s: list of "page — error" */
				__( 'Could not fetch: %s', 'consentinel-cookie-consent' ),
				implode( '; ', $msgs )
			);
		}
		if ( ! empty( $report['live_skipped'] ) ) {
			$labels = (array) $report['live_skipped'];
			$out[]  = sprintf(
				/* translators: 1: number of pages not reached, 2: list of page labels */
				__( '%1$d page(s) not checked — the time budget ran out before reaching: %2$s', 'consentinel-cookie-consent' ),
				count( $labels ),
				implode( ', ', $labels )
			);
		}
		if ( ! empty( $report['live_truncated'] ) ) {
			$out[] = sprintf(
				/* translators: 1: number of pages never added to the scan list, 2: the page cap */
				__( '%1$d additional page(s) on this site were not included in the scan at all — the %2$d-page limit was already full before they were reached. This is different from the time-budget warning above: these pages never had a chance to be checked.', 'consentinel-cookie-consent' ),
				(int) $report['live_truncated'],
				(int) Scanner::MAX_SCAN_URLS
			);
		}
		return $out;
	}

	/**
	 * One row per source hit, with the values the table cells show.
	 *
	 * Bridged, the category and mode are CLOUD's effective values, shown as
	 * managed pills. Absence from Cloud's rules means Cloud enforces nothing for
	 * that tracker ('never'), which is an answer, so it is safe to state; only
	 * the category is genuinely unstated for an unruled tracker, so its pill must
	 * not claim Cloud authored it.
	 *
	 * notes: 'not_enforced' when "Block trackers" is off (no rules are emitted at
	 * all), else 'tag_only' when the tracker has no runtime domain to block.
	 * Local only, same as the renderer.
	 *
	 * @param array $report Scanner::get_report() shape.
	 * @param array $opts   Settings::get().
	 * @param bool  $locked Whether the site is bridged + published.
	 * @return array<int, array>
	 */
	protected static function scan_rows( array $report, array $opts, bool $locked ): array {
		$cats         = self::category_titles();
		$mode_labels  = consentinel_blocking_modes();
		$blocking_off = empty( $opts['auto_block'] );
		$cloud_rules  = $locked ? Bridge::cloud_tracker_rules() : [];
		$domains_map  = consentinel_tracker_domains();
		$risk_map     = consentinel_cipa_risk();

		$rows = [];
		foreach ( $report['hits'] as $hit ) {
			$t       = $hit['tracker'];
			$current = $opts['tracker_overrides'][ $t['id'] ] ?? $t['category'];
			$risk    = $risk_map[ $t['id'] ] ?? '';
			$mode    = $opts['tracker_modes'][ $t['id'] ] ?? consentinel_tracker_default_mode( $t['id'], $current );

			$cloud_category_known = true;
			if ( $locked ) {
				if ( isset( $cloud_rules[ $t['id'] ] ) ) {
					$current = $cloud_rules[ $t['id'] ]['category'];
					$mode    = $cloud_rules[ $t['id'] ]['mode'];
				} else {
					$mode                 = 'never';
					$cloud_category_known = false;
				}
			}

			$status  = Scanner::status_for( $t['id'] );
			$live_on = [];
			if ( ! $locked && 'active' === $status && ! empty( $report['live_locations'][ $t['id'] ] ) ) {
				$live_on = array_values( (array) $report['live_locations'][ $t['id'] ] );
			}

			$notes = [];
			if ( ! $locked ) {
				if ( $blocking_off ) {
					$notes[] = 'not_enforced';
				} elseif ( empty( $domains_map[ $t['id'] ] ) ) {
					$notes[] = 'tag_only';
				}
			}

			$rows[] = [
				'id'              => (string) $t['id'],
				'name'            => (string) $t['name'],
				'vendor'          => (string) $t['vendor'],
				'status'          => $locked ? null : self::status_chip( $status, $report ),
				'category'        => (string) $current,
				'categoryManaged' => $locked
					? self::managed_value(
						'cat-' . $current,
						$cats[ $current ] ?? $current,
						$cloud_category_known ? null : __( 'not gated by Cloud', 'consentinel-cookie-consent' )
					)
					: null,
				'mode'            => (string) $mode,
				'modeManaged'     => $locked ? self::managed_value( 'mode-' . $mode, $mode_labels[ $mode ] ?? $mode ) : null,
				'risk'            => $risk ? [
					'level' => $risk,
					'label' => consentinel_cipa_risk_label( $risk ),
				] : null,
				'personalData'    => (string) $t['data'],
				'foundIn'         => self::found_in( (array) $hit['locations'] ),
				'liveOn'          => $live_on,
				'notes'           => $notes,
			];
		}
		return $rows;
	}

	/**
	 * The "Found in" entries for one tracker, one per line on the Scan screen.
	 *
	 * Plugins collapse into a single "Plugins: a, b" entry, and network plugins
	 * into their own, named by the folder slug the scanner stored. The slug is
	 * used, never the label, because the label is translated ("Extension : %s")
	 * and cannot be parsed. A group of one keeps the scanner's own label. Every
	 * other location (a theme, must-use plugins, rendered HTML) keeps its label,
	 * as does any location without a slug, such as one saved before 0.2.58.
	 * Order follows first appearance; duplicates collapse.
	 *
	 * @param array $locations A hit's `locations`.
	 * @return string[]
	 */
	public static function found_in( array $locations ): array {
		$entries = [];
		$groups  = [];
		foreach ( $locations as $loc ) {
			$kind = $loc['kind'] ?? null;
			$slug = $loc['slug'] ?? null;
			if ( ( 'plugin' === $kind || 'network-plugin' === $kind ) && is_string( $slug ) && '' !== $slug ) {
				if ( ! isset( $groups[ $kind ] ) ) {
					$groups[ $kind ] = [
						'first' => (string) ( $loc['source'] ?? $slug ),
						'slugs' => [],
					];
					$entries[]       = [ 'group' => $kind ];
				}
				$groups[ $kind ]['slugs'][ $slug ] = true;
				continue;
			}
			$entries[] = (string) ( $loc['source'] ?? '' );
		}

		$out = [];
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				$out[] = $entry;
				continue;
			}
			$group = $groups[ $entry['group'] ];
			$slugs = array_keys( $group['slugs'] );
			if ( 1 === count( $slugs ) ) {
				$out[] = $group['first'];
			} elseif ( 'plugin' === $entry['group'] ) {
				/* translators: %s: comma-separated plugin folder names. */
				$out[] = sprintf( __( 'Plugins: %s', 'consentinel-cookie-consent' ), implode( ', ', $slugs ) );
			} else {
				/* translators: %s: comma-separated network plugin folder names. */
				$out[] = sprintf( __( 'Network plugins: %s', 'consentinel-cookie-consent' ), implode( ', ', $slugs ) );
			}
		}
		return array_values( array_unique( array_filter( $out, 'strlen' ) ) );
	}

	/**
	 * The paragraphs below the tracker table. The web-font note is the one case
	 * where a mode shown above does NOT do what it says ("Block until consent" is
	 * inert for a stylesheet); bridged, it adds a pointer to Cloud, which knows
	 * which trackers arrived as stylesheets.
	 *
	 * @param bool $locked Whether the site is bridged + published.
	 * @return string[] [0] blocking-mode description, [1] CDN note, [2] web-font note.
	 */
	protected static function table_notes( bool $locked ): array {
		$fonts = __( 'Web fonts and icon kits: "Always block" stops them. "Block until consent" does not, because a font held back cannot be restored after consent. Unless you choose "Always block", treat them as loading before consent.', 'consentinel-cookie-consent' );
		if ( $locked ) {
			$fonts .= ' ' . __( 'Consentinel Cloud shows which trackers this affects on your site.', 'consentinel-cookie-consent' );
		}
		return [
			__( 'Blocking modes: "Always block" means the tracker never loads. "Block until consent" means it loads once the visitor allows its category. "Never block" means it always loads. Consentinel blocks in the browser and, for scripts and stylesheets WordPress adds, server-side, before the page is sent. Test changes on a staging site first, because blocking can break maps, fonts or reCAPTCHA.', 'consentinel-cookie-consent' ),
			__( 'Scripts from your CDN or host: When your CDN or host adds a script after WordPress, such as Cloudflare\'s /cdn-cgi/ Web Analytics, Rocket Loader or Zaraz, no plugin on this server can gate it. Consentinel blocks what such a script sends once it runs, but cannot stop the browser fetching it. To keep it silent before consent, turn that feature off at your CDN.', 'consentinel-cookie-consent' ),
			$fonts,
		];
	}

	/** Deep link into this site's Scan tab in Cloud. Never a literal host. */
	protected static function cloud_scan_url(): string {
		$site_id = get_option( Bridge::OPT_SITE_ID, '' );
		return Bridge::cloud_base_url() . '/sites/' . rawurlencode( (string) $site_id ) . '/scan';
	}

	/**
	 * Cloud's crawl verdict, for the top of the bridged Scan screen.
	 *
	 * EVERY NUMBER HERE IS CLOUD'S, and the verdict title and blurb are echoed
	 * from the payload, never mapped locally: Those strings are legally
	 * load-bearing and already live in two Cloud-side maps.
	 *
	 * TWO empty states, because they are different facts: Cloud ANSWERED that it
	 * has no completed crawl (a stored `scan: null`, a fact about the site), or
	 * nothing readable has ever been stored (a fact about the connection).
	 *
	 * @return array{eyebrow:string, empty:?string, verdict:?string, title:?string, blurb:?string, stats:array, meta:?string, action:array{label:string,url:string}, actionNote:string, disclaimer:string}
	 */
	protected static function cloud_panel(): array {
		$stored = Bridge::scan_summary();
		$blob   = is_array( $stored['blob'] ?? null ) ? $stored['blob'] : [];
		$scan   = $blob['scan'] ?? null;

		$cloud_said_no_crawl = array_key_exists( 'scan', $blob ) && null === $blob['scan'];

		$panel = [
			'eyebrow'    => __( 'Consentinel Cloud — Deep Crawl', 'consentinel-cookie-consent' ),
			'empty'      => null,
			'verdict'    => null,
			'title'      => null,
			'blurb'      => null,
			'stats'      => [],
			'meta'       => null,
			'action'     => [
				'label' => __( 'Open in Consentinel Cloud', 'consentinel-cookie-consent' ),
				'url'   => self::cloud_scan_url(),
			],
			'actionNote' => __( 'Sign-in required.', 'consentinel-cookie-consent' ),
			'disclaimer' => __( 'Compliance tooling, not legal advice.', 'consentinel-cookie-consent' ),
		];

		if ( ! is_array( $scan ) ) {
			$panel['empty'] = $cloud_said_no_crawl
				? __( 'Consentinel Cloud has not completed a crawl of this site yet. Once it has, the verdict and what it measured appear here.', 'consentinel-cookie-consent' )
				: __( 'No crawl results have reached this site yet. Either Consentinel Cloud has not crawled this site, or this site has not been able to read a result from Cloud — nothing about your trackers is being claimed here either way. Open the dashboard to see what Cloud has.', 'consentinel-cookie-consent' );
			return $panel;
		}

		$panel['verdict'] = (string) ( $scan['verdict'] ?? 'unknown' );
		$panel['title']   = (string) ( $scan['title'] ?? '' );
		$panel['blurb']   = (string) ( $scan['blurb'] ?? '' );

		$counts = is_array( $scan['counts'] ?? null ) ? $scan['counts'] : [];
		$cells  = [
			'gated'     => __( 'CIPA exposure', 'consentinel-cookie-consent' ),
			'tracking'  => __( 'Collects data', 'consentinel-cookie-consent' ),
			'asset'     => __( 'Asset delivery', 'consentinel-cookie-consent' ),
			'necessary' => __( 'Strictly necessary', 'consentinel-cookie-consent' ),
		];
		foreach ( $cells as $key => $label ) {
			$panel['stats'][] = [
				'key'   => $key,
				'label' => $label,
				'value' => number_format_i18n( (int) ( $counts[ $key ] ?? 0 ) ),
			];
		}

		// The AGE of the crawl, so a verdict can go visibly stale. `crawledAt`
		// arrives over the wire, so an absent or unparseable value drops the age
		// clause rather than printing a fabricated one.
		$crawled_at = strtotime( (string) ( $scan['crawledAt'] ?? '' ) );
		$pages      = number_format_i18n( (int) ( $scan['pagesCrawled'] ?? 0 ) );
		$cadence    = (string) ( $scan['cadence'] ?? '' );
		if ( is_int( $crawled_at ) && $crawled_at > 0 ) {
			$panel['meta'] = sprintf(
				/* translators: 1: page count, 2: human-readable age e.g. "3 days", 3: cadence word */
				__( 'Measured by Consentinel Cloud across %1$s pages, %2$s ago. Automatic crawls: %3$s.', 'consentinel-cookie-consent' ),
				$pages,
				human_time_diff( $crawled_at ),
				$cadence
			);
		} else {
			$panel['meta'] = sprintf(
				/* translators: 1: page count, 2: cadence word */
				__( 'Measured by Consentinel Cloud across %1$s pages. Automatic crawls: %2$s.', 'consentinel-cookie-consent' ),
				$pages,
				$cadence
			);
		}
		return $panel;
	}

	/* ---------- Cloud ---------- */

	/**
	 * The Cloud screen's state, in the branch order of the removed
	 * Bridge_Admin::render_tab().
	 *
	 * A soft revert is checked FIRST. It is a state the plugin concluded itself
	 * (Cloud rejected the connection past the grace window, so this site went back
	 * to its own settings), while the cached Cloud status is older, second-hand
	 * evidence that must not outrank it. Every other branch would be false there:
	 * revert_to_local() clears the config and keeps the token, so
	 * awaiting_publish() is true ("nothing has been published" — it was), a
	 * cached 'verified' says Cloud is the system of record, and 'unreachable'
	 * says the site keeps Cloud's last configuration. The message is the
	 * existing "Bridged delivery is off" sentence, so `configLine` is null rather
	 * than repeat it. render_tab() used the same order.
	 *
	 * Bridge::awaiting_publish() comes next and outranks 'verified': A site can
	 * be connected and verified while Cloud has published nothing, and then
	 * "Cloud is the system of record" is untrue — the plugin is still serving its
	 * own banner and blocking. `awaitingPublish` follows the branch taken, so the
	 * app cannot repeat that claim from the flag on a reverted site.
	 *
	 * Uses the plugin's own states only. "Quiet" is a Cloud-side word the plugin
	 * cannot observe, so it never appears.
	 *
	 * message.link: {label, url, suffix}. The renderer printed it as
	 * "<label> <suffix>" after the sentence; the suffix is its own msgid.
	 *
	 * WHICH STATUS IT READS. By default only the status already cached
	 * (Bridge::stored_status()), never Cloud: This runs inside the app's
	 * bootstrap, GET /admin/state, the Overview and every save response, so a
	 * fetch here made every Consentinel screen load on a connected site wait up
	 * to 15 seconds whenever the 2-minute cache was empty. With nothing cached
	 * and no state the options decide (reverted, awaiting publish), the state is
	 * `unchecked` and says only that a check is under way: The Cloud screen
	 * shows it while its own request runs. `$live` (the Cloud screen's GET
	 * /admin/cloud and its actions) asks Cloud through Bridge::cached_status(),
	 * which honors the same 2-minute cache.
	 *
	 * @param bool $live Ask Cloud when nothing is cached (the Cloud screen only).
	 * @return array{bridged:bool, connected:bool, awaitingPublish:bool, state:string, message:array, lastChecked:?string, configLine:?string, reconnect:bool, promoteDisconnect:bool}
	 */
	public static function cloud( bool $live = false ): array {
		if ( ! Bridge::is_bridged() ) {
			return [
				'bridged'           => false,
				'connected'         => false,
				'awaitingPublish'   => false,
				'state'             => 'not_connected',
				'message'           => [
					'tone' => 'neutral',
					'text' => __( 'Connect this site to Consentinel Cloud to manage consent from the cloud dashboard.', 'consentinel-cookie-consent' ),
					'link' => null,
				],
				'lastChecked'       => null,
				'configLine'        => null,
				'reconnect'         => false,
				'promoteDisconnect' => false,
			];
		}

		$status   = $live ? Bridge::cached_status() : Bridge::stored_status();
		$display  = null === $status ? null : Bridge::status_display( $status );
		$reverted = 'reverted' === Bridge::severance_state()['state'];
		$awaiting = ! $reverted && Bridge::awaiting_publish();
		$link     = null;

		if ( $reverted ) {
			$state = 'reverted';
			$tone  = 'warning';
			$text  = __( 'Bridged delivery is off: Consentinel Cloud rejected this site\'s connection, so this site went back to its own Consentinel settings. Reconnect to resume Cloud management, or disconnect to clear the connection.', 'consentinel-cookie-consent' );
		} elseif ( $awaiting ) {
			$state = 'awaiting_publish';
			$tone  = 'warning';
			$text  = __( 'Connected, but nothing has been published in Consentinel Cloud yet — so this site is still using its own Consentinel banner and blocking. That is deliberate: Cloud only takes over once it has a banner to serve, so a connected-but-empty account can never leave this site unprotected.', 'consentinel-cookie-consent' );
			$cloud = Bridge::cloud_site_url( '/customize' );
			if ( '' !== $cloud ) {
				$link = [
					'label'  => __( 'Publish your banner in Cloud', 'consentinel-cookie-consent' ),
					'url'    => $cloud,
					'suffix' => __( 'to hand this site over.', 'consentinel-cookie-consent' ),
				];
			}
		} elseif ( null === $display ) {
			// Nothing cached, and the options decide nothing more: No claim about
			// the connection, only that it is being checked. Shown by the Cloud
			// screen while its GET /admin/cloud runs; the Overview card words this
			// state itself (cloud_card()).
			$state = 'unchecked';
			$tone  = 'neutral';
			$text  = __( 'Checking the connection with Consentinel Cloud…', 'consentinel-cookie-consent' );
		} elseif ( 'verified' === $display['state'] ) {
			$state = 'verified';
			$tone  = 'success';
			$text  = __( 'Connected and verified. Consentinel Cloud is the system of record for this site.', 'consentinel-cookie-consent' );
		} elseif ( 'unverified' === $display['state'] ) {
			$state = 'unverified';
			$tone  = 'warning';
			$text  = __( 'Connected, but this site\'s domain isn\'t verified yet. Cloud verifies by fetching a one-time challenge from your domain; if that can\'t be reached it falls back to DNS verification.', 'consentinel-cookie-consent' );
		} elseif ( 'revoked' === $display['state'] ) {
			$state = 'revoked';
			$tone  = 'warning';
			$text  = __( 'Connected, but Consentinel Cloud is rejecting this site\'s connection. The site may have been removed from Cloud, or this connection may have been replaced. Reconnect if the site still exists in Cloud, or disconnect to go back to this site\'s own Consentinel settings.', 'consentinel-cookie-consent' );
		} else { // 'unreachable'
			$state = 'unreachable';
			$tone  = 'warning';
			$stale = Bridge::staleness_state();
			$text  = 'stale' === $stale['state']
				? sprintf(
					/* translators: %s: human-readable time diff since the last successful Cloud sync, e.g. "3 days" or "45 mins" */
					__( 'Connected, but Consentinel Cloud can\'t be reached, and this site\'s settings are now %s old. The site keeps using that last configuration, so anything changed in the dashboard since then hasn\'t reached it.', 'consentinel-cookie-consent' ),
					human_time_diff( (int) get_option( Bridge::OPT_CONFIG_SYNCED_AT, 0 ) )
				)
				: __( 'Connected, but Consentinel Cloud can\'t be reached right now. This is usually temporary — the site keeps using the last configuration Cloud published.', 'consentinel-cookie-consent' );
		}

		$last_checked = null;
		if ( is_array( $status ) && isset( $status['checked_at'] ) ) {
			$last_checked = sprintf(
				/* translators: %s: human-readable time diff, e.g. "2 minutes" */
				__( 'Last checked: %s ago.', 'consentinel-cookie-consent' ),
				human_time_diff( (int) $status['checked_at'] )
			);
		}

		$cdisp = Bridge::config_display(
			Bridge::config(),
			get_option( Bridge::OPT_CONFIG_SYNCED_AT, 0 )
		);
		if ( 'synced' === $cdisp['state'] ) {
			$config_line = sprintf(
				/* translators: 1: config version number, 2: human-readable time diff, e.g. "2 minutes" */
				__( 'Cloud config v%1$d — last synced %2$s ago.', 'consentinel-cookie-consent' ),
				(int) $cdisp['version'],
				$cdisp['synced_at']
					? human_time_diff( $cdisp['synced_at'] )
					: __( 'unknown', 'consentinel-cookie-consent' )
			);
		} elseif ( $reverted ) {
			// The message above is this line's sentence; it is not repeated.
			$config_line = null;
		} else {
			$config_line = __( 'No published Cloud config yet — publish this site in the Cloud dashboard to activate bridged delivery.', 'consentinel-cookie-consent' );
		}

		return [
			'bridged'           => true,
			// Connected with nothing to fix here: Not rejected or reverted, Cloud
			// reachable, the config current. `unchecked` counts, as the Overview
			// card already says: The stored options prove a connection, and no
			// rejection has been seen. The Cloud tab turns green and the Overview
			// card opens the Cloud dashboard only when this is true; otherwise
			// both lead to the Cloud screen, where Reconnect and Sync live.
			'connected'         => ! in_array( $state, [ 'reverted', 'revoked', 'unreachable' ], true )
				&& 'none' === Bridge::severance_state()['state']
				&& 'stale' !== Bridge::staleness_state()['state'],
			'awaitingPublish'   => $awaiting,
			'state'             => $state,
			'message'           => [
				'tone' => $tone,
				'text' => $text,
				'link' => $link,
			],
			'lastChecked'       => $last_checked,
			'configLine'        => $config_line,
			// With no status known, only a revert (which the options prove, and
			// whose sentence asks for Reconnect or Disconnect) offers both.
			'reconnect'         => null === $display ? $reverted : ! empty( $display['reconnect'] ),
			// Equal weight to Reconnect whenever Cloud is rejecting or
			// unreachable: Reconnect cannot succeed against a site that no
			// longer exists in Cloud.
			'promoteDisconnect' => null === $display ? $reverted : in_array( $display['state'], [ 'revoked', 'unreachable' ], true ),
		];
	}

	/**
	 * The one-time toast for a redirect back from a bridge action, from the
	 * `consentinel_bridge` (connect/disconnect) or `consentinel_sync` (Sync
	 * config now) query flag. Same sentences and tones as
	 * the removed Bridge_Admin::render_notices() / render_sync_notice();
	 * `consentinel_bridge` is read first, as those renderers were hooked in that
	 * order.
	 *
	 * @param array $query The request's query args (e.g. $_GET).
	 * @return array{tone:string, text:string}|null Null for an absent or unknown flag.
	 */
	public static function toast_for_flags( array $query ): ?array {
		// Admin::maybe_handle_post() refused a form from a page opened before
		// the update. Error tone: The admin's change was NOT saved.
		if ( '1' === self::flag( $query, 'consentinel_stale_form' ) ) {
			return self::toast( __( 'That page was out of date, so nothing was saved. Consentinel was updated after it was opened. Make the change again here.', 'consentinel-cookie-consent' ), 'error' );
		}

		$bridge = self::flag( $query, 'consentinel_bridge' );
		if ( 'connected' === $bridge ) {
			// "Cloud is now the system of record" is FALSE until something is
			// published: The plugin is still serving its own banner then.
			if ( Bridge::awaiting_publish() ) {
				return self::toast( __( 'Connected to Consentinel Cloud. Nothing is published there yet, so this site is still using its own Consentinel banner and blocking — publish in Cloud to hand it over.', 'consentinel-cookie-consent' ) );
			}
			return self::toast( __( 'Connected to Consentinel Cloud. Cloud is now the system of record for this site.', 'consentinel-cookie-consent' ) );
		}
		if ( 'disconnected' === $bridge ) {
			return self::toast( __( 'Disconnected from Consentinel Cloud. This site is now using its own Consentinel settings for the banner and blocking.', 'consentinel-cookie-consent' ) );
		}
		if ( 'failed' === $bridge ) {
			return self::toast( __( 'Could not connect to Consentinel Cloud. Please try again.', 'consentinel-cookie-consent' ), 'error' );
		}
		if ( 'host_mismatch' === $bridge ) {
			return self::toast( __( 'Consentinel Cloud couldn\'t start the connection: this site\'s Site Address and WordPress Address are on different domains, and Cloud verifies a single domain per site. Both need to be on the same domain for this site to connect.', 'consentinel-cookie-consent' ), 'error' );
		}
		if ( 'subpath' === $bridge ) {
			return self::toast( __( 'Consentinel Cloud couldn\'t start the connection: this site is served from a subfolder path, and Cloud verifies one dedicated domain per site. Connect a site that has its own domain or subdomain — for example, by mapping a dedicated domain onto this subsite.', 'consentinel-cookie-consent' ), 'error' );
		}

		$sync = self::flag( $query, 'consentinel_sync' );
		if ( 'ok' === $sync ) {
			return self::toast( __( 'Synced with Consentinel Cloud.', 'consentinel-cookie-consent' ) );
		}
		if ( 'unpublished' === $sync ) {
			return self::toast( __( 'Synced — but nothing is published in Cloud yet, so there was nothing to apply. Publish your banner in Cloud to hand this site over.', 'consentinel-cookie-consent' ) );
		}
		if ( 'failed' === $sync ) {
			// Same tone as the removed render_sync_notice(), which passed no tone
			// for this message and so printed it with the toast default. The REST
			// Sync route upgrades it to an error (Admin_Rest::cloud_sync()).
			return self::toast( __( 'Could not reach Consentinel Cloud. This site kept its last known settings — nothing changed.', 'consentinel-cookie-consent' ) );
		}
		return null;
	}

	/**
	 * A query flag reduced to a key, the way the renderers read it.
	 *
	 * @param array  $query The request's query args.
	 * @param string $name  The flag's name.
	 * @return string The sanitized key, or '' when absent or not a string.
	 */
	protected static function flag( array $query, string $name ): string {
		$value = $query[ $name ] ?? '';
		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			return '';
		}
		return sanitize_key( wp_unslash( (string) $value ) );
	}

	/**
	 * A toast payload.
	 *
	 * @param string $text Plain translated sentence.
	 * @param string $tone 'success' (the renderer's default) or 'error'.
	 * @return array{tone:string, text:string}
	 */
	protected static function toast( string $text, string $tone = 'success' ): array {
		return [
			'tone' => $tone,
			'text' => $text,
		];
	}

	/**
	 * The category names as the admin shows them: Title Case, like every other
	 * title in the admin. The visitor's banner keeps its own wording from
	 * consentinel_category_labels(), which is also where these keys come from,
	 * so the two lists can never disagree about which categories exist.
	 *
	 * @return array<string, string>
	 */
	public static function category_titles(): array {
		return array_merge(
			consentinel_category_labels(),
			[ 'necessary' => __( 'Strictly Necessary', 'consentinel-cookie-consent' ) ]
		);
	}

	/**
	 * The compliance-mode choices, labels as the Settings tab has always shown
	 * them. 'auto' is the withdrawn mode: It is listed so a site that still
	 * stores it can show it (it behaves as 'optin'), never as a new choice.
	 *
	 * @return array{optin:string, optout:string, auto:string}
	 */
	public static function mode_labels(): array {
		return [
			'optin'  => __( '⛨ Block until consent — everyone (CIPA-safe + CCPA + GDPR) — Recommended', 'consentinel-cookie-consent' ),
			'optout' => __( 'Opt-out — everyone (CCPA only, NOT CIPA-safe)', 'consentinel-cookie-consent' ),
			'auto'   => __( 'Auto (geolocate) — DEPRECATED, now behaves as Block until consent', 'consentinel-cookie-consent' ),
		];
	}

	/* ---------- Log ---------- */

	/**
	 * The consent-log screen's server-stated facts.
	 *
	 * `summary` is the renderer's sentence with the table name plain (it was
	 * wrapped in <code>); `table` carries the name so the app can mark it up.
	 * `empty` is the sentence shown when the log holds no records, else null.
	 * `cloud` is set only while Consentinel Cloud runs the banner (the site is
	 * bridged + published): A note that new decisions go to Cloud, and a link
	 * to the site's consent log there (`url` is '' with no stored site id).
	 *
	 * @param int $total Total records in the log (Admin_Service::log_page()['total']).
	 * @return array{summary:string, retentionMonths:int, table:string, uninstallArmed:bool, autoBlockOff:bool, empty:?string, cloud:?array{text:string, url:string, label:string}}
	 */
	public static function log_meta( int $total ): array {
		global $wpdb;
		require_once CONSENTINEL_DIR . 'includes/uninstall-runner.php';

		$table     = $wpdb->prefix . Consent::LOG_TABLE;
		$retention = (int) Settings::get( 'log_retention_months' );
		$locked    = self::locked();

		return [
			'summary'         => sprintf(
				/* translators: 1: total log rows, 2: table name, 3: retention months */
				__( 'Server-side consent log — %1$d record(s) total. Stored in %2$s. Records older than %3$d month(s) are purged daily.', 'consentinel-cookie-consent' ),
				absint( $total ),
				$table,
				absint( $retention )
			),
			'retentionMonths' => $retention,
			'table'           => $table,
			'uninstallArmed'  => consentinel_uninstall_should_delete_data(),
			'autoBlockOff'    => empty( Settings::get( 'auto_block' ) ),
			'empty'           => 0 === $total
				? ( $locked
					? __( 'This site\'s own log has no consent records.', 'consentinel-cookie-consent' )
					: __( 'No consent has been recorded yet.', 'consentinel-cookie-consent' ) )
				: null,
			'cloud'           => $locked ? [
				'text'  => __( 'Consentinel Cloud runs this site\'s banner, so new consent decisions are recorded in Cloud, not in this log. This log holds only the decisions recorded before then.', 'consentinel-cookie-consent' ),
				'url'   => Bridge::cloud_site_url( '/log' ),
				'label' => __( 'Open the Consent Log in Consentinel Cloud', 'consentinel-cookie-consent' ),
			] : null,
		];
	}

	/* ---------- Overview ---------- */

	/**
	 * The Overview screen's status cards, each {id, eyebrow, value, detail,
	 * tone, view}. `view` is the screen the card opens.
	 *
	 * Bridged + published, Cloud owns the consent regime, the banner and the
	 * consent records, so those cards say so instead of restating local settings
	 * that are not in force. The consent card states what it counts and is
	 * always 'neutral': A count of records says nothing about whether recording
	 * works, because failed writes and visitors who never reach the server are
	 * not in it.
	 *
	 * @return array{cards: array<int, array{id:string, eyebrow:string, value:string, detail:string, tone:string, view:string, link:string, anchor:string}>}
	 */
	public static function overview(): array {
		$opts   = Settings::get();
		$locked = self::locked();
		$optin  = ( 'optin' === Settings::compliance_mode( $opts ) );
		$on     = ! empty( $opts['auto_block'] );

		return [
			'cards' => [
				self::mode_card( $opts, $locked, $optin, $on ),
				self::blocking_card( $locked, $optin, $on ),
				self::banner_card( $opts, $locked ),
				self::cloud_card(),
				self::scan_card(),
				self::consent_card( $locked ),
			],
		];
	}

	/**
	 * One Overview card.
	 *
	 * @param string $id      Card id.
	 * @param string $eyebrow Small heading.
	 * @param string $value   The state, short.
	 * @param string $detail  One sentence saying what the value means.
	 * @param string $tone    'success' | 'neutral' | 'warning' | 'error'.
	 * @param string $view    The screen the card opens.
	 * @param string $href    An absolute Cloud URL the button opens instead of
	 *                        `view` (in a new tab), or '' for the screen.
	 * @return array{id:string, eyebrow:string, value:string, detail:string, tone:string, view:string, link:string, anchor:string, href:string}
	 */
	protected static function card( string $id, string $eyebrow, string $value, string $detail, string $tone, string $view, string $href = '' ): array {
		list( $link, $anchor ) = self::card_link( $id );
		return [
			'id'      => $id,
			'eyebrow' => $eyebrow,
			'value'   => $value,
			'detail'  => $detail,
			'tone'    => $tone,
			'view'    => $view,
			'link'    => $link,
			'anchor'  => $anchor,
			'href'    => $href,
		];
	}

	/**
	 * A card's button: Named for where it goes (the app adds the arrow), and,
	 * for the three Settings cards, the part of Settings it lands on. The
	 * anchors are element ids on the Settings screen; on a Cloud-managed site
	 * only the blocking switches are there, and a missing anchor simply opens
	 * the screen at the top.
	 *
	 * @param string $id Card id.
	 * @return array{0:string, 1:string} [ label, anchor id or '' ].
	 */
	protected static function card_link( string $id ): array {
		switch ( $id ) {
			case 'mode':
				return [ __( 'Compliance Mode', 'consentinel-cookie-consent' ), 'cn-settings-compliance' ];
			case 'blocking':
				return [ __( 'Tracker Blocking Mode', 'consentinel-cookie-consent' ), 'cn-settings-blocking' ];
			case 'banner':
				return [ __( 'Banner Settings', 'consentinel-cookie-consent' ), 'cn-settings-banner' ];
			case 'cloud':
				return [ __( 'Consentinel Cloud', 'consentinel-cookie-consent' ), '' ];
			case 'scan':
				return [ __( 'Scanner', 'consentinel-cookie-consent' ), '' ];
			default:
				return [ __( 'Consent Records', 'consentinel-cookie-consent' ), '' ];
		}
	}

	/**
	 * The compliance mode in force. Bridged + published, Cloud decides it.
	 *
	 * @param array $opts   Settings::get().
	 * @param bool  $locked Whether the site is bridged + published.
	 * @param bool  $optin  Whether the resolved mode is opt-in.
	 * @param bool  $on     Whether "Block trackers" is on.
	 * @return array
	 */
	protected static function mode_card( array $opts, bool $locked, bool $optin, bool $on ): array {
		$eyebrow = __( 'Compliance Mode', 'consentinel-cookie-consent' );
		if ( $locked ) {
			// The published blob's own mode field is not validated, so the card
			// states who decides rather than quoting it.
			return self::card(
				'mode',
				$eyebrow,
				__( 'Set in Consentinel Cloud', 'consentinel-cookie-consent' ),
				__( 'Consentinel Cloud\'s published configuration decides how visitors are asked for consent on this site.', 'consentinel-cookie-consent' ),
				'neutral',
				'settings'
			);
		}
		if ( ! $optin ) {
			return self::card(
				'mode',
				$eyebrow,
				__( 'Opt-out — everyone (CCPA only, NOT CIPA-safe)', 'consentinel-cookie-consent' ),
				__( 'Trackers can run before a visitor opts out. This meets the CCPA opt-out model only; it is not the CIPA-safe posture.', 'consentinel-cookie-consent' ),
				'warning',
				'settings'
			);
		}
		if ( 'auto' === ( $opts['mode'] ?? '' ) ) {
			$detail = __( 'Auto (geolocate) — DEPRECATED, now behaves as Block until consent', 'consentinel-cookie-consent' );
		} elseif ( $on ) {
			// Describes what the mode does, not that visitors are asked: With the
			// banner switched off nobody is shown one, and the mode still holds.
			$detail = __( 'Applies to every visitor: A tracker set to "Block until consent" on the Scan screen loads only after the visitor consents.', 'consentinel-cookie-consent' );
		} else {
			$detail = __( 'Tracker blocking is off, so no tracker waits for consent, whatever its blocking mode.', 'consentinel-cookie-consent' );
		}
		return self::card(
			'mode',
			$eyebrow,
			__( 'Block until consent — everyone', 'consentinel-cookie-consent' ),
			$detail,
			$on ? 'success' : 'warning',
			'settings'
		);
	}

	/**
	 * The "Block trackers" switch and what it governs in this mode.
	 *
	 * @param bool $locked Whether the site is bridged + published.
	 * @param bool $optin  Whether the resolved mode is opt-in.
	 * @param bool $on     Whether "Block trackers" is on.
	 * @return array
	 */
	protected static function blocking_card( bool $locked, bool $optin, bool $on ): array {
		$eyebrow = __( 'Block Trackers', 'consentinel-cookie-consent' );
		$value   = $on ? __( 'On', 'consentinel-cookie-consent' ) : __( 'Off', 'consentinel-cookie-consent' );
		if ( $locked ) {
			// Bridged, this switch controls only what THIS server gates before the
			// page is sent; blocking in the browser comes from Cloud's bundle.
			return self::card(
				'blocking',
				$eyebrow,
				$value,
				$on
					? __( 'This server also gates the tracker scripts WordPress enqueues, before the page is sent. Blocking in the browser comes from Consentinel Cloud.', 'consentinel-cookie-consent' )
					: __( 'This server is not gating tracker scripts before the page is sent. Blocking in the browser comes from Consentinel Cloud.', 'consentinel-cookie-consent' ),
				$on ? 'success' : 'warning',
				'settings'
			);
		}
		if ( $on ) {
			return self::card(
				'blocking',
				$eyebrow,
				$value,
				// Not "enforces each mode": "Block until consent" is inert for a
				// stylesheet and edge-injected scripts are out of reach. The Scan
				// screen states both limits.
				__( 'Trackers are blocked according to their blocking modes on the Scan screen, within the limits noted there.', 'consentinel-cookie-consent' ),
				'success',
				'settings'
			);
		}
		// Same title and tone rule as Admin_Notices::autoblock_notice().
		return self::card(
			'blocking',
			$eyebrow,
			$value,
			__( 'Tracker blocking is OFF — no tracker is being blocked.', 'consentinel-cookie-consent' ),
			$optin ? 'error' : 'warning',
			'settings'
		);
	}

	/**
	 * Whose banner visitors see, and whether this site's own one is on.
	 *
	 * @param array $opts   Settings::get().
	 * @param bool  $locked Whether the site is bridged + published.
	 * @return array
	 */
	protected static function banner_card( array $opts, bool $locked ): array {
		$eyebrow = __( 'Banner', 'consentinel-cookie-consent' );
		if ( $locked ) {
			return self::card(
				'banner',
				$eyebrow,
				__( 'Served by Consentinel Cloud', 'consentinel-cookie-consent' ),
				__( 'Consentinel Cloud\'s published banner replaces this site\'s own banner.', 'consentinel-cookie-consent' ),
				'neutral',
				'settings'
			);
		}
		if ( ! empty( $opts['banner_enabled'] ) ) {
			return self::card(
				'banner',
				$eyebrow,
				__( 'On', 'consentinel-cookie-consent' ),
				__( 'Shown automatically to new visitors.', 'consentinel-cookie-consent' ),
				'success',
				'settings'
			);
		}
		return self::card(
			'banner',
			$eyebrow,
			__( 'Off', 'consentinel-cookie-consent' ),
			__( 'Off = banner is suppressed, but shortcodes and the modal still work.', 'consentinel-cookie-consent' ),
			'warning',
			'settings'
		);
	}

	/**
	 * Connection state, with any severance or staleness the plugin concluded.
	 * Severance first (a rejected connection has the more specific story), then
	 * staleness, then the Cloud screen's own message. Staleness is read from the
	 * state, not the notice, because dismissing the notice hides the notice, not
	 * the fact.
	 */
	protected static function cloud_card(): array {
		$cloud = self::cloud();
		$card  = self::cloud_card_for( $cloud );
		if ( $cloud['connected'] ) {
			// Connected with nothing to fix here: The button opens the Cloud
			// dashboard (in a new tab) rather than this plugin's Cloud screen.
			$card['link'] = __( 'Open Consentinel Cloud', 'consentinel-cookie-consent' );
			$card['href'] = Bridge::cloud_base_url();
		}
		return $card;
	}

	/**
	 * The Cloud card's state, value and sentence (cloud_card() adds the link).
	 *
	 * @param array $cloud self::cloud().
	 */
	protected static function cloud_card_for( array $cloud ): array {
		$eyebrow = __( 'Consentinel Cloud', 'consentinel-cookie-consent' );

		if ( ! $cloud['bridged'] ) {
			return self::card( 'cloud', $eyebrow, __( 'Not connected', 'consentinel-cookie-consent' ), $cloud['message']['text'], 'neutral', 'cloud' );
		}

		$severance = Bridge::severance_state()['state'];
		if ( 'none' !== $severance && class_exists( __NAMESPACE__ . '\\Bridge_Admin' ) ) {
			$notice = Bridge_Admin::severance_notice();
			if ( is_array( $notice ) ) {
				return self::card(
					'cloud',
					$eyebrow,
					'reverted' === $severance
						? __( 'Connection rejected — using this site\'s own settings', 'consentinel-cookie-consent' )
						: __( 'Connection rejected', 'consentinel-cookie-consent' ),
					$notice['body'],
					'warning',
					'cloud'
				);
			}
		}

		$values = [
			'reverted'         => __( 'Connection rejected — using this site\'s own settings', 'consentinel-cookie-consent' ),
			'awaiting_publish' => __( 'Connected — nothing published yet', 'consentinel-cookie-consent' ),
			'unchecked'        => __( 'Connected — status not checked recently', 'consentinel-cookie-consent' ),
			'verified'         => __( 'Connected and verified', 'consentinel-cookie-consent' ),
			'unverified'       => __( 'Connected — domain not verified', 'consentinel-cookie-consent' ),
			'revoked'          => __( 'Connection rejected', 'consentinel-cookie-consent' ),
			'unreachable'      => __( 'Cloud unreachable', 'consentinel-cookie-consent' ),
		];
		$value  = $values[ $cloud['state'] ] ?? $values['unreachable'];

		if ( 'unreachable' !== $cloud['state'] && 'stale' === Bridge::staleness_state()['state'] ) {
			return self::card( 'cloud', $eyebrow, $value, self::stale_sentence(), 'warning', 'cloud' );
		}
		if ( 'unchecked' === $cloud['state'] ) {
			// The Overview never asks Cloud (cloud() reads the cache only), so
			// with nothing cached it states what the stored options prove, that
			// this site holds a connection, and where to check its status. The
			// Cloud screen's "Checking…" sentence would be false here: Nothing is
			// checking.
			return self::card(
				'cloud',
				$eyebrow,
				$value,
				__( 'This site is connected to Consentinel Cloud. Open the Cloud screen to check the connection\'s current status.', 'consentinel-cookie-consent' ),
				'neutral',
				'cloud'
			);
		}
		return self::card( 'cloud', $eyebrow, $value, $cloud['message']['text'], $cloud['message']['tone'], 'cloud' );
	}

	/**
	 * The stale-config sentence. Same msgid and translator comment as
	 * Bridge_Admin::stale_notice(), which returns null once dismissed; the card
	 * must keep stating the age regardless.
	 */
	protected static function stale_sentence(): string {
		return sprintf(
			/* translators: %s: human-readable time diff since the last successful Cloud sync, e.g. "3 days" or "45 mins" */
			__( 'This site\'s consent settings haven\'t been updated from Consentinel Cloud in %s. The banner and tracker blocking are still working, using the settings from that last update — but any changes made in the dashboard since then haven\'t reached this site. If that\'s unexpected, ask your administrator to check it in Consentinel Cloud.', 'consentinel-cookie-consent' ),
			human_time_diff( (int) get_option( Bridge::OPT_CONFIG_SYNCED_AT, 0 ) )
		);
	}

	/** The last source scan and live check, in the Scan screen's own words. */
	protected static function scan_card(): array {
		$eyebrow = __( 'Scanner', 'consentinel-cookie-consent' );
		$report  = Scanner::get_report();
		$summary = self::scan_summary( $report, self::locked() );

		if ( ! $report['generated'] ) {
			return self::card( 'scan', $eyebrow, __( 'Not run yet', 'consentinel-cookie-consent' ), implode( ' ', $summary ), 'neutral', 'scan' );
		}
		// Counts the scan table's rows. Not "in theme and plugin files": The
		// live check folds in trackers it found only in rendered HTML.
		$n = count( (array) $report['hits'] );
		return self::card(
			'scan',
			$eyebrow,
			sprintf(
				/* translators: %d: number of trackers listed in the scan results */
				_n( '%d tracker found', '%d trackers found', $n, 'consentinel-cookie-consent' ),
				$n
			),
			implode( ' ', $summary ),
			'neutral',
			'scan'
		);
	}

	/**
	 * Records in this site's own log over the last 30 days. Says what it counts
	 * and nothing more. Bridged + published, Cloud's banner sends decisions to
	 * Cloud, so a low local count there is expected rather than a fault.
	 *
	 * @param bool $locked Whether the site is bridged + published.
	 */
	protected static function consent_card( bool $locked ): array {
		$eyebrow = __( 'Consent Records', 'consentinel-cookie-consent' );
		if ( $locked ) {
			// No local count here: The site's own log gets nothing while Cloud
			// runs the banner, so its "0" read as "nothing is being recorded".
			// The button opens the site's consent log in Cloud, where the
			// decisions are. A Cloud-run site always has a stored site id (its
			// config is valid only for that id); were the URL ever '', the app
			// would open the Log screen instead.
			return self::card(
				'consent30d',
				$eyebrow,
				__( 'Recorded in Consentinel Cloud', 'consentinel-cookie-consent' ),
				__( 'While Consentinel Cloud runs the banner, consent decisions are sent to Cloud, not to this log. This site\'s own log holds only the decisions recorded before then.', 'consentinel-cookie-consent' ),
				'neutral',
				'log',
				Bridge::cloud_site_url( '/log' )
			);
		}
		return self::card(
			'consent30d',
			$eyebrow,
			number_format_i18n( Admin_Service::consent_count_since( 30 ) ),
			__( 'Consent decisions recorded in the last 30 days', 'consentinel-cookie-consent' ),
			'neutral',
			'log'
		);
	}
}
