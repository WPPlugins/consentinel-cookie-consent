<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Plugin {

	const DB_VERSION     = '3'; // 3: gpc + gpc_signal columns on the log (0.2.81)
	const DB_VERSION_KEY = 'consentinel_db_version';

	protected static $instance;

	public static function instance(): self {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot(): void {
		( new Frontend() )->hooks();
		// Registered regardless of bridge status: the hosted policy is keyed
		// by domain, so a Cloud site with a manual snippet gets it too.
		Cloud_Policy::register();
		if ( is_admin() ) {
			( new Admin() )->hooks();
			Bridge_Admin::hooks();
			Asset_Version::hooks();
			Consent_Health::hooks();
		}
		add_action( 'rest_api_init', [ Consent::class, 'register_routes' ] );
		add_action( 'rest_api_init', [ Asset_Version::class, 'register_routes' ] );
		add_action( 'rest_api_init', [ \Consentinel\Bridge_Rest::class, 'register_routes' ] );
		add_action( 'rest_api_init', [ Admin_Rest::class, 'register_routes' ] );

		( new Blocks() )->hooks();
		( new Elementor_Integration() )->hooks();

		// When network-activated, set up any subsite created after this
		// plugin was activated. Each site is provisioned independently and
		// keeps its own settings — this only creates the table/crons/defaults.
		if ( is_multisite() ) {
			add_action( 'wp_initialize_site', [ __CLASS__, 'on_new_site' ], 20 );
		}

		// Self-heal: ensure THIS site's log table, default settings, and cron
		// events exist. Runs its work once per DB version, then no-ops on
		// every later request (the flag is an autoloaded option). This is what
		// covers subsites that were network-activated before this version, or
		// where the activation loop timed out on a large network.
		if ( get_option( self::DB_VERSION_KEY ) !== self::DB_VERSION ) {
			self::setup_site();
			update_option( self::DB_VERSION_KEY, self::DB_VERSION, false );
		}
	}

	/**
	 * Provision the current site: log table, default settings (only if none
	 * exist — never overwrites a site's own choices), and cron events. Safe
	 * to call repeatedly; every step is guarded.
	 */
	protected static function setup_site(): void {
		// Carry data over from the plugin's former name (Consent Guard) so a
		// rename doesn't orphan a site's settings or its proof-of-consent log.
		self::maybe_migrate_legacy();

		Consent::create_log_table();

		if ( get_option( Settings::OPTION_KEY, null ) === null ) {
			// Settings::defaults() translates three strings (banner title,
			// banner message, do-not-sell text), and translating before 'init'
			// is a _doing_it_wrong() on WP 6.7+ (just-in-time textdomain
			// loading). This method's most common caller is boot() on
			// 'plugins_loaded' — which IS before init — via the DB-version
			// self-heal, so seeding inline here would trip it on every fresh
			// install the moment wp.org hosts a translation. (Latent today
			// only because no translation files exist yet; wp.org hosting is
			// exactly what arms it.) Deferring also seeds the TRANSLATED
			// strings on localized sites, where an early inline call would
			// bake the English source into the option.
			//
			// The closure re-checks the option at fire time (a racing save in
			// the same request must win), and the deferred branch only ever
			// runs from the plugins_loaded path — activate() and on_new_site()
			// run post-init and take the immediate branch, so the callback
			// can never fire after a switch_to_blog() has been undone.
			$seed = static function (): void {
				if ( get_option( Settings::OPTION_KEY, null ) === null ) {
					Settings::save( Settings::defaults() );
				}
			};
			if ( did_action( 'init' ) ) {
				$seed();
			} else {
				add_action( 'init', $seed );
			}
		}

		// Weekly recurring source scan (first run ~30s out). Scanner::run()
		// chains a live check internally, so this one cron keeps both the
		// catalog hits and the active-tracker chips fresh.
		if ( ! wp_next_scheduled( 'consentinel_scan' ) ) {
			wp_schedule_event( time() + 30, 'weekly', 'consentinel_scan' );
		}
		if ( ! wp_next_scheduled( 'consentinel_purge_log' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'consentinel_purge_log' );
		}

		// A bridged site keeps its token across deactivate/reactivate, so the
		// daily config-sync cron must self-heal here too — handle_callback()
		// only schedules it at connect time, and clear_site_crons() removed it
		// at deactivation. Without this, one reactivation cycle silently kills
		// the reconciliation fallback for the best-effort publish poke.
		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::is_bridged() && ! wp_next_scheduled( 'consentinel_bridge_sync' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'consentinel_bridge_sync' );
		}
	}

	protected static function clear_site_crons(): void {
		wp_clear_scheduled_hook( 'consentinel_scan' );
		wp_clear_scheduled_hook( 'consentinel_purge_log' );
		wp_clear_scheduled_hook( 'consentinel_bridge_sync' );
		wp_clear_scheduled_hook( 'consentinel_bridge_pull' );
		// One-shot, scheduled by the severance paths (Bridge::unbridge(),
		// Bridge::maybe_auto_revert()). Cleared here for the same reason as
		// the others: a pending event whose add_action() is gone on
		// deactivation is inert litter in the cron array.
		wp_clear_scheduled_hook( Scanner::LIVE_CHECK_HOOK );
	}

	/**
	 * One-time migration from the plugin's previous name ("Consent Guard").
	 * Copies options and renames the consent log table so nothing is lost
	 * when the plugin folder/identifiers change. Idempotent: once the new
	 * keys/table exist and the legacy ones are gone, every step no-ops.
	 * Runs per-site (inside switch_to_blog on multisite), so it uses the
	 * current site's prefix.
	 */
	protected static function maybe_migrate_legacy(): void {
		global $wpdb;

		// Options: copy legacy value to the new key if the new one is unset,
		// then remove the legacy key.
		$option_map = [
			'consent_guard_settings'    => 'consentinel_settings',
			'consent_guard_scan_report' => 'consentinel_scan_report',
		];
		foreach ( $option_map as $old => $new ) {
			$legacy = get_option( $old, null );
			if ( $legacy !== null && get_option( $new, null ) === null ) {
				update_option( $new, $legacy, false );
			}
			delete_option( $old );
		}
		delete_option( 'consent_guard_db_version' );

		// Consent log: rename the legacy table to the new name if the new
		// table doesn't exist yet (preserves proof-of-consent history).
		$old_table = $wpdb->prefix . 'consent_guard_log';
		$new_table = $wpdb->prefix . 'consentinel_log';
		$old_like  = $wpdb->esc_like( $old_table );
		$new_like  = $wpdb->esc_like( $new_table );
		$has_old   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_like ) );
		$has_new   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_like ) );
		if ( $has_old && ! $has_new ) {
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old_table, $new_table ) );
		}

		// Retire the legacy cron hooks (new ones are scheduled by setup_site).
		wp_clear_scheduled_hook( 'consent_guard_scan' );
		wp_clear_scheduled_hook( 'consent_guard_purge_log' );
	}

	/**
	 * @param bool $network_wide Passed by WordPress: true when the plugin is
	 *                           network-activated across a multisite.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			// Provision every existing subsite so consent logging and crons
			// work everywhere the moment it's network-activated. Each site
			// still gets only its own defaults and manages itself thereafter.
			foreach ( self::all_site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				self::setup_site();
				update_option( self::DB_VERSION_KEY, self::DB_VERSION, false );
				restore_current_blog();
			}
			return;
		}
		self::setup_site();
		update_option( self::DB_VERSION_KEY, self::DB_VERSION, false );
	}

	public static function deactivate( $network_wide = false ): void {
		// Deliberately does NOT unbridge here (removed — it did in an
		// earlier revision of this slice). WordPress always runs
		// deactivation before deletion, so unbridging on deactivate clears
		// consentinel_bridge_token before uninstall.php ever executes —
		// which blinds consentinel_uninstall_blocked_by_hold() to an active
		// Cloud legal hold, the exact spoliation guard this plugin exists to
		// keep intact. There is also no "final backfill" to justify it: Path
		// A has no Cloud-side replica to reconcile before the token
		// disappears (that arrives with the log-sync slice, per pairing spec
		// §7 — nothing to back up yet). A future log-sync slice can
		// reintroduce a deliberate deactivation → backfill → unbridge flow
		// that reconciles with the uninstall guard instead of racing it.
		// Deactivation is therefore reversible: reactivating a bridged site
		// keeps it bridged.

		if ( is_multisite() && $network_wide ) {
			foreach ( self::all_site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				self::clear_site_crons();
				restore_current_blog();
			}
			return;
		}
		self::clear_site_crons();
	}

	/**
	 * Provision a newly-created subsite when the plugin is network-active.
	 * Fires on wp_initialize_site (after the site's tables are populated).
	 *
	 * @param \WP_Site $new_site
	 */
	public static function on_new_site( $new_site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( CONSENTINEL_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $new_site->blog_id );
		self::setup_site();
		update_option( self::DB_VERSION_KEY, self::DB_VERSION, false );
		restore_current_blog();
	}

	protected static function all_site_ids(): array {
		return get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		);
	}
}

add_action( 'consentinel_scan', [ Scanner::class, 'run' ] );
// Out-of-band live check. Scheduled as a one-shot by the severance paths so
// they never block on a ~20-second synchronous fetch loop; see
// Scanner::LIVE_CHECK_HOOK for why, and why the name is a constant.
add_action( Scanner::LIVE_CHECK_HOOK, [ Scanner::class, 'run_live_check' ] );
add_action( 'consentinel_purge_log', [ Consent::class, 'purge_old_records' ] );
add_action( 'consentinel_bridge_pull', [ Bridge::class, 'pull_config' ] );
// Daily reconciliation AND the severance decision (spec §4). The poke hook
// above stays on bare pull_config(): it records evidence but must never be
// able to trigger a teardown.
add_action( 'consentinel_bridge_sync', [ Bridge::class, 'daily_sync' ] );
