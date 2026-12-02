<?php
/**
 * Plugin Name: Consentinel Cookie Consent
 * Plugin URI:  https://consentinel.co
 * Description: CIPA-focused cookie consent that blocks non-essential trackers before consent, with a local banner, scanner, GPC, and optional Cloud sync.
 * Version:     0.2.83
 * Author:      sliStudios Web Development
 * Author URI:  https://slistudios.com
 * License:     GPL-2.0-or-later
 * Text Domain: consentinel-cookie-consent
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 6.8
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TWO ACTIVE COPIES OF THIS PLUGIN IS A FATAL, NOT A CONFLICT — and this bail
 * is what turns it back into a conflict.
 *
 * Everything below `require_once`s 17 files declaring 17 classes. `require_once`
 * de-duplicates by FILE PATH, so two plugin FOLDERS are two paths and both
 * load: `PHP Fatal error: Cannot redeclare class Consentinel\Consent`, exit
 * 255. The site white-screens. Proven 2026-08-17.
 *
 * It is reachable in practice, not hypothetically. Existing manual installs
 * live in `consentinel/`; a wordpress.org install lands in
 * `consentinel-cookie-consent/`. A customer who installs from the directory
 * alongside a manual install takes their whole site down — a HARDER failure
 * than the documented double-banner hazard, which merely degrades.
 *
 * With this bail the second copy loads nothing, and the first copy runs
 * normally. One banner, one blocker, one consent log.
 *
 * HONEST LIMIT, and it matters for exactly the case that motivated this: the
 * bail only helps when the copy carrying it loads SECOND. WordPress loads
 * plugins in `active_plugins` order, which nothing here controls. So an old
 * `consentinel/` build (which has no bail) loading second still redeclares and
 * still white-screens. This makes the failure survivable in the orders it can
 * see; it cannot fix a copy that predates it. Both copies at this version or
 * later are safe in either order.
 */
if ( defined( 'CONSENTINEL_VERSION' ) ) {
	// Tell the operator, because a silently inert duplicate is its own trap:
	// they would see two Consentinel entries on the Plugins screen with no
	// indication which one is running, or that one is doing nothing at all.
	//
	// A NAMED function, not a closure, because Consentinel's own admin screen
	// calls remove_all_actions('admin_notices') and re-adds an allowlist by
	// callable — an anonymous callback cannot be re-added, so it would render
	// on every admin screen EXCEPT the one an operator investigating this is
	// standing on. That exact bug has already shipped twice here.
	if ( ! function_exists( 'consentinel_duplicate_install_notice' ) ) {
		/**
		 * Renders the duplicate-install warning. Strings are built inside the
		 * callback, not at file scope: this runs before `init`, and translating
		 * early triggers WordPress 6.7+'s _load_textdomain_just_in_time notice.
		 */
		function consentinel_duplicate_install_notice() {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			$running  = defined( 'CONSENTINEL_FILE' ) ? plugin_basename( CONSENTINEL_FILE ) : '';
			$inactive = plugin_basename( __FILE__ );
			echo '<div class="notice notice-error"><p><strong>'
				. esc_html__( 'Consentinel is installed twice.', 'consentinel-cookie-consent' )
				. '</strong> '
				. esc_html__( 'Only one copy is running; the other is doing nothing. Deactivate and delete the duplicate — leaving both active risks a fatal error on the next update.', 'consentinel-cookie-consent' )
				. '</p><p><code>' . esc_html( $running ) . '</code> '
				. esc_html__( '— running', 'consentinel-cookie-consent' )
				. '<br><code>' . esc_html( $inactive ) . '</code> '
				. esc_html__( '— loaded but inert', 'consentinel-cookie-consent' )
				. '</p></div>';
		}
	}
	add_action( 'admin_notices', 'consentinel_duplicate_install_notice' );
	return;
}

define( 'CONSENTINEL_VERSION', '0.2.83' );
define( 'CONSENTINEL_FILE', __FILE__ );
define( 'CONSENTINEL_DIR', plugin_dir_path( __FILE__ ) );
define( 'CONSENTINEL_URL', plugin_dir_url( __FILE__ ) );

require_once CONSENTINEL_DIR . 'includes/trackers.php';
require_once CONSENTINEL_DIR . 'includes/blind-spots.php';
require_once CONSENTINEL_DIR . 'includes/class-bridge.php';
require_once CONSENTINEL_DIR . 'includes/class-cloud-policy.php';
require_once CONSENTINEL_DIR . 'includes/class-bridge-rest.php';
require_once CONSENTINEL_DIR . 'includes/class-bridge-admin.php';
require_once CONSENTINEL_DIR . 'includes/class-settings.php';
require_once CONSENTINEL_DIR . 'includes/class-scanner.php';
require_once CONSENTINEL_DIR . 'includes/class-consent.php';
require_once CONSENTINEL_DIR . 'includes/class-asset-version.php';
require_once CONSENTINEL_DIR . 'includes/class-consent-health.php';
require_once CONSENTINEL_DIR . 'includes/class-export.php';
require_once CONSENTINEL_DIR . 'includes/class-frontend.php';
require_once CONSENTINEL_DIR . 'includes/class-admin-service.php';
require_once CONSENTINEL_DIR . 'includes/class-admin-notices.php';
require_once CONSENTINEL_DIR . 'includes/class-admin-view.php';
require_once CONSENTINEL_DIR . 'includes/class-admin-rest.php';
require_once CONSENTINEL_DIR . 'includes/class-admin.php';
require_once CONSENTINEL_DIR . 'includes/class-blocks.php';
require_once CONSENTINEL_DIR . 'includes/class-elementor.php';
require_once CONSENTINEL_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, [ 'Consentinel\\Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'Consentinel\\Plugin', 'deactivate' ] );

add_action(
	'plugins_loaded',
	static function () {
		Consentinel\Plugin::instance()->boot();
	}
);
