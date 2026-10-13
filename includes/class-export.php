<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Configuration snapshot export — preservation of the consent configuration as
 * saved at a point in time (CIPA / CCPA litigation-hold use).
 *
 * WHAT THIS IS: a record of how the site was CONFIGURED to treat trackers at the
 * moment of export — compliance mode, whether blocking was actually enforced,
 * the resolved per-tracker blocking decision, the last scan result, and consent-log
 * coverage. It is the "what were we set to do" half of a defense file.
 *
 * WHAT IT IS NOT: proof of observed network behavior. It does not establish which
 * trackers did or did not fire for any given visitor — only a pre-consent network
 * capture can do that. The limitations block is emitted INTO the file so a reader
 * cannot mistake one for the other. Do not soften it.
 *
 * The critical honesty requirement: `auto_block` off means NO blocking rules are
 * emitted and every per-tracker mode (including "Always block") is inert. A naive
 * dump of the settings array would tell counsel the site was blocking when it was
 * not. So every tracker carries a resolved `enforced` boolean plus the reason, and
 * the posture block raises explicit warnings.
 */
class Export {

	const SCHEMA = 'consentinel.config-snapshot/1';

	/**
	 * The full snapshot, wrapped with an integrity hash.
	 *
	 * Layout is { integrity, snapshot } — the hash covers the `snapshot` object
	 * only, so a verifier can re-encode that sub-object and compare. See
	 * integrity() for the exact canonicalization.
	 */
	public static function build(): array {
		$snapshot = self::snapshot();
		return [
			'integrity' => self::integrity( $snapshot ),
			'snapshot'  => $snapshot,
		];
	}

	protected static function snapshot(): array {
		$settings = Settings::get();
		$posture  = self::posture( $settings );

		return [
			'schema'      => self::SCHEMA,
			'generated'   => self::generated(),
			'environment' => self::environment(),
			'posture'     => $posture,
			'trackers'    => self::trackers( $settings, (bool) $posture['blocking_enabled'] ),
			'scan'        => self::scan(),
			'consent_log' => self::consent_log(),
			'settings'    => $settings, // the raw option, verbatim as stored
			'limitations' => self::limitations(),
		];
	}

	protected static function generated(): array {
		return [
			'utc'      => gmdate( 'c' ),
			'local'    => wp_date( 'c' ),
			'timezone' => wp_timezone_string(),
		];
	}

	protected static function environment(): array {
		global $wp_version;

		return [
			'site_url'       => site_url(),
			'home_url'       => home_url(),
			'is_multisite'   => is_multisite(),
			'blog_id'        => get_current_blog_id(),
			'plugin'         => 'Consentinel',
			'plugin_version' => CONSENTINEL_VERSION,
			'wp_version'     => $wp_version,
			'php_version'    => PHP_VERSION,
		];
	}

