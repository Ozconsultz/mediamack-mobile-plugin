<?php
/**
 * Server-side OAuth exchange for the native app.
 *
 * Provider secrets stay on the server. The app sends only an authorization
 * code; this class exchanges it, verifies the identity and issues normal
 * Mediamack plugin tokens so reviews and other plugin endpoints keep working.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Social {

	const NS = 'mediamack/v1';

	/**
	 * Registers REST routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the social exchange endpoint.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/auth/social-exchange',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'exchange' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'provider' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Exchanges a Google or LinkedIn authorization code for a plugin session.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function exchange( $request ) {
		$provider = sanitize_key( (string) $request->get_param( 'provider' ) );
		if ( ! in_array( $provider, array( 'google', 'linkedin' ), true ) ) {
			return self::error( 'mm_social_unsupported', __( 'This sign-in provider is not supported.', 'mediamack-mobile' ), 400 );
		}

		$credential = $request->get_param( 'credential' );
		if ( is_string( $credential ) ) {
			$decoded    = json_decode( $credential, true );
			$credential = is_array( $decoded ) ? $decoded : array( 'code' => $credential );
		}
		if ( ! is_array( $credential ) || empty( $credential['code'] ) ) {
			return self::error( 'mm_social_missing_code', __( 'The sign-in response did not include an authorization code.', 'mediamack-mobile' ), 400 );
		}

		$config = MM_Settings::oauth_config( $provider );
		$client_id     = (string) $config['client_id'];
		$client_secret = (string) $config['client_secret'];
		if ( '' === $client_id || '' === $client_secret ) {
			return self::error( 'mm_social_not_configured', __( 'This provider is not configured on the website.', 'mediamack-mobile' ), 503 );
		}

		$redirect_uri = (string) ( $credential['redirectUri'] ?? $request->get_param( 'redirectUri' ) ?? '' );
		if ( '' === $redirect_uri ) {
			return self::error( 'mm_social_missing_redirect', __( 'The sign-in redirect URI is missing.', 'mediamack-mobile' ), 400 );
		}

		$identity = 'google' === $provider
			? self::google_identity( (string) $credential['code'], $config, $redirect_uri, isset( $credential['codeVerifier'] ) ? (string) $credential['codeVerifier'] : '' )
			: self::linkedin_identity( (string) $credential['code'], $config, $redirect_uri );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}

		$user = self::find_or_create_user( $provider, $identity );
		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$session = MM_Auth::session_for_user( (int) $user->ID );
		$session['mode'] = 'token';

		return rest_ensure_response( $session );
	}

	/**
	 * Verifies a Google authorization code.
	 *
	 * @param string $code          Authorization code.
	 * @param array  $config        Provider configuration from the site.
	 * @param string $redirect_uri  App redirect URI.
	 * @param string $code_verifier PKCE verifier when present.
	 * @return array|WP_Error
	 */
	private static function google_identity( $code, array $config, $redirect_uri, $code_verifier ) {
		$body = array(
			'code'          => $code,
			'client_id'     => (string) $config['client_id'],
			'client_secret' => (string) $config['client_secret'],
			'redirect_uri'  => $redirect_uri,
			'grant_type'    => 'authorization_code',
		);
		if ( '' !== $code_verifier ) {
			$body['code_verifier'] = $code_verifier;
		}

		$tokens = self::post_json( (string) $config['token_url'], $body );
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}

		$id_token = (string) ( $tokens['id_token'] ?? '' );
		$access   = (string) ( $tokens['access_token'] ?? '' );
		if ( '' === $id_token && '' === $access ) {
			return self::error( 'mm_social_no_token', __( 'Google did not return a usable token.', 'mediamack-mobile' ), 401 );
		}

		$user_url = (string) $config['user_url'];
		if ( false !== strpos( $user_url, 'tokeninfo' ) ) {
			$info = self::get_json(
				add_query_arg(
					'' !== $id_token ? array( 'id_token' => $id_token ) : array( 'access_token' => $access ),
					$user_url
				)
			);
		} else {
			$info = self::get_json( $user_url, array( 'Authorization' => 'Bearer ' . $access ) );
		}
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( isset( $info['aud'] ) && (string) $info['aud'] !== (string) $config['client_id'] ) {
			return self::error( 'mm_social_audience', __( 'The Google sign-in was issued for another app.', 'mediamack-mobile' ), 401 );
		}
		if ( '' === (string) ( $info['email'] ?? '' ) ) {
			return self::error( 'mm_social_no_email', __( 'Google did not share an email address. Allow the email scope and try again.', 'mediamack-mobile' ), 400 );
		}
		if ( isset( $info['email_verified'] ) && ! self::truthy( $info['email_verified'] ) ) {
			return self::error( 'mm_social_unverified_email', __( 'Please verify your Google email address and try again.', 'mediamack-mobile' ), 403 );
		}

		return array(
			'sub'   => (string) ( $info['sub'] ?? $info['email'] ),
			'email' => (string) $info['email'],
			'name'  => (string) ( $info['name'] ?? '' ),
		);
	}

	/**
	 * Verifies a LinkedIn OpenID Connect authorization code.
	 *
	 * @param string $code          Authorization code.
	 * @param array  $config        Provider configuration from the site.
	 * @param string $redirect_uri  App redirect URI.
	 * @return array|WP_Error
	 */
	private static function linkedin_identity( $code, array $config, $redirect_uri ) {
		$tokens = self::post_json(
			(string) $config['token_url'],
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => (string) $config['client_id'],
				'client_secret' => (string) $config['client_secret'],
				'redirect_uri'  => $redirect_uri,
			),
			false
		);
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}

		$access = (string) ( $tokens['access_token'] ?? '' );
		if ( '' === $access ) {
			return self::error( 'mm_social_no_token', __( 'LinkedIn did not return a usable token.', 'mediamack-mobile' ), 401 );
		}

		$info = self::get_json(
			(string) $config['user_url'],
			array( 'Authorization' => 'Bearer ' . $access )
		);
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( '' === (string) ( $info['email'] ?? '' ) ) {
			return self::error( 'mm_social_no_email', __( 'LinkedIn did not share an email address. Allow the email scope and try again.', 'mediamack-mobile' ), 400 );
		}
		if ( isset( $info['email_verified'] ) && ! self::truthy( $info['email_verified'] ) ) {
			return self::error( 'mm_social_unverified_email', __( 'Please verify your LinkedIn email address and try again.', 'mediamack-mobile' ), 403 );
		}

		return array(
			'sub'   => (string) ( $info['sub'] ?? $info['email'] ),
			'email' => (string) $info['email'],
			'name'  => trim( (string) ( $info['given_name'] ?? '' ) . ' ' . (string) ( $info['family_name'] ?? '' ) ),
		);
	}

	/**
	 * Finds a user by provider id, then verified email, or creates a subscriber.
	 *
	 * @param string $provider Provider name.
	 * @param array  $identity Verified identity.
	 * @return WP_User|WP_Error
	 */
	private static function find_or_create_user( $provider, $identity ) {
		$meta_key = 'mm_social_' . $provider;
		$found    = get_users(
			array(
				'meta_key'   => $meta_key,
				'meta_value' => $identity['sub'],
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		if ( ! empty( $found ) ) {
			return get_user_by( 'id', (int) $found[0] );
		}

		$user = get_user_by( 'email', $identity['email'] );
		if ( $user ) {
			update_user_meta( (int) $user->ID, $meta_key, $identity['sub'] );
			return $user;
		}

		if ( ! get_option( 'users_can_register' ) ) {
			return self::error( 'mm_social_registration_closed', __( 'No account exists for this email and registration is closed.', 'mediamack-mobile' ), 403 );
		}

		$base   = sanitize_user( strstr( $identity['email'], '@', true ), true );
		$base   = '' !== $base ? $base : $provider . '-member';
		$login  = $base;
		$suffix = 1;
		while ( username_exists( $login ) ) {
			$login = $base . $suffix;
			$suffix += 1;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => sanitize_email( $identity['email'] ),
				'user_pass'    => wp_generate_password( 32, true, true ),
				'display_name' => '' !== $identity['name'] ? sanitize_text_field( $identity['name'] ) : $base,
				'role'         => 'subscriber',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		update_user_meta( (int) $user_id, $meta_key, $identity['sub'] );

		return get_user_by( 'id', (int) $user_id );
	}

	/**
	 * POSTs JSON and returns the decoded body.
	 *
	 * @param string $url    Endpoint.
	 * @param array  $body   Form body.
	 * @param bool   $as_json Send JSON instead of form encoding.
	 * @return array|WP_Error
	 */
	private static function post_json( $url, $body, $as_json = true ) {
		$args = array(
			'method'  => 'POST',
			'timeout' => 15,
			'headers' => array( 'Accept' => 'application/json' ),
			'body'    => $as_json ? wp_json_encode( $body ) : $body,
		);
		if ( $as_json ) {
			$args['headers']['Content-Type'] = 'application/json';
		}

		return self::decode_response( wp_remote_post( $url, $args ) );
	}

	/**
	 * GETs JSON and returns the decoded body.
	 *
	 * @param string $url     Endpoint.
	 * @param array  $headers Optional headers.
	 * @return array|WP_Error
	 */
	private static function get_json( $url, $headers = array() ) {
		return self::decode_response(
			wp_remote_get(
				$url,
				array(
					'timeout' => 15,
					'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ),
				)
			)
		);
	}

	/**
	 * Decodes an HTTP response into an array.
	 *
	 * @param array|WP_Error $response Response.
	 * @return array|WP_Error
	 */
	private static function decode_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return self::error( 'mm_social_provider_error', sprintf( __( 'The sign-in provider returned HTTP %d.', 'mediamack-mobile' ), $code ), 401 );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return self::error( 'mm_social_bad_response', __( 'The sign-in provider returned an invalid response.', 'mediamack-mobile' ), 401 );
		}
		return $data;
	}

	/**
	 * Normalizes boolean-ish provider fields.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function truthy( $value ) {
		return true === $value || 1 === $value || '1' === (string) $value || 'true' === strtolower( (string) $value );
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
