<?php
/**
 * Server-side OAuth exchange for the native app.
 *
 * The app never sends a custom-scheme redirect URI to Google or LinkedIn.
 * Instead it asks this plugin for an authorization URL that uses the callback
 * URL already registered by Reviews Pro on this site. Provider secrets stay
 * on the server. The app may supply its own `mmapp_` state and verify the same
 * value in the final `mediamack://auth` redirect.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Social {

	const NS = 'mediamack/v1';

	/** Prefix that marks an OAuth state as belonging to the mobile app. */
	const STATE_PREFIX = 'mmapp_';

	/** Transient prefix for app OAuth state. Never contains credentials. */
	const STATE_TRANSIENT_PREFIX = 'mm_mobile_oauth_state_';

	/** Lifetime of an app OAuth state, in seconds. */
	const STATE_TTL = 600;

	/**
	 * Registers REST routes and the early callback interceptor.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// Reviews Pro handles callbacks on init priority 5. This must run first
		// so an app callback is consumed before the website handler rejects it.
		add_action( 'init', array( __CLASS__, 'handle_app_callback' ), 1 );
	}

	/**
	 * Registers the social endpoints.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/auth/social-start',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'start' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'provider' => array(
						'required' => true,
						'type'     => 'string',
					),
					'state'    => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);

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
	 * Creates a one-time authorization URL for the app.
	 *
	 * The redirect URI is the same web callback the site already has registered
	 * with Google and LinkedIn. The app opens this URL in a browser; no client
	 * secret or custom-scheme URI is ever sent to the provider by the app.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function start( $request ) {
		$provider = self::supported_provider( (string) $request->get_param( 'provider' ) );
		if ( '' === $provider ) {
			return self::error( 'mm_social_unsupported', __( 'This sign-in provider is not supported.', 'mediamack-mobile' ), 400 );
		}

		$config = MM_Settings::oauth_config( $provider );
		if ( '' === (string) $config['client_id'] || '' === (string) $config['client_secret'] ) {
			return self::error( 'mm_social_not_configured', __( 'This provider is not configured on the website.', 'mediamack-mobile' ), 503 );
		}

		$requested_state = $request->get_param( 'state' );
		if ( null !== $requested_state ) {
			if ( ! self::valid_state( $requested_state ) ) {
				return self::error( 'mm_social_invalid_state', __( 'The sign-in state is invalid. Please try again.', 'mediamack-mobile' ), 400 );
			}
			$state = $requested_state;
		} else {
			$state = self::STATE_PREFIX . wp_generate_password( 32, false, false );
		}

		$redirect_uri = self::app_callback_url( $provider );
		$verifier     = 'google' === $provider ? wp_generate_password( 64, false, false ) : '';

		set_transient(
			self::STATE_TRANSIENT_PREFIX . $state,
			array(
				'provider'     => $provider,
				'redirect_uri' => $redirect_uri,
				'code_verifier' => $verifier,
				'time'         => time(),
			),
			self::STATE_TTL
		);

		$args = array(
			'client_id'     => (string) $config['client_id'],
			'redirect_uri'  => $redirect_uri,
			'response_type' => 'code',
			'scope'         => (string) $config['scope'],
			'state'         => $state,
		);

		// PKCE is used for Google. The server keeps the verifier in the state
		// transient and supplies it during the token exchange.
		if ( '' !== $verifier ) {
			$args['code_challenge']        = self::pkce_challenge( $verifier );
			$args['code_challenge_method'] = 'S256';
		}

		$url = add_query_arg( $args, (string) $config['auth_url'] );

		return rest_ensure_response(
			array(
				'authorizationUrl' => $url,
				'provider'         => $provider,
				'state'            => $state,
				'expiresIn'        => self::STATE_TTL,
			)
		);
	}

	/**
	 * Completes an app-specific callback at the site's registered web URL.
	 *
	 * Only callbacks carrying a valid `mmapp_` state transient are handled. All
	 * other `?gwr_oauth=` requests are left untouched for Reviews Pro, so the
	 * normal website social login continues to work exactly as before.
	 *
	 * @return void
	 */
	public static function handle_app_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only OAuth redirect state.
		if ( empty( $_GET['gwr_oauth'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only OAuth redirect state.
		$provider = self::supported_provider( sanitize_key( wp_unslash( $_GET['gwr_oauth'] ) ) );
		if ( '' === $provider ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- state is validated below.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		if ( '' === $state || 0 !== strpos( $state, self::STATE_PREFIX ) ) {
			return;
		}

		$transient_key = self::STATE_TRANSIENT_PREFIX . $state;
		$data          = get_transient( $transient_key );
		delete_transient( $transient_key );

		$callback_state = substr( $state, 0, 64 );

		if ( ! is_array( $data ) || empty( $data['provider'] ) || $data['provider'] !== $provider ) {
			self::redirect_to_app(
				array(
					'state'    => $callback_state,
					'provider' => $provider,
					'error'    => 'mm_social_invalid_state',
					'message'  => __( 'That sign-in request expired or was already used. Please try again.', 'mediamack-mobile' ),
				)
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- provider error is read-only.
		if ( ! empty( $_GET['error'] ) ) {
			self::redirect_to_app(
				array(
					'state'    => $callback_state,
					'provider' => $provider,
					'error'    => 'mm_social_provider_error',
					'message'  => __( 'The sign-in provider could not complete the request. Please try again.', 'mediamack-mobile' ),
				)
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- authorization code is one-time and bound to state.
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		if ( '' === $code ) {
			self::redirect_to_app(
				array(
					'state'    => $callback_state,
					'provider' => $provider,
					'error'    => 'mm_social_missing_code',
					'message'  => __( 'The sign-in response did not include an authorization code.', 'mediamack-mobile' ),
				)
			);
		}

		$redirect_uri  = (string) ( $data['redirect_uri'] ?? self::app_callback_url( $provider ) );
		$code_verifier = (string) ( $data['code_verifier'] ?? '' );

		$session = self::session_from_code( $provider, $code, $redirect_uri, $code_verifier );
		if ( is_wp_error( $session ) ) {
			self::redirect_to_app(
				array(
					'state'    => $callback_state,
					'provider' => $provider,
					'error'    => $session->get_error_code(),
					'message'  => $session->get_error_message(),
				)
			);
		}

		$user = is_array( $session['user'] ?? null ) ? $session['user'] : array();

		self::redirect_to_app(
			array(
				'state'        => $callback_state,
				'provider'     => $provider,
				'token'        => (string) ( $session['accessToken'] ?? '' ),
				'refreshToken' => (string) ( $session['refreshToken'] ?? '' ),
				'id'           => (int) ( $user['id'] ?? 0 ),
				'username'     => (string) ( $user['username'] ?? '' ),
				'email'        => (string) ( $user['email'] ?? '' ),
				'displayName'  => (string) ( $user['displayName'] ?? '' ),
				'avatarUrl'    => (string) ( $user['avatar'] ?? '' ),
				'mode'         => 'token',
			)
		);
	}

	/**
	 * Legacy direct code exchange used by older app builds.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function exchange( $request ) {
		$provider = self::supported_provider( (string) $request->get_param( 'provider' ) );
		if ( '' === $provider ) {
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

		$redirect_uri = (string) ( $credential['redirectUri'] ?? $request->get_param( 'redirectUri' ) ?? '' );
		if ( '' === $redirect_uri ) {
			return self::error( 'mm_social_missing_redirect', __( 'The sign-in redirect URI is missing.', 'mediamack-mobile' ), 400 );
		}

		$code_verifier = isset( $credential['codeVerifier'] ) ? (string) $credential['codeVerifier'] : '';
		$session       = self::session_from_code( $provider, (string) $credential['code'], $redirect_uri, $code_verifier );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		return rest_ensure_response( $session );
	}

	/**
	 * Verifies a code and issues a plugin session.
	 *
	 * @param string $provider      Provider key.
	 * @param string $code          Authorization code.
	 * @param string $redirect_uri  Redirect URI used for the authorization.
	 * @param string $code_verifier PKCE verifier for Google, empty otherwise.
	 * @return array|WP_Error
	 */
	private static function session_from_code( $provider, $code, $redirect_uri, $code_verifier ) {
		$config = MM_Settings::oauth_config( $provider );
		if ( '' === (string) $config['client_id'] || '' === (string) $config['client_secret'] ) {
			return self::error( 'mm_social_not_configured', __( 'This provider is not configured on the website.', 'mediamack-mobile' ), 503 );
		}

		$identity = 'google' === $provider
			? self::google_identity( $code, $config, $redirect_uri, $code_verifier )
			: self::linkedin_identity( $code, $config, $redirect_uri );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}

		$user = self::find_or_create_user( $provider, $identity );
		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$session         = MM_Auth::session_for_user( (int) $user->ID );
		$session['mode'] = 'token';

		return $session;
	}

	/**
	 * Returns the callback URL already registered with the provider.
	 *
	 * Reviews Pro owns this URL. Using it keeps the existing website social
	 * login configuration valid without editing that plugin.
	 *
	 * @param string $provider Provider key.
	 * @return string
	 */
	private static function app_callback_url( $provider ) {
		if ( class_exists( 'GWR_Social_Auth' ) && method_exists( 'GWR_Social_Auth', 'callback_url' ) ) {
			return (string) GWR_Social_Auth::callback_url( $provider );
		}

		return add_query_arg( array( 'gwr_oauth' => sanitize_key( $provider ) ), home_url( '/' ) );
	}

	/**
	 * Redirects back to the native app with a session or a safe error.
	 *
	 * Callers include the OAuth state and provider so the app can verify that
	 * the callback belongs to its own request.
	 *
	 * WordPress' wp_safe_redirect() intentionally blocks custom schemes, so
	 * wp_redirect() is used with an already-encoded URL. wp_sanitize_redirect()
	 * preserves the scheme and query string.
	 *
	 * @param array $args Query arguments.
	 * @return void
	 */
	private static function redirect_to_app( array $args ) {
		$url = 'mediamack://auth?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Creates a Google-compatible S256 PKCE challenge.
	 *
	 * @param string $verifier PKCE verifier.
	 * @return string
	 */
	private static function pkce_challenge( $verifier ) {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Validates and normalizes a provider key.
	 *
	 * @param string $provider Provider key.
	 * @return string google|linkedin or empty string.
	 */
	private static function supported_provider( $provider ) {
		$provider = sanitize_key( $provider );
		return in_array( $provider, array( 'google', 'linkedin' ), true ) ? $provider : '';
	}

	/**
	 * Validates an app-supplied OAuth state without echoing it in errors.
	 *
	 * @param mixed $state Candidate state.
	 * @return bool
	 */
	private static function valid_state( $state ) {
		if ( ! is_string( $state ) ) {
			return false;
		}

		$length = strlen( $state );
		if ( $length <= strlen( self::STATE_PREFIX ) || $length > 64 ) {
			return false;
		}

		return 1 === preg_match( '/\Ammapp_[A-Za-z0-9_-]{1,58}\z/', $state );
	}

	/**
	 * Verifies a Google authorization code.
	 *
	 * @param string $code          Authorization code.
	 * @param array  $config        Provider configuration from the site.
	 * @param string $redirect_uri  Web callback URI.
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

		// Google's token endpoint requires application/x-www-form-urlencoded.
		$tokens = self::post_json( (string) $config['token_url'], $body, false );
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
	 * @param string $redirect_uri  Web callback URI.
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
	 * @param string $url     Endpoint.
	 * @param array  $body    Form body.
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