	/**
	 * The compliance posture, resolved — plus the warnings that keep this file
	 * from being read as stronger than it is.
	 */
	protected static function posture( array $settings ): array {
		// The mode IN FORCE, not the stored string. A site storing the
		// withdrawn 'auto' now runs block-until-consent, and this file is what
		// counsel reads — reporting the stored label would describe a posture
		// the site is not in.
		$mode        = Settings::compliance_mode( $settings );
		$stored_mode = (string) ( $settings['mode'] ?? '' );
		$blocking    = ! empty( $settings['auto_block'] );

		$mode_labels = [
			'optin'  => 'Block until consent — everyone (CIPA-safe posture)',
			'optout' => 'Opt-out — everyone (trackers run by default)',
		];

		// CIPA-safe requires BOTH the block-until-consent mode and the master
		// blocking switch. Either one alone is not the posture.
		$cipa_safe = ( $mode === 'optin' && $blocking );

		$warnings = [];
		if ( ! $blocking ) {
			$warnings[] = 'Tracker blocking ("Block trackers" / auto_block) was OFF. No blocking rules were emitted to the browser, and every per-tracker blocking mode — including "Always block" — was NOT enforced. Trackers were free to load and transmit before consent.';
		}
		if ( $mode !== 'optin' ) {
			$warnings[] = sprintf(
				'Compliance mode was "%s", not the CIPA-safe "Block until consent — everyone".',
				$mode
			);
		}
		if ( 'auto' === $stored_mode ) {
			$warnings[] = 'This site stores the withdrawn "auto" (geolocate) mode. Since 0.2.74 it resolves to "Block until consent — everyone" at read time; the stored value is preserved but is no longer applied. Geolocated mode was withdrawn because a full-page cache serves one copy of a page to every visitor, so a per-visitor country could not be honoured.';
		}
		if ( $mode === 'optin' && ! $blocking ) {
			$warnings[] = 'CRITICAL: the block-until-consent mode was selected while tracker blocking was OFF. The site advertised a blocking posture it was not enforcing.';
		}
		if ( empty( $settings['banner_enabled'] ) ) {
			$warnings[] = 'The consent banner was suppressed (banner_enabled off). Visitors were not automatically prompted for consent.';
		}

		return [
			'mode'                => $mode,
			'mode_stored'         => $stored_mode,
			'mode_label'          => $mode_labels[ $mode ] ?? $mode,
			'blocking_enabled'    => $blocking,
			'banner_enabled'      => ! empty( $settings['banner_enabled'] ),
			'google_consent_mode' => ! empty( $settings['google_consent_mode'] ),
			'enforcement'         => $blocking ? 'enforced' : 'not_enforced',
			'cipa_safe_posture'   => $cipa_safe,
			'warnings'            => $warnings,
		];
	}

	/**
	 * Every catalogued tracker with its RESOLVED treatment: the effective category
	 * (admin override applied), the effective blocking mode, and whether that mode
	 * was actually being enforced. `enforced` is the field that matters — a mode of
	 * "always" with blocking switched off is inert, and must not read as protection.
	 */
	protected static function trackers( array $settings, bool $blocking ): array {
		$catalog   = consentinel_tracker_catalog();
		$domains   = consentinel_tracker_domains();
		$overrides = (array) $settings['tracker_overrides'];
		$modes     = (array) $settings['tracker_modes'];
		$risks     = consentinel_cipa_risk();
		$out       = [];

		foreach ( $catalog as $t ) {
			$id       = $t['id'];
			$category = $overrides[ $id ] ?? $t['category'];
			$mode     = $modes[ $id ] ?? consentinel_tracker_default_mode( $id, $category );

			if ( ! $blocking ) {
				$enforced = false;
				$reason   = 'Tracker blocking (auto_block) was off — no rule emitted.';
			} elseif ( $mode === 'never' ) {
				$enforced = false;
				$reason   = 'Blocking mode "never" — deliberately allowed to run without consent.';
			} elseif ( ! isset( $domains[ $id ] ) ) {
				$enforced = false;
				$reason   = 'No runtime domain rule exists for this tracker — it is detectable but not blockable.';
			} else {
				$enforced = true;
				$reason   = $mode === 'always'
					? 'Blocked on every page load, regardless of consent.'
					: 'Blocked until the visitor consents to its category.';
			}

			$out[] = [
				'id'                  => $id,
				'name'                => $t['name'],
				'vendor'              => $t['vendor'],
				'category_default'    => $t['category'],
				'category_effective'  => $category,
				'category_overridden' => isset( $overrides[ $id ] ),
				'blocking_mode'       => $mode,
				'enforced'            => $enforced,
				'enforcement_note'    => $reason,
				'cipa_risk'           => $risks[ $id ] ?? 'none',
				'blocked_domains'     => array_values( $domains[ $id ] ?? [] ),
				'detection_status'    => Scanner::status_for( $id ),
			];
		}

		return $out;
	}

