<?php
namespace Consentinel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves the domain-proof challenge Cloud fetches from the registered domain
 * (pairing spec §5). Public read: the challenge is a one-time nonce that proves
 * nothing on its own — Cloud only trusts it when fetched from the domain it
 * registered. Namespace/version match the existing consent route.
 */
class Bridge_Rest {

	public static function register_routes(): void {
		register_rest_route(
			Consent::REST_NAMESPACE,
			'/challenge',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'challenge' ],
			]
		);

		register_rest_route(
			Consent::REST_NAMESPACE,
			'/config-poke',
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'config_poke' ],
			]
		);
	}

	public static function challenge( \WP_REST_Request $req ) {
		$token = Bridge::challenge_token();
		if ( $token === '' ) {
			return new \WP_REST_Response( [ 'error' => 'not_bridged' ], 404 );
		}
		return new \WP_REST_Response( [ 'challenge' => $token ], 200 );
	}

	/**
	 * Unauthenticated "config changed" poke from Cloud (config-delivery spec
	 * §3.1). Deliberately inert: the body is never read, and the only effect
	 * is scheduling the same authenticated pull the daily cron runs — so a
	 * forged or replayed poke can at worst refresh the config. 30s debounce
	 * in schedule_pull() bounds even that.
	 */
	public static function config_poke( \WP_REST_Request $req ) {
		$result = Bridge::schedule_pull();
		if ( 'not_bridged' === $result ) {
			return new \WP_REST_Response( [ 'error' => 'not_bridged' ], 404 );
		}
		return new \WP_REST_Response( [ 'status' => $result ], 202 );
	}
}
