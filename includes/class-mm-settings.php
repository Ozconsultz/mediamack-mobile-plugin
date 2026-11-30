<?php
/**
 * Shared settings helpers for the Mediamack Mobile companion plugin.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Settings {

	const OPTION_PREFIX = 'mediamack_mobile_';

	/**
	 * Public configuration exposed to the app.
	 *
	 * @return array
	 */
	public static function app_config() {
		$passkey_url  = self::option( 'passkey_url' );
		$telegram_url = self::option( 'telegram_url' );

		if ( '' === $passkey_url && self::passkey_available() ) {
			$passkey_url = self::handoff_url( 'passkey' );
		}
		if ( '' === $telegram_url && self::telegram_available() ) {
			$telegram_url = self::handoff_url( 'telegram' );
		}

		return array(
			'features' => array(
				'otp'      => self::otp_enabled(),
				'google'   => '' !== self::oauth_client_id( 'google' ) && '' !== self::oauth_client_secret( 'google' ),
				'linkedin' => '' !== self::oauth_client_id( 'linkedin' ) && '' !== self::oauth_client_secret( 'linkedin' ),
				'passkey'  => self::passkey_available() || '' !== $passkey_url,
				'telegram' => self::telegram_available() || '' !== $telegram_url,
				'bridge'   => self::bridge_ready(),
				'messages' => self::bridge_ready(),
				'reviews'      => class_exists( 'GWR_Repository' ),
				'articles'     => true,
				'push'         => '0' !== self::option( 'push_enabled' ),
				'pushTest'     => '0' !== self::option( 'push_enabled' ) && '0' !== self::option( 'push_test_enabled' ),
				'aiAssist'     => '0' !== self::option( 'ai_assist_enabled' ),
				'memberSearch' => '0' !== self::option( 'member_search_enabled' ),
			),
			'auth'     => array(
				'google'   => array(
					'enabled'  => '' !== self::oauth_client_id( 'google' ) && '' !== self::oauth_client_secret( 'google' ),
					'clientId' => self::oauth_client_id( 'google' ),
				),
				'linkedin' => array(
					'enabled'  => '' !== self::oauth_client_id( 'linkedin' ) && '' !== self::oauth_client_secret( 'linkedin' ),
					'clientId' => self::oauth_client_id( 'linkedin' ),
				),
				'otp'      => array( 'enabled' => self::otp_enabled() ),
				'passkey'  => array(
					'enabled' => self::passkey_available() || '' !== $passkey_url,
					'url'     => $passkey_url,
				),
				'telegram' => array(
					'enabled' => self::telegram_available() || '' !== $telegram_url,
					'url'     => $telegram_url,
				),
			),
			'ads'      => array(
				'enabled'   => '' !== self::option( 'ads_enabled' ) && '0' !== (string) self::option( 'ads_enabled' ),
				'appId'     => self::option( 'admob_app_id' ),
				'bannerId'  => self::option( 'admob_banner_id' ),
				'nativeId'  => self::option( 'admob_native_id' ),
				'interstitialId' => self::option( 'admob_interstitial_id' ),
			),
		);
	}

	/**
	 * Whether the site's Reviews Pro passkey flow is available.
	 *
	 * Reviews Pro enables passkeys by loading its GWR_Passkeys class; it does
	 * not require a wp-config constant. Availability checks must follow the
	 * owning plugin rather than an app-specific flag.
	 *
	 * @return bool
	 */
	public static function passkey_available() {
		if ( function_exists( 'gwrp_passkeys_enabled' ) ) {
			return (bool) gwrp_passkeys_enabled();
		}
		return class_exists( 'GWR_Passkeys' );
	}

	/**
	 * Whether the site's Telegram Login Widget flow is available.
	 *
	 * @return bool
	 */
	public static function telegram_available() {
		// Reviews Pro owns this feature. Trust its browser-safe config when it
		// is loaded so a username without a bot token is not treated as usable.
		if ( function_exists( 'gwrp_telegram_auth_config' ) ) {
			$config = (array) gwrp_telegram_auth_config();
			return ! empty( $config['enabled'] ) && ! empty( $config['bot_username'] );
		}
		return self::has_constant( 'GWR_TELEGRAM_BOT_USERNAME' ) || '' !== self::option( 'telegram_url' );
	}

	/**
	 * Built-in app handoff URL used when no custom URL is configured.
	 *
	 * @param string $provider Provider key.
	 * @return string
	 */
	public static function handoff_url( $provider ) {
		return add_query_arg( array( 'mmapp_auth' => sanitize_key( $provider ) ), home_url( '/' ) );
	}

	/**
	 * Returns a plugin option.
	 *
	 * @param string $key Option key without prefix.
	 * @return string
	 */
	public static function option( $key ) {
		return trim( (string) get_option( self::OPTION_PREFIX . $key, '' ) );
	}

	/**
	 * Updates a plugin option.
	 *
	 * @param string $key Option key without prefix.
	 * @param string $value Value.
	 * @return void
	 */
	public static function update_option( $key, $value ) {
		update_option( self::OPTION_PREFIX . $key, sanitize_text_field( (string) $value ), false );
	}

	/**
	 * True when a wp-config constant has a non-empty value.
	 *
	 * @param string $name Constant name.
	 * @return bool
	 */
	private static function has_constant( $name ) {
		return defined( $name ) && '' !== trim( (string) constant( $name ) );
	}

	/**
	 * Reads a wp-config constant without ever writing it to an option.
	 *
	 * @param string $name Constant name.
	 * @return string
	 */
	private static function constant_value( $name ) {
		return self::has_constant( $name ) ? trim( (string) constant( $name ) ) : '';
	}

	/**
	 * Returns the site's OAuth configuration using the same constants and
	 * filter that Reviews Pro uses. Secrets are never returned to the app.
	 *
	 * @param string $provider google|linkedin.
	 * @return array
	 */
	public static function oauth_config( $provider ) {
		$provider = 'google' === $provider ? 'google' : 'linkedin';
		$id_const = 'google' === $provider ? 'GWR_GOOGLE_CLIENT_ID' : 'GWR_LINKEDIN_CLIENT_ID';
		$secret_const = 'google' === $provider ? 'GWR_GOOGLE_CLIENT_SECRET' : 'GWR_LINKEDIN_CLIENT_SECRET';

		$constant_id     = self::constant_value( $id_const );
		$constant_secret = self::constant_value( $secret_const );

		$config = array(
			'client_id'     => $constant_id,
			'client_secret' => $constant_secret,
			'auth_url'      => 'google' === $provider ? 'https://accounts.google.com/o/oauth2/v2/auth' : 'https://www.linkedin.com/oauth/v2/authorization',
			'token_url'     => 'google' === $provider ? 'https://oauth2.googleapis.com/token' : 'https://www.linkedin.com/oauth/v2/accessToken',
			'user_url'      => 'google' === $provider ? 'https://oauth2.googleapis.com/tokeninfo' : 'https://api.linkedin.com/v2/userinfo',
			'scope'         => 'google' === $provider ? 'openid email profile' : 'openid profile email',
		);

		if ( has_filter( 'gwr_social_auth_config' ) ) {
			$filtered = apply_filters( 'gwr_social_auth_config', $config, $provider );
			if ( is_array( $filtered ) ) {
				$config = array_merge( $config, $filtered );
			}
		}

		$config['client_id']     = '' !== (string) $config['client_id'] ? (string) $config['client_id'] : ( '' !== $constant_id ? $constant_id : self::option( $provider . '_client_id' ) );
		$config['client_secret'] = '' !== (string) $config['client_secret'] ? (string) $config['client_secret'] : ( '' !== $constant_secret ? $constant_secret : self::option( $provider . '_client_secret' ) );

		return $config;
	}

	/**
	 * Returns the configured OAuth client id.
	 *
	 * @param string $provider google|linkedin.
	 * @return string
	 */
	public static function oauth_client_id( $provider ) {
		$config = self::oauth_config( $provider );
		return (string) $config['client_id'];
	}

	/**
	 * Returns the configured OAuth client secret.
	 *
	 * @param string $provider google|linkedin.
	 * @return string
	 */
	public static function oauth_client_secret( $provider ) {
		$config = self::oauth_config( $provider );
		return (string) $config['client_secret'];
	}

	/**
	 * OTP is available whenever the companion plugin is active.
	 *
	 * @return bool
	 */
	private static function otp_enabled() {
		return '0' !== (string) self::option( 'otp_enabled' );
	}

	/**
	 * True when the private bridge plugin can issue community tokens.
	 *
	 * @return bool
	 */
	private static function bridge_ready() {
		// The bridge plugin runs on the Gistwheel site. This site only needs the
		// shared secret in wp-config.php (or the bridge's DB fallback) to sign SSO.
		return '' !== self::bridge_secret();
	}

	/**
	 * Reads the shared SSO secret from wp-config or the bridge DB fallback.
	 *
	 * @return string
	 */
	public static function bridge_secret() {
		if ( defined( 'BRIDGE_SECRET' ) ) {
			$value = trim( (string) constant( 'BRIDGE_SECRET' ) );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return trim( (string) get_option( 'gmb_secret', '' ) );
	}

	/**
	 * Base URL of the site running the Gistwheel Mobile Bridge plugin.
	 *
	 * @return string
	 */
	public static function bridge_site_url() {
		if ( defined( 'GISTWHEEL_SITE_URL' ) ) {
			$value = trim( (string) constant( 'GISTWHEEL_SITE_URL' ) );
			if ( '' !== $value ) {
				return untrailingslashit( $value );
			}
		}

		$saved = trim( (string) self::option( 'bridge_site_url' ) );

		return untrailingslashit( '' !== $saved ? $saved : 'https://gistwheel.com' );
	}

	/**
	 * Simple setup checklist used by the admin screen.
	 *
	 * @return array
	 */
	public static function setup_checklist() {
		$config = self::app_config();

		return array(
			array(
				'label' => __( 'Token login and registration', 'mediamack-mobile' ),
				'ok'    => true,
				'hint'  => __( 'Enabled by the companion plugin.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'Email one-time codes', 'mediamack-mobile' ),
				'ok'    => $config['features']['otp'],
				'hint'  => $config['features']['otp']
					? __( 'Ready. Existing Reviews Pro email codes are reused when available.', 'mediamack-mobile' )
					: __( 'Enable email codes below.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'Google sign-in', 'mediamack-mobile' ),
				'ok'    => $config['features']['google'],
				'hint'  => $config['features']['google']
					? __( 'Client ID found in wp-config.php.', 'mediamack-mobile' )
					: __( 'Add GWR_GOOGLE_CLIENT_ID and GWR_GOOGLE_CLIENT_SECRET to wp-config.php.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'LinkedIn sign-in', 'mediamack-mobile' ),
				'ok'    => $config['features']['linkedin'],
				'hint'  => $config['features']['linkedin']
					? __( 'Client ID found in wp-config.php.', 'mediamack-mobile' )
					: __( 'Add GWR_LINKEDIN_CLIENT_ID and GWR_LINKEDIN_CLIENT_SECRET to wp-config.php.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'Gistwheel community bridge', 'mediamack-mobile' ),
				'ok'    => $config['features']['bridge'],
				'hint'  => $config['features']['bridge']
					? sprintf( __( 'Shared secret detected. Bridge requests go to %s.', 'mediamack-mobile' ), self::bridge_site_url() )
					: __( 'Set BRIDGE_SECRET in this site\'s wp-config.php. The bridge plugin must be active on the Gistwheel site.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'Push notifications', 'mediamack-mobile' ),
				'ok'    => $config['features']['push'],
				'hint'  => $config['features']['push']
					? __( 'Devices can register, and the app can send a test notification to the signed-in account.', 'mediamack-mobile' )
					: __( 'Enable push below if you want article alerts and message notifications.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'Cross-site messaging', 'mediamack-mobile' ),
				'ok'    => $config['features']['memberSearch'] && $config['features']['bridge'],
				'hint'  => $config['features']['memberSearch'] && $config['features']['bridge']
					? __( 'The app will offer member search once the private bridge advertises it too.', 'mediamack-mobile' )
					: __( 'Keep member search enabled here and update Gistwheel Bridge to 0.5.0 or later.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'AI writing assist', 'mediamack-mobile' ),
				'ok'    => $config['features']['aiAssist'],
				'hint'  => $config['features']['aiAssist']
					? __( 'Available as an opt-in in the app. No provider key is stored on this site.', 'mediamack-mobile' )
					: __( 'Enable AI assist below if app users should be able to opt in.', 'mediamack-mobile' ),
			),
			array(
				'label' => __( 'Advanced reviews', 'mediamack-mobile' ),
				'ok'    => $config['features']['reviews'],
				'hint'  => $config['features']['reviews']
					? __( 'Reviews Pro is available for full detail views.', 'mediamack-mobile' )
					: __( 'Install the Reviews Pro plugin to show rating criteria.', 'mediamack-mobile' ),
			),
		);
	}
}