	/**
	 * The last scan result. Reflects the last time the scan was RUN — not
	 * necessarily the site as it stands now; the timestamps are included so a
	 * reader can judge staleness.
	 *
	 * That timestamp mitigation is NOT sufficient on a Cloud-bridged site, and
	 * `live_check_paused` exists because of the gap. While
	 * `Bridge::frontend_locked()` is true the local live check no longer runs
	 * (`Scanner::should_run_live_check()`), but the SOURCE scan still runs
	 * weekly — so this one object mixes a current `source_scan_at_utc` with a
	 * frozen `live_check_at_utc`, frozen page counts, and, worse, a frozen
	 * per-tracker `status` (`Scanner::status_for()`: `active` / `dormant` /
	 * `unverified`). `dormant`'s display label was deliberately rewritten in
	 * 0.2.58 because "Present, not loading" was being read as proof of
	 * absence; a frozen `dormant` sitting beside a current source timestamp in
	 * a litigation-hold artifact is that same misreading with a fresher date
	 * on it. Timestamps alone cannot express "this field stopped moving and
	 * that one did not", so the flag says it outright and the note names every
	 * field it covers, including `trackers[].detection_status`, which is the
	 * same classification in the sibling section.
	 *
	 * Nothing is removed. An evidence artifact gains a qualifier; it does not
	 * lose a field.
	 */
	protected static function scan(): array {
		$report = Scanner::get_report();
		$paused = class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked();

		$detected = [];
		foreach ( (array) $report['hits'] as $hit ) {
			if ( ! isset( $hit['tracker']['id'] ) ) {
				continue;
			}
			$sources = [];
			foreach ( (array) ( $hit['locations'] ?? [] ) as $loc ) {
				$sources[] = $loc['source'] ?? '';
			}
			$detected[] = [
				'id'      => $hit['tracker']['id'],
				'name'    => $hit['tracker']['name'],
				'status'  => Scanner::status_for( $hit['tracker']['id'] ),
				'sources' => array_values( array_unique( array_filter( $sources ) ) ),
			];
		}

		return [
			'source_scan_at_utc'    => $report['generated'] ? gmdate( 'c', (int) $report['generated'] ) : null,
			// See this method's docblock. TRUE means every live-check-derived
			// field in this file is frozen, while source-scan-derived fields
			// are not.
			'live_check_paused'     => $paused,
			'live_check_note'       => $paused
				? 'This site is connected to Consentinel Cloud, which manages its consent banner and tracker blocking. The local live check is not running while that is the case, so live_check_at_utc, pages_checked, pages_skipped, pages_truncated_count, pages_errored, detected[].status and trackers[].detection_status are all frozen at the live_check_at_utc timestamp and do not describe the site as at the generated timestamp. source_scan_at_utc and the file-derived fields are current. Consentinel Cloud holds the current measurement of what visitors received; it is not reproduced in this file.'
				: null,
			'live_check_at_utc'     => $report['live_checked'] ? gmdate( 'c', (int) $report['live_checked'] ) : null,
			'pages_checked'         => (int) $report['live_pages_scanned'],
			// A count alone ("5 pages checked") reads as complete coverage
			// when it isn't — the same honesty gap this whole feature exists
			// to fix, just re-created inside the evidence artifact itself if
			// left out. `pages_skipped` names exactly which page labels the
			// time budget (Scanner::LIVE_CHECK_BUDGET_SECONDS) didn't reach,
			// alongside the count for a quick read.
			'pages_skipped_count'   => count( (array) $report['live_skipped'] ),
			'pages_skipped'         => array_values( (array) $report['live_skipped'] ),
			// A second, distinct gap from `pages_skipped`: candidate URLs that
			// never became scan TARGETS at all because Scanner::MAX_SCAN_URLS
			// was already full (Scanner::scan_target_urls()'s $add() cap) —
			// as opposed to `pages_skipped`, which WERE targets but the time
			// budget (Scanner::LIVE_CHECK_BUDGET_SECONDS) ran out before
			// reaching them. On any site with more published URLs than the
			// cap — most of them — leaving this out was itself a positive
			// claim of complete coverage inside a legal artifact.
			'pages_truncated_count' => (int) $report['live_truncated'],
			// Pages that WERE fetched this run but errored (timeout,
			// connection refused, HTTP >=400). Scanner::run_live_check()
			// deliberately does NOT advance live_checked/live_pages_scanned/
			// live_hits when every fetch in a run failed (its total-failure
			// guard) — so pages_checked/detected above can reflect an OLDER
			// successful run, or nothing at all, while this run's failure
			// stays invisible unless it's surfaced here.
			'pages_errored_count'   => count( (array) $report['live_errors'] ),
			'pages_errored'         => array_values( (array) $report['live_errors'] ),
			'detected_count'        => count( $detected ),
			'detected'              => $detected,
		];
	}

