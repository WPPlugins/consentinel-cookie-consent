<?php
/**
 * Plugin uninstall entry point.
 *
 * The consent log is PRESERVED unless the admin explicitly opted in to
 * destroying it (Consent log → "Data on uninstall"). The rule and the
 * reasoning live in includes/uninstall-runner.php, which is kept separate so
 * the teardown can be exercised by dev/tests/test-uninstall.php without
 * actually uninstalling the plugin.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/uninstall-runner.php';

consentinel_uninstall_all();
