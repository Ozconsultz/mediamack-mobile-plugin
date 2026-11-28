<?php
/**
 * Bearer-token authentication for the mobile app.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Auth {

	const NS         = 'mediamack/v1';
	const ACCESS_TTL = 3600;
	const REFRESH_TTL = 2592000;

	/** @var bool Whether the current request was authenticated by a bearer token. */
	private static $token_request = false;

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'cors_headers' ), 1 );
		add_filter( 'determine_current_user', array( __CLASS__, 'authenticate' ), 20 );
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_upload_capability' ), 10, 3 );
	}

	/**
	 * Creates the token table.
	 */
	public static function create_table() {
		global $wpdb;

		$table   = $wpdb->prefix . 'mediamack_tokens';
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			token_hash char(64) NOT NULL,
			refresh_hash char(64) NOT NULL,
			expires_at datetime NOT NULL,
			refresh_expires_at datetime NOT NULL,
			revoked tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY token_hash (token_hash),
			KEY refresh_hash (refresh_hash),
			KEY user_id (user_id)
		) {$collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Allows WordPress REST CORS requests from the app's web build and tooling.
	 */
	public static function cors_headers() {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return;
		}

		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce' );
		header( 'Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS' );

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'OPTIONS' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			status_header( 200 );
			exit;
		}
	}

	/**
	 * Registers authentication endpoints.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/auth/login',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'login' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/auth/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'register' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/auth/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'refresh' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NS,
			'/auth/me',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'me' ),
				'permission_callback' => array( __CLASS__, 'is_authenticated' ),
			)
		);

		register_rest_route(
			self::NS,
			'/auth/logout',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'logout' ),
				'permission_callback' => array( __CLASS__, 'is_authenticated' ),
			)
		);
	}

	/**
	 * Maps a valid bearer token to a WordPress user.
	 *
	 * @param int|bool $user_id Existing user id.
	 * @return int|bool
	 */
	public static function authenticate( $user_id ) {
		if ( $user_id ) {
			return $user_id;
		}

		$token = self::bearer_token();
		if ( ! $token ) {
			return $user_id;
		}

		$found = self::user_id_for_token( $token );
		if ( $found ) {
			self::$token_request = true;
			return $found;
		}

		return $user_id;
	}

	/**
	 * Reads the bearer token from the request headers.
	 *
	 * @return string
	 */
	private static function bearer_token() {
		$header = '';

		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		} elseif ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$header = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		} elseif ( function_exists( 'getallheaders' ) ) {
			foreach ( getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) ) {
					$header = sanitize_text_field( $value );
					break;
				}
			}
		}

		if ( preg_match( '/^Bearer\s+([A-Za-z0-9]{32,128})$/i', $header, $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	/**
	 * Validates an access token.
	 *
	 * @param string $token Plain token.
	 * @return int User id or zero.
	 */
	private static function user_id_for_token( $token ) {
		global $wpdb;

		$table = $wpdb->prefix . 'mediamack_tokens';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT user_id, expires_at, revoked FROM {$table} WHERE token_hash = %s LIMIT 1",
				self::hash( $token )
			)
		);

		if ( ! $row || ! empty( $row->revoked ) || strtotime( (string) $row->expires_at ) < time() ) {
			return 0;
		}

		return (int) $row->user_id;
	}

	/**
	 * Grants media upload capability to token-authenticated app users.
	 *
	 * @param array $caps    Primitive caps.
	 * @param string $cap    Requested capability.
	 * @param array $args    Capability arguments.
	 * @return array
	 */
	public static function grant_upload_capability( $caps, $cap, $args ) {
		unset( $args );

		if ( self::$token_request && 'upload_files' === $cap ) {
			$caps['upload_files'] = true;
		}

		return $caps;
	}

	/**
	 * Permission callback for authenticated routes.
	 *
	 * @return true|WP_Error
	 */
	public static function is_authenticated() {
		if ( get_current_user_id() ) {
			return true;
		}

		return new WP_Error( 'mm_unauthorized', __( 'Please sign in.', 'mediamack-mobile' ), array( 'status' => 401 ) );
	}

	/**
	 * POST /mediamack/v1/auth/login
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function login( $request ) {
		$identifier = trim( (string) $request->get_param( 'identifier' ) );
		$password   = (string) $request->get_param( 'password' );

		if ( '' === $identifier || '' === $password ) {
			return self::error( 'mm_missing_credentials', __( 'Enter your username or email and password.', 'mediamack-mobile' ), 400 );
		}

		$limited = self::check_rate_limit( 'login', 10, 15 * MINUTE_IN_SECONDS );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$user = is_email( $identifier )
			? get_user_by( 'email', $identifier )
			: get_user_by( 'login', $identifier );

		if ( ! $user || ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			self::increment_rate_limit( 'login', 15 * MINUTE_IN_SECONDS );
			return self::error( 'mm_invalid_credentials', __( 'Incorrect username or password.', 'mediamack-mobile' ), 401 );
		}

		self::clear_rate_limit( 'login' );
		return rest_ensure_response( self::session_for( (int) $user->ID ) );
	}

	/**
	 * POST /mediamack/v1/auth/register
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function register( $request ) {
		if ( ! get_option( 'users_can_register' ) ) {
			return self::error( 'mm_registration_closed', __( 'Registration is closed. Ask the site administrator to enable it.', 'mediamack-mobile' ), 403 );
		}

		$username = sanitize_user( (string) $request->get_param( 'username' ) );
		$email    = sanitize_email( (string) $request->get_param( 'email' ) );
		$password = (string) $request->get_param( 'password' );

		if ( '' === $username || ! is_email( $email ) || strlen( $password ) < 8 ) {
			return self::error( 'mm_invalid_registration', __( 'Provide a username, a valid email and a password of at least 8 characters.', 'mediamack-mobile' ), 400 );
		}
		if ( username_exists( $username ) || email_exists( $email ) ) {
			return self::error( 'mm_user_exists', __( 'That username or email is already in use.', 'mediamack-mobile' ), 409 );
		}

		$user_id = wp_insert_user(
			array(
				'user_login' => $username,
				'user_email' => $email,
				'user_pass'  => $password,
				'display_name' => $username,
				'role'       => 'subscriber',
			)
		);

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		return rest_ensure_response( self::session_for( (int) $user_id ) );
	}

	/**
	 * POST /mediamack/v1/auth/refresh
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function refresh( $request ) {
		global $wpdb;

		$refresh = (string) $request->get_param( 'refreshToken' );
		if ( '' === $refresh ) {
			return self::error( 'mm_missing_token', __( 'Refresh token is required.', 'mediamack-mobile' ), 400 );
		}

		$table = $wpdb->prefix . 'mediamack_tokens';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT id, user_id, refresh_expires_at, revoked FROM {$table} WHERE refresh_hash = %s LIMIT 1",
				self::hash( $refresh )
			)
		);

		if ( ! $row || ! empty( $row->revoked ) || strtotime( (string) $row->refresh_expires_at ) < time() ) {
			return self::error( 'mm_invalid_refresh', __( 'Your session has expired. Please sign in again.', 'mediamack-mobile' ), 401 );
		}

		$wpdb->update( $table, array( 'revoked' => 1 ), array( 'id' => (int) $row->id ) );

		return rest_ensure_response( self::issue_tokens( (int) $row->user_id ) );
	}

	/**
	 * GET /mediamack/v1/auth/me
	 *
	 * @return WP_REST_Response
	 */
	public static function me() {
		return rest_ensure_response( self::user_payload( get_user_by( 'id', get_current_user_id() ) ) );
	}

	/**
	 * POST /mediamack/v1/auth/logout
	 *
	 * @return WP_REST_Response
	 */
	public static function logout() {
		global $wpdb;

		$table = $wpdb->prefix . 'mediamack_tokens';
		$wpdb->update(
			$table,
			array( 'revoked' => 1 ),
			array( 'user_id' => get_current_user_id() )
		);

		return rest_ensure_response( array( 'loggedOut' => true ) );
	}

	/**
	 * Builds a fresh access/refresh token pair.
	 *
	 * @param int $user_id User id.
	 * @return array
	 */
	private static function issue_tokens( $user_id ) {
		global $wpdb;

		$access  = self::random_token();
		$refresh = self::random_token();
		$now     = time();

		$wpdb->insert(
			$wpdb->prefix . 'mediamack_tokens',
			array(
				'user_id'            => $user_id,
				'token_hash'         => self::hash( $access ),
				'refresh_hash'       => self::hash( $refresh ),
				'expires_at'         => gmdate( 'Y-m-d H:i:s', $now + self::ACCESS_TTL ),
				'refresh_expires_at' => gmdate( 'Y-m-d H:i:s', $now + self::REFRESH_TTL ),
				'revoked'            => 0,
				'created_at'         => gmdate( 'Y-m-d H:i:s', $now ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		return array(
			'accessToken'  => $access,
			'refreshToken' => $refresh,
			'expiresIn'    => self::ACCESS_TTL,
			'user'         => self::user_payload( get_user_by( 'id', $user_id ) ),
		);
	}

	/**
	 * Builds a new token pair and user payload for login/register/refresh.
	 *
	 * Refresh responses rotate both tokens and return the new pair.
	 *
	 * @param int $user_id User id.
	 * @return array
	 */
	private static function session_for( $user_id ) {
		return self::issue_tokens( $user_id );
	}

	/**
	 * Issues a session for an already verified user.
	 *
	 * Used by the OTP and social-exchange handlers in this plugin. It never
	 * accepts a password or provider credential itself.
	 *
	 * @param int $user_id Verified WordPress user id.
	 * @return array
	 */
	public static function session_for_user( $user_id ) {
		return self::issue_tokens( absint( $user_id ) );
	}

	/**
	 * Public user shape used by the app.
	 *
	 * @param WP_User|false $user User.
	 * @return array
	 */
	private static function user_payload( $user ) {
		if ( ! $user ) {
			return array();
		}

		return array(
			'id'          => (int) $user->ID,
			'username'    => (string) $user->user_login,
			'email'       => (string) $user->user_email,
			'displayName' => (string) $user->display_name,
			'avatar'      => get_avatar_url( $user->ID, array( 'size' => 96 ) ),
			'roles'       => array_values( (array) $user->roles ),
		);
	}

	/**
	 * Hashes a token for storage.
	 *
	 * @param string $token Plain token.
	 * @return string
	 */
	private static function hash( $token ) {
		return hash( 'sha256', $token );
	}

	/**
	 * Generates a cryptographically random token.
	 *
	 * @return string
	 */
	private static function random_token() {
		return function_exists( 'random_bytes' )
			? bin2hex( random_bytes( 32 ) )
			: md5( wp_generate_password( 64, true, true ) . microtime( true ) );
	}

	/**
	 * Simple per-IP rate limiter.
	 *
	 * @param string $action  Action name.
	 * @param int    $limit   Maximum attempts.
	 * @param int    $window  Window in seconds.
	 * @return true|WP_Error
	 */
	private static function check_rate_limit( $action, $limit, $window ) {
		$key   = 'mm_rl_' . $action . '_' . md5( self::client_ip() );
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return self::error( 'mm_too_many_attempts', __( 'Too many attempts. Please try again in a few minutes.', 'mediamack-mobile' ), 429 );
		}

		return true;
	}

	/**
	 * Increments a rate limiter counter.
	 *
	 * @param string $action Action name.
	 * @param int    $window Window in seconds.
	 */
	private static function increment_rate_limit( $action, $window ) {
		$key   = 'mm_rl_' . $action . '_' . md5( self::client_ip() );
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, $window );
	}

	/**
	 * Clears a rate limiter counter.
	 *
	 * @param string $action Action name.
	 */
	private static function clear_rate_limit( $action ) {
		delete_transient( 'mm_rl_' . $action . '_' . md5( self::client_ip() ) );
	}

	/**
	 * Best-effort client IP for rate limiting.
	 *
	 * @return string
	 */
	private static function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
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