	/**
	 * Coverage of the consent log — the count and date range, so counsel can see
	 * what proof-of-consent records exist. The records themselves are exported
	 * separately (Consent log → Download CSV); they are not duplicated here.
	 */
	protected static function consent_log(): array {
		global $wpdb;
		$table = $wpdb->prefix . Consent::LOG_TABLE;

		$total    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$earliest = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i', $table ) );
		$latest   = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(created_at) FROM %i', $table ) );

		return [
			'table'                 => $table,
			'record_count'          => $total,
			'earliest_record_utc'   => $earliest,
			'latest_record_utc'     => $latest,
			'retention_months'      => (int) Settings::get( 'log_retention_months' ),
			'records_exported_here' => false,
			'note'                  => 'Consent records are exported separately via Consent log → Download CSV. Records older than the retention window are purged daily and are not recoverable from this file.',
		];
	}

	/**
	 * Emitted into the file on purpose. This is a configuration record; anyone
	 * reading it as proof of observed behavior is reading it wrong, and the file
	 * should say so in its own voice rather than relying on a cover email.
	 */
	protected static function limitations(): array {
		return [
			'This file records the plugin CONFIGURATION as saved at the generated timestamp. It is not a capture of network traffic and does not establish which trackers did or did not fire for any particular visitor. Only a pre-consent network recording (HAR) can show that.',
			'Enforcement is client-side. Server-side tracking (Meta Conversions API, GA4 Measurement Protocol, server-side GTM, log-based analytics) transmits server-to-server and is invisible to this plugin — it is neither blocked nor recorded here.',
			'Blocking matches a catalog of known tracker domains. A tracker not in the catalog is not blocked and would not appear in this file.',
			'The scan section reflects the last scan that was run, not necessarily the site as it stands at export time. Compare scan timestamps against the generated timestamp.',
			'The integrity hash is generated by this site, on this site. It detects accidental or casual modification of the file; it is not an independent third-party attestation. For custody that does not depend on the site owner, deliver the file to counsel or a third party on generation and have them record the hash on receipt.',
			'Cookie purging on withdrawal is privacy hygiene under CCPA/GDPR. It does not undo a transmission that already occurred and is not itself a CIPA defense.',
			'The "jurisdiction" recorded against each consent record is derived from a country header supplied by a CDN travelling with the visitor\'s own request. It is not authenticated and a visitor can influence it. It is stored as an observation alongside the record, and no enforcement decision is made from it.',
			'This is compliance tooling, not legal advice. Confirm any preservation or disclosure posture with your own counsel.',
		];
	}

	/**
	 * SHA-256 over the canonical encoding of the snapshot object.
	 *
	 * Canonicalization (documented in the file itself so it can be reproduced):
	 * json_encode of the `snapshot` object, keys in emitted order, with
	 * JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE and no pretty-printing.
	 * To verify: take the `snapshot` object from this file, re-encode it that way,
	 * and SHA-256 the result.
	 */
	protected static function integrity( array $snapshot ): array {
		$canonical = wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return [
			'algorithm'        => 'sha256',
			'value'            => hash( 'sha256', (string) $canonical ),
			'covers'           => 'snapshot',
			'canonicalization' => 'json_encode(snapshot) with JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE, keys in emitted order, no pretty-print, then sha256 of the resulting bytes.',
			'note'             => 'Self-generated by the exporting site. Detects accidental modification; not an independent attestation. See snapshot.limitations.',
		];
	}

	/**
	 * Filename for the download: host + UTC stamp, so multiple exports over the
	 * life of a matter sort chronologically and never collide.
	 */
	public static function filename(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = preg_replace( '/[^a-z0-9.\-]/i', '', (string) $host );

		return sprintf( 'consentinel-config-%s-%s.json', $host ?: 'site', gmdate( 'Y-m-d_His' ) );
	}
}
