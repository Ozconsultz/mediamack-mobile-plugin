<?php
/**
 * Issues Gistwheel bridge tokens for signed-in Mediamack users.
 *
 * The shared secret never leaves the server. This endpoint is authenticated
 * by a normal Mediamack plugin token and performs an internal REST request to
 * the private bridge plugin.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Bridge_SSO {

	const NS = 'mediamack/v1';

	/**
	 * Registers REST routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the bridge-token endpoint.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/auth/bridge-token',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'issue' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
			)
		);
	}

	/**
	 * Exchanges the current plugin session for a bridge token.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function issue() {
		$secret = MM_Settings::bridge_secret();
		if ( '' === $secret ) {
			return new WP_Error( 'mm_bridge_not_configured', __( 'The Gistwheel bridge is not configured on this site.', 'mediamack-mobile' ), array( 'status' => 503 ) );
		}
		if ( ! function_exists( 'rest_do_request' ) ) {
			return new WP_Error( 'mm_bridge_unavailable', __( 'The WordPress REST API is unavailable.', 'mediamack-mobile' ), array( 'status' => 503 ) );
		}

		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID ) {
			return new WP_Error( 'mm_unauthorized', __( 'Please sign in.', 'mediamack-mobile' ), array( 'status' => 401 ) );
		}

		$now = time();
		$payload = array(
			'email'             => (string) $user->user_email,
			'mediamack_user_id' => (int) $user->ID,
			'display_name'      => (string) $user->display_name,
			'user_login'        => (string) $user->user_login,
			'avatar_url'        => get_avatar_url( (int) $user->ID, array( 'size' => 96 ) ),
			'iat'               => $now,
			'exp'               => $now + 240,
			'nonce'             => self::nonce(),
		);

		$raw = class_exists( 'GMB_Crypto' )
			? GMB_Crypto::canonical_json( $payload )
			: self::canonical_json( $payload );
		$signature = class_exists( 'GMB_Crypto' )
			? GMB_Crypto::sign( $raw, $secret )
			: self::base64url_encode( hash_hmac( 'sha256', $raw, $secret, true ) );

		$request = new WP_REST_Request( 'POST', '/gistwheel-bridge/v1/auth/sso-exchange' );
		$request->set_param( 'payload', $raw );
		$request->set_param( 'signature', $signature );
		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			$error = $response->as_error();
			return new WP_Error(
				'mm_bridge_exchange_failed',
				$error->get_error_message(),
				array( 'status' => 502 )
			);
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || empty( $data['token'] ) ) {
			return new WP_Error( 'mm_bridge_bad_response', __( 'The bridge did not return a token.', 'mediamack-mobile' ), array( 'status' => 502 ) );
		}

		return rest_ensure_response(
			array(
				'token'     => (string) $data['token'],
				'expiresAt' => (string) ( $data['expiresAt'] ?? '' ),
				'user'      => isset( $data['user'] ) ? $data['user'] : null,
			)
		);
	}

	/**
	 * Generates a replay-protection nonce.
	 *
	 * @return string
	 */
	private static function nonce() {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( Exception $e ) {
			return md5( wp_generate_password( 32, true, true ) . microtime( true ) );
		}
	}

	/**
	 * Deterministic JSON fallback when the bridge class is unavailable.
	 *
	 * @param mixed $value Data.
	 * @return string
	 */
	private static function canonical_json( $value ) {
		if ( is_array( $value ) ) {
			ksort( $value, SORT_STRING );
			foreach ( $value as &$item ) {
				$item = self::canonical_json( $item );
			}
			unset( $item );
		}
		return function_exists( 'wp_json_encode' )
			? (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
			: (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Base64url encoder fallback.
	 *
	 * @param string $value Raw bytes.
	 * @return string
	 */
	private static function base64url_encode( $value ) {
		return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' );
	}
}
