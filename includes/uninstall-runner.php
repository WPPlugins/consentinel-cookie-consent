<?php
/**
 * Uninstall logic, separated from uninstall.php so it can be exercised by
 * dev/tests/test-uninstall.php without actually uninstalling anything.
 * Including this file defines functions and does nothing else — uninstall.php
 * is what invokes them.
 *
 * THE RULE THIS FILE EXISTS TO ENFORCE: deleting the plugin must not destroy
 * the consent log. Those rows are hashed, timestamped proof-of-consent records
 * — the evidence a CIPA/CCPA defense rests on, retained up to 24 months by
 * design. Before 0.2.50 this ran an unconditional DROP TABLE, so removing the
 * plugin silently destroyed them with no confirmation and no export.
 *
 * Settings and the scan report ARE removed on uninstall. They are configuration,
 * reproducible by reinstalling. The log is not reproducible by anything.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option holding the admin's explicit opt-in to destroy consent data.
 *
 * Deliberately a standalone option rather than a key inside
 * `consentinel_settings`, for two reasons:
 *   1. uninstall deletes `consentinel_settings`, so reading a destructive flag
 *      out of it would be order-dependent on its own teardown.
 *   2. Settings::save() round-trips the whole array through wp_parse_args()
 *      against defaults(), so a flag living there would be rewritten by every
 *      unrelated settings save.
 * A switch whose only job is to permit data destruction should not share
 * storage with banner colours.
 */
const CONSENTINEL_DELETE_DATA_OPTION = 'consentinel_delete_data_on_uninstall';

/**
 * Has the admin explicitly opted in to destroying consent data on uninstall?
 *
 * Strict affirmative only. Note that a loose `if ( $flag )` would be actively
 * dangerous here: the string 'false' is truthy in PHP, so a stray or
 * mis-serialized value would read as permission to delete evidence. Anything
 * that is not an unambiguous yes fails safe toward preservation.
 *
 * @return bool
 */
function consentinel_uninstall_should_delete_data(): bool {
	$flag = get_option( CONSENTINEL_DELETE_DATA_OPTION, '' );

	return $flag === '1' || $flag === 1 || $flag === true;
}

/**
 * While bridged, the consent log is a replica of records Cloud is the system of
 * record for — and Cloud may hold records under a legal hold that Cloud itself
 * will not delete. Destroying the local copy during a hold would defeat exactly
 * the spoliation protection the hold exists for. Fail SAFE: if we are bridged
 * but cannot reach Cloud to learn the hold state, treat it as held. Unbridged
 * sites are unaffected (there is no Cloud hold to honour).
 *
 * @return bool True if consent-log deletion must be refused.
 */
/**
 * Make the Bridge class available on the uninstall path.
 *
 * uninstall.php runs WordPress's minimal uninstall bootstrap
 * ( WP_UNINSTALL_PLUGIN defined ) — the plugin's main consentinel.php, which
 * normally requires class-bridge.php, is NOT loaded on that path. Without
 * this, class_exists() is always false at real uninstall time, the legal-hold
 * guard silently no-ops, and a held site's evidence gets destroyed with
 * nothing erroring anywhere. class-bridge.php is self-contained (no top-level
 * require/use/extends and no code that runs merely by defining the class), so
 * it is safe to load here.
 *
 * Extracted so the hold check and the option cleanup share one implementation:
 * the cleanup runs even when the hold check was short-circuited away (PHP does
 * not evaluate the right-hand side of `$delete_data && …` when $delete_data is
 * false), so it cannot assume the class is already loaded.
 *
 * @return bool Whether the class is available.
 */
function consentinel_uninstall_load_bridge(): bool {
	$bridge_file = __DIR__ . '/class-bridge.php';
	if ( ! class_exists( '\\Consentinel\\Bridge' ) && is_readable( $bridge_file ) ) {
		require_once $bridge_file;
	}
	return class_exists( '\\Consentinel\\Bridge' );
}

/**
 * Same lazy-load as consentinel_uninstall_load_bridge(), generalised for the
 * bookkeeping classes below (Asset_Version, Consent_Health, Scanner). Each is
 * self-contained the same way class-bridge.php is documented above to be — no
 * top-level require/use/extends, no static property initialised from a
 * function call, no code that runs merely by defining the class (verified by
 * reading all three) — so requiring one here at real uninstall time, when
 * consentinel.php never ran and none of them are in memory, is safe and has
 * no side effect beyond making the class's constants available.
 *
 * Not folded into consentinel_uninstall_load_bridge() itself: that function
 * is referenced by name in dev/tests/test-uninstall.php's C1 case and in
 * class-bridge.php's own docblock, and changing its signature would be an
 * unrelated risk to this cleanup.
 *
 * @param string $file Absolute path to the class file under includes/.
 * @param string $fqcn Fully-qualified class name to check/require.
 * @return bool Whether the class is available after this call.
 */
function consentinel_uninstall_require_class( string $file, string $fqcn ): bool {
	if ( ! class_exists( $fqcn ) && is_readable( $file ) ) {
		require_once $file;
	}
	return class_exists( $fqcn );
}

