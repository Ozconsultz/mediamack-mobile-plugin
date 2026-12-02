<?php
/**
 * Signed relay for message push notifications.
 *
 * The public endpoint accepts an envelope containing a raw JSON payload and
 * its base64url HMAC-SHA256 signature. Only the BRIDGE_SECRET constant is
 * used. No secret, token or device information is ever returned or logged.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Push_Relay {

	const NS = 'mediamack/v1';

	/** Accepted clock skew for the issued-at time, in seconds. */
	const MAX_SKEW = 60;

	/** Maximum payload lifetime, in seconds. */
	const MAX_TTL = 300;

	/** Minimum nonce length. */
	const MIN_NONCE_LENGTH = 12;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the public relay route.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/push/relay',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'relay' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Verifies a signed relay envelope and sends one push notification.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function relay( $request ) {
		$envelope = $request->get_json_params();
		if ( ! is_array( $envelope ) ) {
			$envelope = $request->get_body_params();
		}
		$envelope = is_array( $envelope ) ? $envelope : array();

		$payload   = $envelope['payload'] ?? '';
		$signature = $envelope['signature'] ?? '';

		if ( ! is_string( $payload ) || '' === $payload ) {
			return self::error( 'mm_relay_invalid_payload', __( 'The relay payload is invalid.', 'mediamack-mobile' ), 400 );
		}
		if ( ! is_string( $signature ) || '' === $signature ) {
			return self::error( 'mm_relay_bad_signature', __( 'The relay signature is invalid.', 'mediamack-mobile' ), 401 );
		}

		$secret = self::secret();
		if ( '' === $secret || ! self::verify_signature( $payload, $signature, $secret ) ) {
			return self::error( 'mm_relay_bad_signature', __( 'The relay signature is invalid.', 'mediamack-mobile' ), 401 );
		}

		$data = json_decode( $payload, true );
		if ( ! is_array( $data ) ) {
			return self::error( 'mm_relay_invalid_payload', __( 'The relay payload is invalid.', 'mediamack-mobile' ), 400 );
		}

		$to_user_id = absint( $data['toUserId'] ?? 0 );
		$broadcast  = filter_var( $data['broadcast'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$title      = self::text_value( $data['title'] ?? '' );
		$body       = self::text_value( $data['body'] ?? '' );
		$raw_push   = $data['data'] ?? array();

		if ( ! $broadcast && $to_user_id <= 0 ) {
			return self::error( 'mm_relay_invalid_payload', __( 'The relay payload is invalid.', 'mediamack-mobile' ), 400 );
		}
		if ( $broadcast && $to_user_id > 0 ) {
			return self::error( 'mm_relay_invalid_payload', __( 'The relay payload is invalid.', 'mediamack-mobile' ), 400 );
		}

		$push_data = array();
		foreach ( array( 'type', 'notificationType', 'threadId', 'messageId', 'url', 'postId', 'topicId', 'replyId', 'commentId', 'mediaId', 'event', 'objectId' ) as $key ) {
			if ( isset( $raw_push[ $key ] ) && is_scalar( $raw_push[ $key ] ) ) {
				$push_data[ $key ] = self::text_value( $raw_push[ $key ] );
			}
		}

		$now = time();
		$iat = self::integer_value( $data['iat'] ?? 0 );
		$exp = self::integer_value( $data['exp'] ?? 0 );

		if ( $exp <= $iat || abs( $now - $iat ) > self::MAX_SKEW || $exp > $iat + self::MAX_TTL || $exp <= $now ) {
			return self::error( 'mm_relay_invalid_window', __( 'The relay payload has expired.', 'mediamack-mobile' ), 400 );
		}

		$nonce = self::text_value( $data['nonce'] ?? '' );
		if ( strlen( $nonce ) < self::MIN_NONCE_LENGTH ) {
			return self::error( 'mm_relay_invalid_payload', __( 'The relay payload is invalid.', 'mediamack-mobile' ), 400 );
		}

		if ( self::claim_nonce( $nonce, $exp, $secret ) ) {
			return self::error( 'mm_relay_replay', __( 'The relay payload was already used.', 'mediamack-mobile' ), 409 );
		}

		if ( ! class_exists( 'MM_Push' ) || ! method_exists( 'MM_Push', 'send' ) ) {
			return self::error( 'mm_relay_unavailable', __( 'Push delivery is unavailable.', 'mediamack-mobile' ), 503 );
		}

		$sent = MM_Push::send( $title, $body, $push_data, $broadcast ? 0 : $to_user_id );
		$accepted = $sent > 0;
		$delivery_code = 'expo_accepted';
		if ( ! $accepted ) {
			$summary       = MM_Push_Diagnostics::summary();
			$delivery_code = sanitize_key( (string) ( $summary['lastExpo']['code'] ?? '' ) );
			if ( '' === $delivery_code ) {
				$delivery_code = 'expo_rejected';
			}
		}
		MM_Push_Diagnostics::record_relay_result( 200, $delivery_code, $accepted, $broadcast );

		if ( ! $accepted ) {
			return self::error(
				'mm_push_relay_rejected',
				__( 'The push service did not accept the notification.', 'mediamack-mobile' ),
				502,
				array( 'deliveryCode' => $delivery_code )
			);
		}

		return rest_ensure_response(
			array(
				'ok'   => true,
				'sent' => (int) $sent,
			)
		);
	}

	/**
	 * Reads the shared secret from the wp-config constant only.
	 *
	 * @return string
	 */
	private static function secret() {
		if ( ! defined( 'BRIDGE_SECRET' ) ) {
			return '';
		}

		$value = constant( 'BRIDGE_SECRET' );
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Verifies a base64url HMAC-SHA256 signature over the exact raw payload.
	 *
	 * @param string $payload   Raw signed bytes.
	 * @param string $signature Supplied signature.
	 * @param string $secret    Shared secret.
	 * @return bool
	 */
	private static function verify_signature( $payload, $signature, $secret ) {
		$expected = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $payload, $secret, true ) ), '+/', '-_' ), '=' );

		return hash_equals( $expected, $signature );
	}

	/**
	 * Atomically claims a signed nonce until just after the payload expires.
	 *
	 * The key includes the expiry, so the claim can never be needed after the
	 * signature window closes. `add_option()` provides the atomic claim for the
	 * normal database-transient path; `wp_cache_add()` does the same when a
	 * persistent object cache is active.
	 *
	 * @param string $nonce  Signed nonce.
	 * @param int    $exp    Payload expiry as a Unix timestamp.
	 * @param string $secret Shared secret, used to scope the nonce to this site.
	 * @return bool True when this nonce was already accepted.
	 */
	private static function claim_nonce( $nonce, $exp, $secret ) {
		$key = 'mm_push_relay_' . hash( 'sha256', $nonce . '|' . $secret . '|' . $exp );
		$now = time();

		// Cover the accepted future-iat window, with a short cleanup margin.
		$ttl = max( 1, min( self::MAX_TTL + self::MAX_SKEW + 30, ( $exp - $now ) + 30 ) );

		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return ! function_exists( 'wp_cache_add' ) || ! wp_cache_add( $key, 1, 'transient', $ttl );
		}

		// get_transient() also removes an expired claim before we try to claim it.
		if ( false !== get_transient( $key ) ) {
			return true;
		}

		/*
		 * Claim the transient value option atomically. Checking only
		 * get_transient() is unsafe because the timeout can exist before the
		 * value is written.
		 */
		if ( ! add_option( '_transient_' . $key, 1, '', 'no' ) ) {
			return true;
		}

		set_transient( $key, 1, $ttl );
		return false;
	}

	/**
	 * Normalizes a scalar text field.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function text_value( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$text = (string) $value;
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $text ) : trim( $text );
	}

	/**
	 * Normalizes an integer timestamp field.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private static function integer_value( $value ) {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Builds a relay error without exposing secrets or device tokens.
	 *
	 * @param string $code    Error code.
	 * @param string $message Public message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status, array $extra = array() ) {
		return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) );
	}
}
