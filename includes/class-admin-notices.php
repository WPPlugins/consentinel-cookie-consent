<?php
namespace Consentinel;

/**
 * Admin_Notices: the plugin's admin warnings as plain-text data.
 *
 * One list for the React admin app. On every other wp-admin screen the
 * admin_notices renderers (Consent_Health, Asset_Version, and Bridge_Admin's
 * severance and stale notices) print from the same methods, so both show the
 * same notices. The autoblock warning has no such renderer: It was printed
 * only inside the PHP Settings and Scan tabs, which the app's screens replaced.
 *
 * Shape: array{id:string, tone:'error'|'warning', title:string, body:string,
 * actions:list<array{label:string, url:string, method:'get'|'post', fields:array<string,string>}>}.
 * Every string is translated plain text, never HTML and never pre-escaped:
 * escaping happens once, at the echo.
 *
 * @package Consentinel
 */

defined( 'ABSPATH' ) || exit;

class Admin_Notices {

	/**
	 * Every notice that applies right now, in display order: autoblock, consent
	 * health, asset version, severance, stale. Each source returns null when it
	 * has nothing to say, which for the four with an admin_notices renderer is
	 * exactly when that renderer prints nothing.
	 *
	 * @return array<int, array>
	 */
	public static function collect(): array {
		// The dismiss links are built off a fixed admin URL, not the request URL:
		// inside a REST response the current request is the REST route, so a link
		// built from it would land on JSON.
		$base = admin_url( 'admin.php?page=consentinel' );

		$notices = [
			self::autoblock_notice(),
			Consent_Health::notice( $base ),
			Asset_Version::notice( $base ),
			Bridge_Admin::severance_notice(),
			Bridge_Admin::stale_notice(),
		];

		return array_values( array_filter( $notices ) );
	}

	/**
	 * Blocking is the whole product. With auto_block off nothing is intercepted,
	 * and under "Block until consent" the banner and log keep working while
	 * trackers fire, so that combination is an error.
	 *
	 * Bridged and published (Bridge::frontend_locked()) the switch decides only
	 * this server's gating, so the notice says that and is a warning: Cloud's
	 * banner keeps blocking in the browser.
	 *
	 * @return array|null Null while "Block trackers" is on.
	 */
	public static function autoblock_notice(): ?array {
		$opts = Settings::get();
		if ( ! empty( $opts['auto_block'] ) ) {
			return null;
		}

		// Bridged and published, the local sentence below is false: Consentinel
		// Cloud's banner still blocks in the browser, so it is not true that
		// "Consentinel intercepts nothing", and the local blocking modes it
		// names are not the ones in force. What the switch still decides is
		// THIS server's gating, so that is all this notice states, in the
		// Overview card's own words. A warning, not the CIPA error: Blocking in
		// the browser continues.
		if ( class_exists( __NAMESPACE__ . '\\Bridge' ) && Bridge::frontend_locked() ) {
			return [
				'id'      => 'autoblock_off',
				'tone'    => 'warning',
				'title'   => __( 'Server-side tracker gating is OFF on this site.', 'consentinel-cookie-consent' ),
				'body'    => __( 'This server is not gating tracker scripts before the page is sent. Blocking in the browser comes from Consentinel Cloud.', 'consentinel-cookie-consent' ),
				'actions' => [
					[
						'label'  => __( 'Compliance & Consent', 'consentinel-cookie-consent' ),
						'url'    => admin_url( 'admin.php?page=consentinel&view=settings' ),
						'method' => 'get',
						'fields' => [],
					],
				],
			];
		}

		$optin = ( 'optin' === Settings::compliance_mode( $opts ) );

		$body = __( 'With “Block Trackers” disabled, Consentinel intercepts nothing: Third-party scripts, pixels, and beacons all fire freely, and the per-tracker Blocking modes on the Scan screen — including “Always block” — are not enforced.', 'consentinel-cookie-consent' );
		if ( $optin ) {
			$body .= ' ' . __( 'Your compliance mode is “Block until consent — everyone”, but nothing is being blocked.', 'consentinel-cookie-consent' )
				. ' ' . __( 'The banner still appears and the consent log still records choices, which creates a false sense of protection: trackers transmit before consent regardless. This is precisely the posture CIPA claims target.', 'consentinel-cookie-consent' );
		}

		return [
			'id'      => 'autoblock_off',
			'tone'    => $optin ? 'error' : 'warning',
			'title'   => __( 'Tracker blocking is OFF — no tracker is being blocked.', 'consentinel-cookie-consent' ),
			'body'    => $body,
			'actions' => [
				[
					'label'  => __( 'Compliance & Consent', 'consentinel-cookie-consent' ),
					'url'    => admin_url( 'admin.php?page=consentinel&view=settings' ),
					'method' => 'get',
					'fields' => [],
				],
			],
		];
	}
}
