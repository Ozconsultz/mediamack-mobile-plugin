<?php
/**
 * Private GitHub self-updater for the Mediamack Mobile plugin.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Updater {

	const REPO             = 'Ozconsultz/mediamack-mobile-plugin';
	const SLUG             = 'mediamack-mobile';
	const TOKEN_OPTION     = 'mediamack_mobile_github_token';
	const LAST_CHECK_OPTION = 'mediamack_mobile_last_update_check';
	const ERROR_OPTION     = 'mediamack_mobile_update_error';
	const RELEASE_TRANSIENT = 'mediamack_mobile_release';
	const CACHE_SECONDS    = 6 * HOUR_IN_SECONDS;
	const ASSET_PATH_PREFIX = '/repos/Ozconsultz/mediamack-mobile-plugin/releases/assets/';
	const VERSION_OPTION   = 'mediamack_mobile_updater_version';

	/**
	 * Registers update hooks.
	 */
	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_information' ), 10, 3 );
		add_filter( 'http_request_args', array( __CLASS__, 'authorize_asset_download' ), 10, 2 );
		add_action( 'requests-requests.before_redirect', array( __CLASS__, 'strip_auth_on_redirect' ), 10, 5 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh_update_cache' ) );
	}

	/**
	 * Clears cached update data when this plugin is activated or upgraded.
	 *
	 * @return void
	 */
	public static function activate() {
		self::clear_update_cache();
		update_option( self::VERSION_OPTION, MEDIAMACK_MOBILE_VERSION, false );
	}

	/**
	 * Clears stale release and WordPress update transients.
	 *
	 * @return void
	 */
	public static function clear_update_cache() {
		delete_site_transient( self::RELEASE_TRANSIENT );
		delete_site_transient( 'update_plugins' );
		delete_option( self::ERROR_OPTION );
	}

	/**
	 * Refreshes the update cache once after a plugin version change.
	 *
	 * @return void
	 */
	public static function maybe_refresh_update_cache() {
		if ( (string) get_option( self::VERSION_OPTION, '' ) === MEDIAMACK_MOBILE_VERSION ) {
			return;
		}
		self::activate();
	}

	/**
	 * Plugin file identifier used by WordPress core.
	 *
	 * @return string
	 */
	public static function plugin_file() {
		return plugin_basename( MEDIAMACK_MOBILE_PATH . 'mediamack-mobile.php' );
	}

	/**
	 * Saves an encrypted GitHub token. An empty value clears it.
	 *
	 * @param string $token GitHub personal access token.
	 * @return bool
	 */
	public static function save_token( $token ) {
		$token = trim( (string) $token );
		if ( '' === $token ) {
			delete_option( self::TOKEN_OPTION );
			delete_site_transient( self::RELEASE_TRANSIENT );
			return true;
		}

		$encrypted = self::encrypt( $token );
		if ( '' === $encrypted ) {
			return false;
		}

		update_option( self::TOKEN_OPTION, $encrypted, false );
		delete_site_transient( self::RELEASE_TRANSIENT );
		return true;
	}

	/**
	 * Returns the decrypted GitHub token, or an empty string.
	 *
	 * @return string
	 */
	public static function get_token() {
		$stored = (string) get_option( self::TOKEN_OPTION, '' );
		return '' === $stored ? '' : self::decrypt( $stored );
	}

	/**
	 * Returns a masked hint for the admin screen.
	 *
	 * @return string
	 */
	public static function token_hint() {
		$token = self::get_token();
		if ( '' === $token ) {
			return '';
		}
		$length = strlen( $token );
		$tail   = substr( $token, -4 );
		return str_repeat( '*', min( 12, max( 0, $length - 4 ) ) ) . $tail;
	}

	/**
	 * Fetches the latest release from the private GitHub repository.
	 *
	 * @return array|WP_Error
	 */
	public static function fetch_release() {
		$token = self::get_token();
		if ( '' === $token ) {
			return new WP_Error( 'mm_no_token', __( 'Add a GitHub token to enable private updates.', 'mediamack-mobile' ) );
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'Authorization' => 'Bearer ' . $token,
					'User-Agent' => 'Mediamack-Mobile-Updater/' . MEDIAMACK_MOBILE_VERSION,
				),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code || 403 === $code ) {
			return new WP_Error( 'mm_github_auth', __( 'GitHub rejected the token. Check that it can read the private plugin repository.', 'mediamack-mobile' ) );
		}
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'mm_github_http', sprintf( __( 'GitHub returned HTTP %d.', 'mediamack-mobile' ), $code ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			return new WP_Error( 'mm_bad_release', __( 'GitHub did not return a valid release.', 'mediamack-mobile' ) );
		}

		$asset_url = '';
		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
				if ( 0 === strpos( $name, 'mediamack-mobile-plugin-' ) && '.zip' === substr( strtolower( $name ), -4 ) ) {
					// Private releases require the REST asset URL with an authenticated request.
					// The browser_download_url intentionally returns 404 without a public release.
					$asset_url = isset( $asset['url'] ) ? (string) $asset['url'] : '';
					if ( '' === $asset_url && isset( $asset['browser_download_url'] ) ) {
						$asset_url = (string) $asset['browser_download_url'];
					}
					break;
				}
			}
		}

		if ( '' === $asset_url ) {
			return new WP_Error( 'mm_no_asset', __( 'The latest release has no installable plugin ZIP.', 'mediamack-mobile' ) );
		}

		return array(
			'version'      => preg_replace( '/^v/i', '', (string) $data['tag_name'] ),
			'name'         => isset( $data['name'] ) ? (string) $data['name'] : '',
			'body'         => isset( $data['body'] ) ? (string) $data['body'] : '',
			'html_url'     => isset( $data['html_url'] ) ? (string) $data['html_url'] : 'https://github.com/' . self::REPO . '/releases',
			'asset_url'    => $asset_url,
			'published_at' => isset( $data['published_at'] ) ? (string) $data['published_at'] : '',
		);
	}

	/**
	 * Returns the cached release, fetching it when needed.
	 *
	 * @return array|null
	 */
	public static function get_release() {
		$cached = get_site_transient( self::RELEASE_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$release = self::fetch_release();
		if ( is_wp_error( $release ) ) {
			return null;
		}

		set_site_transient( self::RELEASE_TRANSIENT, $release, self::CACHE_SECONDS );
		delete_option( self::ERROR_OPTION );
		return $release;
	}

	/**
	 * Adds the private release to WordPress's plugin update list.
	 *
	 * @param object $transient Update transient.
	 * @return object
	 */
	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$release = self::get_release();
		if ( ! $release || empty( $release['asset_url'] ) ) {
			return $transient;
		}
		if ( version_compare( $release['version'], MEDIAMACK_MOBILE_VERSION, '<=' ) ) {
			return $transient;
		}

		$file = self::plugin_file();
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( isset( $transient->no_update ) && is_array( $transient->no_update ) ) {
			unset( $transient->no_update[ $file ] );
		}

		$transient->response[ $file ] = (object) array(
			'id'          => $file,
			'slug'        => self::SLUG,
			'plugin'      => $file,
			'new_version' => $release['version'],
			'url'         => $release['html_url'],
			'package'     => $release['asset_url'],
			'icons'       => array(),
			'banners'     => array(),
		);

		return $transient;
	}

	/**
	 * Supplies plugin details for the "View version x details" popup.
	 *
	 * @param object|array $result  Plugins API result.
	 * @param string       $action  API action.
	 * @param object       $args    Request arguments.
	 * @return object|array
	 */
	public static function plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}

		$release = self::get_release();
		if ( ! $release ) {
			return $result;
		}

		$body = '' !== $release['body'] ? nl2br( esc_html( $release['body'] ) ) : __( 'Private companion plugin for the Mediamack Android app.', 'mediamack-mobile' );

		return (object) array(
			'name'           => 'Mediamack Mobile',
			'slug'           => self::SLUG,
			'version'        => $release['version'],
			'download_link'  => $release['asset_url'],
			'homepage'       => $release['html_url'],
			'external_URL'   => $release['html_url'],
			'last_updated'   => $release['published_at'],
			'requires'       => '5.9',
			'tested'         => get_bloginfo( 'version' ),
			'sections'       => array( 'description' => $body ),
		);
	}

	/**
	 * Adds the GitHub token to private release asset downloads.
	 *
	 * @param array  $args HTTP request arguments.
	 * @param string $url  Request URL.
	 * @return array
	 */
	public static function authorize_asset_download( $args, $url ) {
		$token = self::get_token();
		if ( '' === $token ) {
			return $args;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return $args;
		}

		$host = strtolower( $parts['host'] );
		if ( 'api.github.com' !== $host ) {
			return $args;
		}
		// Only this plugin's REST asset endpoint needs the token. The release
		// metadata request in fetch_release() sets its own JSON Accept header.
		if ( 0 !== strpos( $parts['path'], self::ASSET_PATH_PREFIX ) ) {
			return $args;
		}
		$asset_id = substr( $parts['path'], strlen( self::ASSET_PATH_PREFIX ) );
		if ( '' === $asset_id || ! ctype_digit( $asset_id ) ) {
			return $args;
		}

		if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
			$args['headers'] = array();
		}
		$args['headers']['Authorization']        = 'Bearer ' . $token;
		$args['headers']['Accept']               = 'application/octet-stream';
		$args['headers']['X-GitHub-Api-Version'] = '2022-11-28';
		return $args;
	}

	/**
	 * Removes the GitHub token before Requests follows an asset redirect.
	 *
	 * GitHub redirects release assets to release-assets.githubusercontent.com.
	 * The signed redirect URL does not need the token, and forwarding it would
	 * leak the credential to a different host.
	 *
	 * @param string $location Redirect target (by reference).
	 * @param array  $headers  Request headers (by reference).
	 * @param mixed  $data     Request body (by reference).
	 * @param array  $options  Request options (by reference).
	 * @param object $response Redirect response.
	 * @return void
	 */
	public static function strip_auth_on_redirect( &$location, &$headers, &$data, &$options, $response ) {
		$parts = wp_parse_url( (string) $location );
		if ( is_array( $parts ) && ! empty( $parts['host'] ) && 'api.github.com' === strtolower( $parts['host'] ) ) {
			return;
		}

		if ( ! is_array( $headers ) ) {
			return;
		}
		foreach ( array_keys( $headers ) as $key ) {
			if ( is_string( $key ) && 0 === strcasecmp( 'Authorization', $key ) ) {
				unset( $headers[ $key ] );
			}
		}
	}

	/**
	 * Encrypts a token using the site's AUTH_KEY-derived secret.
	 *
	 * @param string $value Plain token.
	 * @return string
	 */
	private static function encrypt( $value ) {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_random_pseudo_bytes' ) ) {
			return '';
		}
		$iv_length = openssl_cipher_iv_length( 'aes-256-cbc' );
		$iv        = openssl_random_pseudo_bytes( $iv_length );
		if ( false === $iv ) {
			return '';
		}
		$encrypted = openssl_encrypt( $value, 'aes-256-cbc', hash( 'sha256', wp_salt( 'auth' ) ), 0, $iv );
		return false === $encrypted ? '' : base64_encode( $iv . $encrypted );
	}

	/**
	 * Decrypts a stored token.
	 *
	 * @param string $stored Encrypted token.
	 * @return string
	 */
	private static function decrypt( $stored ) {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( (string) $stored, true );
		$iv_length = openssl_cipher_iv_length( 'aes-256-cbc' );
		if ( false === $raw || strlen( $raw ) <= $iv_length ) {
			return '';
		}
		$plain = openssl_decrypt(
			substr( $raw, $iv_length ),
			'aes-256-cbc',
			hash( 'sha256', wp_salt( 'auth' ) ),
			0,
			substr( $raw, 0, $iv_length )
		);
		return false === $plain ? '' : $plain;
	}
}
