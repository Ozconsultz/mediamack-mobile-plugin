<?php
/**
 * Browser handoffs that turn the site's existing Telegram/passkey login into
 * a signed native-app session. No theme or third-party plugin files are edited.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Handoff {

	const COOKIE           = 'mmapp_handoff';
	const TRANSIENT_PREFIX = 'mm_handoff_';
	const STATE_PREFIX     = 'mmapp_';
	const TTL              = 600;

	/**
	 * Registers the front-end handoff handler.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle' ), 1 );
	}

	/**
	 * Handles `?mmapp_auth=passkey|telegram|complete` requests.
	 *
	 * @return void
	 */
	public static function maybe_handle() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only handoff route selector.
		if ( empty( $_GET['mmapp_auth'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only handoff route selector.
		$action = sanitize_key( wp_unslash( $_GET['mmapp_auth'] ) );

		if ( 'complete' === $action ) {
			self::complete();
			return;
		}

		if ( in_array( $action, array( 'passkey', 'telegram' ), true ) ) {
			self::start( $action );
			return;
		}
	}

	/**
	 * Starts a handoff by storing a one-time state in an HttpOnly cookie.
	 *
	 * @param string $provider Provider key.
	 * @return void
	 */
	private static function start( $provider ) {
		if ( ! self::available( $provider ) ) {
			self::redirect_to_app(
				array(
					'error'   => 'mm_handoff_not_configured',
					'message' => __( 'This sign-in option is not configured on the website.', 'mediamack-mobile' ),
				)
			);
		}

		$state = self::STATE_PREFIX . self::random_token();
		set_transient(
			self::TRANSIENT_PREFIX . $state,
			array(
				'provider' => $provider,
				'expires'  => time() + self::TTL,
			),
			self::TTL
		);
		self::set_cookie( $state );

		nocache_headers();
		self::render_page( $provider, $state );
		exit;
	}

	/**
	 * Completes a handoff after the site's own login flow set its auth cookie.
	 *
	 * @return void
	 */
	private static function complete() {
		$state = self::cookie_state();
		$data  = '' !== $state ? get_transient( self::TRANSIENT_PREFIX . $state ) : false;
		delete_transient( self::TRANSIENT_PREFIX . $state );
		self::clear_cookie();

		$provider = is_array( $data ) ? (string) ( $data['provider'] ?? '' ) : '';

		if ( '' === $state || ! is_array( $data ) || ! in_array( $provider, array( 'passkey', 'telegram' ), true ) ) {
			self::redirect_to_app(
				array(
					'error'   => 'mm_handoff_expired',
					'message' => __( 'That sign-in request expired. Please try again.', 'mediamack-mobile' ),
				)
			);
		}

		if ( ! is_user_logged_in() ) {
			self::redirect_to_app(
				array(
					'state'    => $state,
					'provider' => $provider,
					'error'    => 'mm_handoff_not_signed_in',
					'message'  => __( 'The website sign-in did not complete. Please try again.', 'mediamack-mobile' ),
				)
			);
		}

		$session = MM_Auth::session_for_user( get_current_user_id() );
		$user    = is_array( $session['user'] ?? null ) ? $session['user'] : array();

		self::redirect_to_app(
			array(
				'state'        => $state,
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
	 * Whether the provider's website flow is actually available.
	 *
	 * @param string $provider Provider key.
	 * @return bool
	 */
	private static function available( $provider ) {
		if ( 'passkey' === $provider ) {
			return MM_Settings::passkey_available();
		}
		if ( 'telegram' === $provider ) {
			return MM_Settings::telegram_available();
		}
		return false;
	}

	/**
	 * Renders the small browser page that drives the existing website flow.
	 *
	 * @param string $provider Provider key.
	 * @param string $state    One-time handoff state.
	 * @return void
	 */
	private static function render_page( $provider, $state ) {
		$complete_url = add_query_arg( array( 'mmapp_auth' => 'complete' ), home_url( '/' ) );

		$data = array(
			'provider'       => $provider,
			'completeUrl'    => $complete_url,
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			'nonce'          => function_exists( 'gwrp_auth_nonce' ) ? (string) gwrp_auth_nonce() : '',
			'authState'      => function_exists( 'gwrp_auth_state' ) ? (string) gwrp_auth_state() : '',
			'passkeyActions' => array(
				'begin' => 'gwr_passkey_auth_begin',
				'done'  => 'gwr_passkey_auth_complete',
			),
			'telegram'       => function_exists( 'gwrp_telegram_auth_config' )
				? (array) gwrp_telegram_auth_config()
				: array( 'enabled' => false, 'bot_username' => '' ),
			'telegramFields' => function_exists( 'gwrp_telegram_auth_fields' )
				? (array) gwrp_telegram_auth_fields()
				: array( 'action' => 'gwr_telegram_verify', 'nonce' => '', 'auth_state' => '' ),
			'i18n'           => array(
				'working'  => __( 'Signing you in…', 'mediamack-mobile' ),
				'done'     => __( 'Signed in. Returning to the app…', 'mediamack-mobile' ),
				'failed'   => __( 'Sign-in could not be completed. Please try again.', 'mediamack-mobile' ),
				'prompt'   => __( 'Follow your device prompt to confirm your passkey.', 'mediamack-mobile' ),
				'unsupported' => __( 'Passkeys are not available in this browser.', 'mediamack-mobile' ),
			),
		);

		header( 'Content-Type: text/html; charset=utf-8' );
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html__( 'Signing in to Mediamack', 'mediamack-mobile' ); ?></title>
	<style>
		body { font-family: system-ui, -apple-system, Segoe UI, sans-serif; background: #f6f8fb; color: #14213d; margin: 0; padding: 24px; }
		.mmapp-card { max-width: 420px; margin: 40px auto; background: #fff; border-radius: 16px; padding: 24px; box-shadow: 0 10px 30px rgba(20, 33, 61, .08); text-align: center; }
		.mmapp-card h1 { font-size: 20px; margin: 0 0 8px; }
		.mmapp-card p { color: #5b6780; line-height: 1.5; }
		.mmapp-input { width: 100%; box-sizing: border-box; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px; font-size: 16px; margin: 12px 0; }
		.mmapp-button { width: 100%; border: 0; border-radius: 10px; background: #176bc7; color: #fff; font-size: 16px; font-weight: 700; padding: 13px; cursor: pointer; }
		.mmapp-status { min-height: 22px; margin-top: 12px; font-size: 14px; color: #5b6780; }
	</style>
</head>
<body>
	<main class="mmapp-card">
		<h1><?php echo esc_html__( 'Mediamack sign in', 'mediamack-mobile' ); ?></h1>
		<p id="mmapp-status" class="mmapp-status"><?php echo esc_html__( 'Preparing secure sign in…', 'mediamack-mobile' ); ?></p>
		<?php if ( 'passkey' === $provider ) : ?>
			<input id="mmapp-email" class="mmapp-input" type="email" autocomplete="username" placeholder="<?php echo esc_attr__( 'Email address (optional)', 'mediamack-mobile' ); ?>">
			<button id="mmapp-passkey" class="mmapp-button" type="button"><?php echo esc_html__( 'Use my passkey', 'mediamack-mobile' ); ?></button>
		<?php elseif ( 'telegram' === $provider ) : ?>
			<div id="mmapp-telegram"></div>
		<?php endif; ?>
	</main>
	<script>
		(function () {
			var data = <?php echo wp_json_encode( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>;
			var status = document.getElementById('mmapp-status');
			var setStatus = function (text) { if (status) status.textContent = text || ''; };
			var post = function (action, body) {
				var form = new URLSearchParams({ action: action, nonce: data.nonce });
				Object.keys(body || {}).forEach(function (key) { form.set(key, body[key]); });
				if (data.authState && !form.has('auth_state')) form.set('auth_state', data.authState);
				return fetch(data.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: form
				}).then(function (response) { return response.text(); }).then(function (text) { return JSON.parse(text); });
			};
			var b64ToBuffer = function (value) {
				var normalized = String(value || '').replace(/-/g, '+').replace(/_/g, '/');
				var padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4);
				var binary = atob(padded);
				var bytes = new Uint8Array(binary.length);
				for (var i = 0; i < binary.length; i += 1) bytes[i] = binary.charCodeAt(i);
				return bytes.buffer;
			};
			var bufferToB64 = function (buffer) {
				if (!buffer) return '';
				var bytes = new Uint8Array(buffer);
				var binary = '';
				bytes.forEach(function (byte) { binary += String.fromCharCode(byte); });
				return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
			};
			var finish = function () { window.location.assign(data.completeUrl); };

			if (data.provider === 'passkey') {
				setStatus(data.i18n.prompt);
				document.getElementById('mmapp-passkey').addEventListener('click', function () {
					if (!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext)) {
						setStatus(data.i18n.unsupported);
						return;
					}
					var email = (document.getElementById('mmapp-email').value || '').trim();
					setStatus(data.i18n.prompt);
					post(data.passkeyActions.begin, { nonce: data.nonce, email: email })
						.then(function (begin) {
							if (!begin.success || !begin.data || !begin.data.publicKey) {
								setStatus((begin.data && begin.data.message) || data.i18n.failed);
								return null;
							}
							var options = begin.data.publicKey;
							options.challenge = b64ToBuffer(options.challenge);
							(options.allowCredentials || []).forEach(function (item) { item.id = b64ToBuffer(item.id); });
							return navigator.credentials.get({ publicKey: options });
						})
						.then(function (credential) {
							if (!credential) return null;
							return {
								id: credential.id,
								rawId: bufferToB64(credential.rawId),
								type: credential.type || 'public-key',
								clientDataJSON: bufferToB64(credential.response.clientDataJSON),
								authenticatorData: bufferToB64(credential.response.authenticatorData),
								signature: bufferToB64(credential.response.signature),
								userHandle: bufferToB64(credential.response.userHandle)
							};
						})
						.then(function (response) {
							if (!response) return;
							return post(data.passkeyActions.done, Object.assign({ nonce: data.nonce }, response))
								.then(function (done) {
									if (done.success) {
										setStatus(data.i18n.done);
										setTimeout(finish, 400);
									} else {
										setStatus((done.data && done.data.message) || data.i18n.failed);
									}
								});
						})
						.catch(function (error) {
							setStatus(error && error.name === 'NotAllowedError' ? data.i18n.failed : data.i18n.failed);
						});
				});
			}

			if (data.provider === 'telegram') {
				window.mmappTelegramAuth = function (payload) {
					setStatus(data.i18n.working);
					var fields = data.telegramFields || {};
					var body = { nonce: fields.nonce || data.nonce };
					Object.keys(payload || {}).forEach(function (key) { body[key] = payload[key]; });
					post(fields.action || 'gwr_telegram_verify', body)
						.then(function (json) {
							if (json.success) {
								setStatus(data.i18n.done);
								setTimeout(finish, 600);
							} else {
								setStatus((json.data && json.data.message) || data.i18n.failed);
							}
						})
						.catch(function () { setStatus(data.i18n.failed); });
				};
				if (data.telegram.enabled && data.telegram.bot_username) {
					var script = document.createElement('script');
					script.async = true;
					script.src = 'https://telegram.org/js/telegram-widget.js?22';
					script.setAttribute('data-telegram-login', data.telegram.bot_username);
					script.setAttribute('data-size', 'large');
					script.setAttribute('data-radius', '8');
					script.setAttribute('data-onauth', 'mmappTelegramAuth(user)');
					document.getElementById('mmapp-telegram').appendChild(script);
				} else {
					setStatus(data.i18n.failed);
				}
			}
		}());
	</script>
</body>
</html>
		<?php
	}

	/**
	 * Reads and validates the one-time handoff cookie.
	 *
	 * @return string
	 */
	private static function cookie_state() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- HttpOnly cookie written by this class.
		$value = isset( $_COOKIE[ self::COOKIE ] ) ? (string) wp_unslash( $_COOKIE[ self::COOKIE ] ) : '';
		if ( '' === $value || 0 !== strpos( $value, self::STATE_PREFIX ) ) {
			return '';
		}
		return sanitize_text_field( $value );
	}

	/**
	 * Writes the one-time handoff cookie.
	 *
	 * @param string $state Handoff state.
	 * @return void
	 */
	private static function set_cookie( $state ) {
		setcookie(
			self::COOKIE,
			$state,
			time() + self::TTL,
			COOKIEPATH ? COOKIEPATH : '/',
			COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			is_ssl(),
			true
		);
	}

	/**
	 * Clears the one-time handoff cookie.
	 *
	 * @return void
	 */
	private static function clear_cookie() {
		setcookie(
			self::COOKIE,
			'',
			time() - HOUR_IN_SECONDS,
			COOKIEPATH ? COOKIEPATH : '/',
			COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			is_ssl(),
			true
		);
	}

	/**
	 * Returns a cryptographically random state value.
	 *
	 * @return string
	 */
	private static function random_token() {
		return function_exists( 'random_bytes' )
			? bin2hex( random_bytes( 16 ) )
			: md5( wp_generate_password( 32, true, true ) . microtime( true ) );
	}

	/**
	 * Redirects back to the native app with a session or a safe error.
	 *
	 * @param array $args Query arguments.
	 * @return void
	 */
	private static function redirect_to_app( array $args ) {
		$url = 'mediamack://auth?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}
}