/**
 * The Legal Hold rule, the one implementation behind both uninstall and the
 * admin's Clear Consent Log.
 *
 * 'none'        Not connected to Consentinel Cloud (Legal Hold is a Cloud
 *               feature), or Cloud answered and reports no hold.
 * 'held'        Cloud reports a Legal Hold on this site.
 * 'unconfirmed' Connected, but Cloud did not answer (unreachable, or it
 *               rejected the token). Treated as held: Records are never
 *               destroyed on the strength of a question nobody answered.
 *
 * Asks Cloud live (Bridge::site_status()), never the cached Cloud status, so
 * a hold set a minute ago is seen.
 *
 * @return string 'none', 'held' or 'unconfirmed'.
 */
function consentinel_legal_hold_state(): string {
	if ( ! consentinel_uninstall_load_bridge() || ! \Consentinel\Bridge::is_bridged() ) {
		return 'none';
	}
	$status = \Consentinel\Bridge::site_status();
	if ( empty( $status['ok'] ) ) {
		return 'unconfirmed'; // unreachable while bridged → do not destroy evidence
	}
	return empty( $status['legal_hold'] ) ? 'none' : 'held';
}

function consentinel_uninstall_blocked_by_hold(): bool {
	return 'none' !== consentinel_legal_hold_state();
}

/**
 * Tear down a single site. On multisite this runs once per subsite inside
 * switch_to_blog(), so every option read and every table name resolves against
 * that subsite — the opt-in is therefore per-site, which is correct: one
 * subsite's decision to destroy its evidence must not speak for another's.
 */
function consentinel_uninstall_site(): void {
	global $wpdb;

	$delete_data = consentinel_uninstall_should_delete_data();

	// Configuration — always removed. Reproducible by reinstalling.
	delete_option( 'consentinel_settings' );
	delete_option( 'consentinel_scan_report' );
	delete_option( 'consentinel_db_version' );

	// Bookkeeping — always removed. None of this is consent evidence: it is a
	// client-reported staleness state (Asset_Version), an accumulated record of
	// write FAILURES (Consent_Health — the log itself is the success count, and
	// stays under the evidence guard above), and a short-lived scan secret
	// (Scanner). All three are reproducible by reinstalling, same as the
	// settings above, and "remove all plugin data on uninstall" is a standard
	// wordpress.org review expectation these were missing from.
	if ( consentinel_uninstall_require_class( __DIR__ . '/class-asset-version.php', '\\Consentinel\\Asset_Version' ) ) {
		delete_option( \Consentinel\Asset_Version::REPORT_OPTION );
		delete_option( \Consentinel\Asset_Version::DISMISSED_OPTION );
		delete_transient( \Consentinel\Asset_Version::REPORT_THROTTLE );
	}
	if ( consentinel_uninstall_require_class( __DIR__ . '/class-consent-health.php', '\\Consentinel\\Consent_Health' ) ) {
		delete_option( \Consentinel\Consent_Health::RECORD_OPTION );
		delete_option( \Consentinel\Consent_Health::DISMISSED_OPTION );
		delete_transient( \Consentinel\Consent_Health::COLLAPSE_CACHE );
	}
	// Scanner::PASSTHROUGH_KEY is a 60-second-TTL transient already cleared by
	// Scanner::clear_passthrough_secret() the moment a live-check run ends.
	// Deleting it here is tidiness, not a real leak — the only way it could
	// still be present is an uninstall landing inside that 60-second window
	// mid-run.
	if ( consentinel_uninstall_require_class( __DIR__ . '/class-scanner.php', '\\Consentinel\\Scanner' ) ) {
		delete_transient( \Consentinel\Scanner::PASSTHROUGH_KEY );
	}

	// Evidence — removed ONLY on explicit opt-in AND never under a legal hold.
	if ( $delete_data && ! consentinel_uninstall_blocked_by_hold() ) {
		$table = $wpdb->prefix . 'consentinel_log';
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// Bridge state — always removed, and deliberately AFTER the hold check
	// above, which needs the bridge token still present to ask Cloud whether a
	// legal hold applies. Deleting these first would make every uninstall look
	// unbridged and silently skip the hold guard.
	//
	// This is NOT Bridge::unbridge(): that also schedules a fresh live check
	// (pointless for a plugin being deleted, and it would leave a cron event
	// pointing at code that is about to vanish). The keys come from
	// Bridge::option_keys()/transient_keys() so this list cannot drift from the
	// one unbridge() uses.
	//
	// Until 0.2.66 none of this was cleaned up at all: uninstall removed the
	// four settings options and left eleven bridge rows behind — including
	// consentinel_bridge_token, a live site-scoped bearer credential persisting
	// in wp_options after the plugin was deleted.
	if ( consentinel_uninstall_load_bridge() ) {
		foreach ( \Consentinel\Bridge::option_keys() as $bridge_option ) {
			delete_option( $bridge_option );
		}
		foreach ( \Consentinel\Bridge::transient_keys() as $bridge_transient ) {
			delete_transient( $bridge_transient );
		}
	}

	// Removed last, and unconditionally: a leftover opt-in must not silently
	// arm a future uninstall after a reinstall. A fresh install starts safe.
	delete_option( CONSENTINEL_DELETE_DATA_OPTION );
}

/**
 * Tear down every site this plugin provisioned. Mirrors the loop the plugin
 * already uses for activation (Plugin::activate).
 */
function consentinel_uninstall_all(): void {
	if ( ! is_multisite() ) {
		consentinel_uninstall_site();
		return;
	}

	foreach ( get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) as $site_id ) {
		switch_to_blog( $site_id );
		consentinel_uninstall_site();
		restore_current_blog();
	}
}
