<?php
/**
 * Native email one-time-code sign-in.
 *
 * This is an app-facing REST wrapper owned by the companion plugin. It does
 * not modify or call the existing site login plugins directly.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_OTP {

	const NS           = 'mediamack/v1';
	const TTL          = 600;
	const MAX_ATTEMPTS = 5;
	const STATE_PREFIX = 'mm_otp_gwr_state_';
	const VERIFY_PREFIX = 'mm_otp_gwr_verify_';

	/**
	 * Registers REST routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the request and verify endpoints.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/auth/otp/request',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'request_code' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/auth/otp/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'verify_code' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Sends a six-digit sign-in code to an existing WordPress email address.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function request_code( $request ) {
		if ( '0' === MM_Settings::option( 'otp_enabled' ) ) {
			return self::error( 'mm_otp_disabled', __( 'Email sign-in codes are turned off for this site.', 'mediamack-mobile' ), 403 );
		}

		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return self::error( 'mm_otp_invalid_email', __( 'Enter a valid email address.', 'mediamack-mobile' ), 400 );
		}

		$key = self::transient_key( $email );
		if ( (int) get_transient( 'mm_otp_send_' . $key ) >= 3 ) {
			return self::error( 'mm_too_many_attempts', __( 'Too many codes requested. Please try again in a few minutes.', 'mediamack-mobile' ), 429 );
		}
		set_transient( 'mm_otp_send_' . $key, (int) get_transient( 'mm_otp_send_' . $key ) + 1, 15 * MINUTE_IN_SECONDS );

		// Reuse the site's existing Reviews Pro email login when available. It
		// owns the email template, challenge storage and registration policy.
		if ( self::gwr_available() ) {
			$state = self::gwr_state( $email );
			$sent  = self::call_private( 'GWR_Email_Login', 'send_code', array( $email, $state ) );
			if ( is_wp_error( $sent ) ) {
				return $sent;
			}

			return rest_ensure_response(
				array(
					'sent'      => true,
					'message'   => __( 'Check your inbox for a sign-in code. It expires in 10 minutes.', 'mediamack-mobile' ),
					'expiresIn' => self::TTL,
					'source'    => 'gwr-email-login',
				)
			);
		}

		$user = get_user_by( 'email', $email );
		if ( ! $user && ! get_option( 'users_can_register' ) ) {
			// Do not disclose account existence. Still send a generic response.
			return rest_ensure_response( array( 'sent' => true, 'message' => __( 'If this email can sign in, a code is on its way.', 'mediamack-mobile' ) ) );
		}

		try {
			$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		} catch ( Exception $e ) {
			$code = str_pad( (string) wp_rand( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		}

		set_transient(
			$key,
			array(
				'hash'    => self::hash_code( $email, $code ),
				'email'   => $email,
				'attempts' => 0,
				'expires' => time() + self::TTL,
			),
			self::TTL
		);
		$subject = sprintf( __( '[%s] Your sign-in code', 'mediamack-mobile' ), wp_specialchars_decode( get_bloginfo( 'name' ) ) );
		$message = sprintf(
			/* translators: %s: six-digit code */
			__( 'Your Mediamack sign-in code is %s. It expires in 10 minutes. If you did not request it, you can ignore this email.', 'mediamack-mobile' ),
			$code
		);

		wp_mail( $email, $subject, $message );

		return rest_ensure_response(
			array(
				'sent'    => true,
				'message' => __( 'If this email can sign in, a code is on its way.', 'mediamack-mobile' ),
				'expiresIn' => self::TTL,
			)
		);
	}

	/**
	 * Verifies a code and returns a normal plugin session.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function verify_code( $request ) {
		if ( '0' === MM_Settings::option( 'otp_enabled' ) ) {
			return self::error( 'mm_otp_disabled', __( 'Email sign-in codes are turned off for this site.', 'mediamack-mobile' ), 403 );
		}

		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$code  = preg_replace( '/\D/', '', (string) $request->get_param( 'code' ) );
		if ( ! is_email( $email ) || 6 !== strlen( $code ) ) {
			return self::error( 'mm_otp_invalid_code', __( 'Enter the six-digit code from your email.', 'mediamack-mobile' ), 400 );
		}

		if ( self::gwr_available() ) {
			$state_key = self::gwr_state_key( $email );
			$state     = get_transient( $state_key );
			if ( ! GWR_Auth_State::is_valid_token( $state ) ) {
				return self::error( 'mm_otp_expired', __( 'That code has expired. Request a new one.', 'mediamack-mobile' ), 400 );
			}

			$verify_key = self::gwr_verify_key( $email );
			if ( (int) get_transient( $verify_key ) >= self::MAX_ATTEMPTS ) {
				delete_transient( $state_key );
				return self::error( 'mm_too_many_attempts', __( 'Too many incorrect codes. Request a new one.', 'mediamack-mobile' ), 429 );
			}

			$result = self::call_private( 'GWR_Email_Login', 'complete_with_code', array( $email, $code, $state ) );
			if ( is_wp_error( $result ) ) {
				set_transient( $verify_key, (int) get_transient( $verify_key ) + 1, 15 * MINUTE_IN_SECONDS );
				return $result;
			}

			$user_id = isset( $result['user_id'] ) ? absint( $result['user_id'] ) : 0;
			if ( ! $user_id ) {
				return self::error( 'mm_otp_invalid', __( 'The sign-in could not be completed.', 'mediamack-mobile' ), 500 );
			}

			delete_transient( $state_key );
			delete_transient( $verify_key );
			delete_transient( 'mm_otp_send_' . self::transient_key( $email ) );

			return rest_ensure_response( MM_Auth::session_for_user( $user_id ) );
		}

		$key   = self::transient_key( $email );
		$state = get_transient( $key );
		if ( ! is_array( $state ) || empty( $state['hash'] ) ) {
			return self::error( 'mm_otp_expired', __( 'That code has expired. Request a new one.', 'mediamack-mobile' ), 400 );
		}
		if ( (int) $state['expires'] < time() ) {
			delete_transient( $key );
			return self::error( 'mm_otp_expired', __( 'That code has expired. Request a new one.', 'mediamack-mobile' ), 400 );
		}
		if ( (int) $state['attempts'] >= self::MAX_ATTEMPTS ) {
			delete_transient( $key );
			return self::error( 'mm_too_many_attempts', __( 'Too many incorrect codes. Request a new one.', 'mediamack-mobile' ), 429 );
		}
		if ( ! hash_equals( (string) $state['hash'], self::hash_code( $email, $code ) ) ) {
			$state['attempts'] = (int) $state['attempts'] + 1;
			set_transient( $key, $state, max( 60, (int) $state['expires'] - time() ) );
			return self::error( 'mm_otp_invalid_code', __( 'That code is not correct.', 'mediamack-mobile' ), 400 );
		}

		delete_transient( $key );
		delete_transient( 'mm_otp_send_' . $key );

		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			if ( ! get_option( 'users_can_register' ) ) {
				return self::error( 'mm_registration_closed', __( 'No account exists for this email.', 'mediamack-mobile' ), 403 );
			}

			$base   = sanitize_user( strstr( $email, '@', true ), true );
			$base   = '' !== $base ? $base : 'member';
			$login  = $base;
			$suffix = 1;
			while ( username_exists( $login ) ) {
				$login = $base . $suffix;
				$suffix += 1;
			}

			$user_id = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_email'   => $email,
					'user_pass'    => wp_generate_password( 32, true, true ),
					'display_name' => $base,
					'role'         => 'subscriber',
				)
			);
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
			$user = get_user_by( 'id', $user_id );
		}

		return rest_ensure_response( MM_Auth::session_for_user( (int) $user->ID ) );
	}

	/**
	 * True when the site's Reviews Pro email login can serve native codes.
	 *
	 * @return bool
	 */
	private static function gwr_available() {
		return class_exists( 'GWR_Email_Login' )
			&& class_exists( 'GWR_Auth_State' )
			&& method_exists( 'GWR_Email_Login', 'send_code' )
			&& method_exists( 'GWR_Email_Login', 'complete_with_code' );
	}

	/**
	 * Returns the per-request auth state used by Reviews Pro's OTP flow.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function gwr_state( $email ) {
		$key   = self::gwr_state_key( $email );
		$state = get_transient( $key );
		if ( ! GWR_Auth_State::is_valid_token( $state ) ) {
			$state = GWR_Auth_State::token();
			set_transient( $key, $state, self::TTL );
		}
		return (string) $state;
	}

	/**
	 * State transient key for an email and client.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function gwr_state_key( $email ) {
		return self::STATE_PREFIX . self::client_hash( $email );
	}

	/**
	 * Verification attempt transient key.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function gwr_verify_key( $email ) {
		return self::VERIFY_PREFIX . self::client_hash( $email );
	}

	/**
	 * Non-reversible hash of an email and client.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function client_hash( $email ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return hash( 'sha256', strtolower( $email ) . '|' . $ip . '|' . wp_salt( 'auth' ) );
	}

	/**
	 * Invokes a private static method on the site's existing OTP class.
	 *
	 * @param string $class  Class name.
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	private static function call_private( $class, $method, array $args ) {
		$reflection = new ReflectionMethod( $class, $method );
		$reflection->setAccessible( true );
		return $reflection->invokeArgs( null, $args );
	}

	/**
	 * Builds a non-reversible transient key for an email and client.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function transient_key( $email ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return 'mm_otp_' . hash( 'sha256', strtolower( $email ) . '|' . $ip );
	}

	/**
	 * Hashes a code with a site-specific salt.
	 *
	 * @param string $email Email address.
	 * @param string $code  Code.
	 * @return string
	 */
	private static function hash_code( $email, $code ) {
		return hash( 'sha256', strtolower( $email ) . '|' . $code . '|' . wp_salt( 'auth' ) );
	}

	/**
	 * Helper for error responses.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
