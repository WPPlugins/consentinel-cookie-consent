<?php
/**
 * Scan blind spots — what the local scan provably cannot see on THIS site.
 *
 * The source scan reads files and the live check reads server-rendered HTML;
 * neither executes JavaScript. A tag-manager container is therefore visible
 * while the tags it loads are not. This turns that permanent, general
 * limitation into a specific, evidence-backed finding.
 *
 * Deliberately free of WordPress calls and of user-facing strings: the
 * rendering layer owns translation, and dev/tests/test-blind-spots.php
 * exercises this file with no WordPress bootstrap. Keep it that way.
 *
 * NOT in includes/trackers.php on purpose — the cloud repo generates its
 * tracker catalog from that file (`npm run catalog`), so this stays out of
 * that extraction surface.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Catalog ids for trackers that load OTHER trackers. Their presence means the
 * scan's tracker list is knowably incomplete, because the payload is chosen
 * server-side by the container vendor and injected at runtime.
 *
 * @return string[]
 */
function consentinel_container_tracker_ids(): array {
	return [ 'gtm', 'segment' ];
}

/**
 * Which blind spots apply to a given scan report.
 *
 * Returns a list of [ 'id' => string, 'trackers' => string[] ]:
 *   'unverified' — source hits exist but no live check has ever run. Takes
 *                  precedence: until the free live check has run, no stronger
 *                  claim about this site is warranted.
 *   'container'  — a container tracker is VERIFIED LOADING. Presence in a
 *                  source file alone is not enough; a dormant container is
 *                  not a live blind spot.
 *
 * @param array $report Shape per Scanner::get_report().
 * @return array<int, array{id: string, trackers: string[]}>
 */
function consentinel_blind_spots( array $report ): array {
	$hits = isset( $report['hits'] ) && is_array( $report['hits'] ) ? $report['hits'] : [];

	if ( empty( $report['live_checked'] ) ) {
		return empty( $hits ) ? [] : [
			[
				'id'       => 'unverified',
				'trackers' => [],
			],
		];
	}

	$containers = consentinel_container_tracker_ids();
	$live       = isset( $report['live_hits'] ) && is_array( $report['live_hits'] ) ? $report['live_hits'] : [];
	$names      = [];

	foreach ( $hits as $hit ) {
		if ( ! is_array( $hit ) || ! isset( $hit['tracker'] ) || ! is_array( $hit['tracker'] ) ) {
			continue;
		}
		$id = isset( $hit['tracker']['id'] ) ? (string) $hit['tracker']['id'] : '';
		if ( $id === '' || ! in_array( $id, $containers, true ) ) {
			continue;
		}
		if ( ! in_array( $id, $live, true ) ) {
			continue;
		}
		$name         = isset( $hit['tracker']['name'] ) && $hit['tracker']['name'] !== ''
			? (string) $hit['tracker']['name']
			: $id;
		$names[ $id ] = $name;
	}

	return empty( $names ) ? [] : [
		[
			'id'       => 'container',
			'trackers' => array_values( $names ),
		],
	];
}
