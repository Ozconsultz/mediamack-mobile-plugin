<?php
/**
 * Admin screen and manual update controls.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Admin {

	const PAGE = 'mediamack-mobile';

	/**
	 * Registers admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_filter( 'plugin_action_links_' . MM_Updater::plugin_file(), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_post_mm_mobile_save_token', array( __CLASS__, 'save_token' ) );
		add_action( 'admin_post_mm_mobile_check_updates', array( __CLASS__, 'check_updates' ) );
		add_action( 'admin_post_mm_mobile_save_setup', array( __CLASS__, 'save_setup' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Adds the settings page under Settings.
	 */
	public static function add_page() {
		add_options_page(
			__( 'Mediamack Mobile', 'mediamack-mobile' ),
			__( 'Mediamack Mobile', 'mediamack-mobile' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Adds links on the Plugins page row.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$links['settings'] = '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'mediamack-mobile' ) . '</a>';
		$links['check']    = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_mobile_check_updates' ), 'mm_mobile_check_updates' ) ) . '">' . esc_html__( 'Check for updates', 'mediamack-mobile' ) . '</a>';
		$links['releases'] = '<a href="https://github.com/' . MM_Updater::REPO . '/releases" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Releases', 'mediamack-mobile' ) . '</a>';
		return $links;
	}

	/**
	 * Saves or clears the encrypted GitHub token.
	 */
	public static function save_token() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'mediamack-mobile' ) );
		}
		check_admin_referer( 'mm_mobile_save_token' );

		$token = isset( $_POST['mm_github_token'] ) ? sanitize_text_field( wp_unslash( $_POST['mm_github_token'] ) ) : '';
		$saved = MM_Updater::save_token( $token );
		update_option( MM_Updater::LAST_CHECK_OPTION, current_time( 'mysql' ), false );

		if ( $saved ) {
			delete_option( MM_Updater::ERROR_OPTION );
		} else {
			update_option( MM_Updater::ERROR_OPTION, __( 'This server cannot encrypt the token. OpenSSL is required.', 'mediamack-mobile' ), false );
		}

		wp_safe_redirect(
			add_query_arg(
				array( 'page' => self::PAGE, 'mm_saved' => $saved ? '1' : '0' ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Forces a GitHub release check and refreshes WordPress's update cache.
	 */
	public static function check_updates() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to check for updates.', 'mediamack-mobile' ) );
		}
		check_admin_referer( 'mm_mobile_check_updates' );

		delete_site_transient( MM_Updater::RELEASE_TRANSIENT );
		update_option( MM_Updater::LAST_CHECK_OPTION, current_time( 'mysql' ), false );

		$release = MM_Updater::fetch_release();
		if ( is_wp_error( $release ) ) {
			update_option( MM_Updater::ERROR_OPTION, $release->get_error_message(), false );
		} else {
			delete_option( MM_Updater::ERROR_OPTION );
			set_site_transient( MM_Updater::RELEASE_TRANSIENT, $release, MM_Updater::CACHE_SECONDS );
		}

		wp_clean_plugins_cache();
		wp_update_plugins();

		wp_safe_redirect(
			add_query_arg(
				array( 'page' => self::PAGE, 'mm_checked' => '1' ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Saves the guided setup options shown on the settings page.
	 */
	public static function save_setup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'mediamack-mobile' ) );
		}
		check_admin_referer( 'mm_mobile_save_setup' );

		$fields = array(
			'otp_enabled',
			'push_enabled',
			'push_test_enabled',
			'ai_assist_enabled',
			'member_search_enabled',
			'google_client_id',
			'google_client_secret',
			'linkedin_client_id',
			'linkedin_client_secret',
			'passkey_url',
			'telegram_url',
			'bridge_site_url',
			'ads_enabled',
			'admob_app_id',
			'admob_banner_id',
			'admob_native_id',
			'admob_interstitial_id',
		);

		foreach ( $fields as $field ) {
			$value = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
			$checkboxes = array( 'otp_enabled', 'ads_enabled', 'push_enabled', 'push_test_enabled', 'ai_assist_enabled', 'member_search_enabled' );
			if ( in_array( $field, $checkboxes, true ) && ! isset( $_POST[ $field ] ) ) {
				$value = '0';
			}
			if ( '' === $value && in_array( $field, array( 'google_client_secret', 'linkedin_client_secret' ), true ) ) {
				continue;
			}
			MM_Settings::update_option( $field, $value );
		}

		wp_safe_redirect(
			add_query_arg(
				array( 'page' => self::PAGE, 'mm_setup_saved' => '1' ),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Shows save/check confirmations on the plugin settings page.
	 */
	public static function notices() {
		if ( ! isset( $_GET['page'] ) || self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}

		if ( isset( $_GET['mm_saved'] ) ) {
			$saved = '1' === sanitize_key( wp_unslash( $_GET['mm_saved'] ) );
			self::notice( $saved ? __( 'GitHub token saved.', 'mediamack-mobile' ) : __( 'The token could not be saved.', 'mediamack-mobile' ), $saved ? 'success' : 'error' );
		}
		if ( isset( $_GET['mm_setup_saved'] ) ) {
			self::notice( __( 'Setup saved. The app will pick up these settings the next time it refreshes.', 'mediamack-mobile' ), 'success' );
		}
		if ( isset( $_GET['mm_checked'] ) ) {
			$error = (string) get_option( MM_Updater::ERROR_OPTION, '' );
			self::notice(
				'' === $error ? __( 'Update check complete.', 'mediamack-mobile' ) : $error,
				'' === $error ? 'success' : 'error'
			);
		}
	}

	/**
	 * Renders the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$has_token = '' !== MM_Updater::get_token();
		$release   = MM_Updater::get_release();
		$latest    = is_array( $release ) ? $release['version'] : __( 'Unknown', 'mediamack-mobile' );
		$available = is_array( $release ) && version_compare( $release['version'], MEDIAMACK_MOBILE_VERSION, '>' );
		$last_check = (string) get_option( MM_Updater::LAST_CHECK_OPTION, '' );
		$error      = (string) get_option( MM_Updater::ERROR_OPTION, '' );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Mediamack Mobile', 'mediamack-mobile' ); ?></h1>
			<p><?php echo esc_html__( 'Settings for the optional companion plugin used by the Mediamack Android app.', 'mediamack-mobile' ); ?></p>

			<?php if ( $available ) : ?>
				<div class="notice notice-success inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: new plugin version */
								__( 'Version %s is available.', 'mediamack-mobile' ),
								$latest
							)
						);
						?>
						<a href="<?php echo esc_url( self::upgrade_url() ); ?>"><?php echo esc_html__( 'Update now', 'mediamack-mobile' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<h2><?php echo esc_html__( 'Quick setup', 'mediamack-mobile' ); ?></h2>
			<p><?php echo esc_html__( 'Use this page to connect the app. Values marked “wp-config.php” are read from the site config and cannot be edited here.', 'mediamack-mobile' ); ?></p>

			<table class="widefat striped" style="max-width: 760px;">
				<thead>
					<tr>
						<th><?php echo esc_html__( 'Feature', 'mediamack-mobile' ); ?></th>
						<th><?php echo esc_html__( 'Status', 'mediamack-mobile' ); ?></th>
						<th><?php echo esc_html__( 'What to do', 'mediamack-mobile' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( MM_Settings::setup_checklist() as $item ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $item['label'] ); ?></strong></td>
							<td>
								<span style="color: <?php echo $item['ok'] ? '#1E7A50' : '#B13A3A'; ?>;">
									<?php echo $item['ok'] ? esc_html__( 'Ready', 'mediamack-mobile' ) : esc_html__( 'Action needed', 'mediamack-mobile' ); ?>
								</span>
							</td>
							<td><?php echo esc_html( $item['hint'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 18px; max-width: 760px;">
				<input type="hidden" name="action" value="mm_mobile_save_setup" />
				<?php wp_nonce_field( 'mm_mobile_save_setup' ); ?>

				<h3><?php echo esc_html__( 'Sign-in options', 'mediamack-mobile' ); ?></h3>
				<label>
					<input type="checkbox" name="otp_enabled" value="1" <?php checked( '0' !== MM_Settings::option( 'otp_enabled' ) ); ?> />
					<?php echo esc_html__( 'Allow email one-time codes', 'mediamack-mobile' ); ?>
				</label>

				<table class="form-table" role="presentation">
					<tbody>
						<?php
						self::text_field( 'Google client ID', 'google_client_id', MM_Settings::oauth_client_id( 'google' ), 'google_client_id' );
						self::text_field( 'Google client secret', 'google_client_secret', '', 'google_client_secret', true, self::secret_hint( 'google' ) );
						self::text_field( 'LinkedIn client ID', 'linkedin_client_id', MM_Settings::oauth_client_id( 'linkedin' ), 'linkedin_client_id' );
						self::text_field( 'LinkedIn client secret', 'linkedin_client_secret', '', 'linkedin_client_secret', true, self::secret_hint( 'linkedin' ) );
						self::text_field( 'Passkey handoff URL', 'passkey_url', MM_Settings::option( 'passkey_url' ), 'passkey_url', false, 'Leave blank to use the built-in handoff that drives the site’s Reviews Pro passkeys.' );
						self::text_field( 'Telegram handoff URL', 'telegram_url', MM_Settings::option( 'telegram_url' ), 'telegram_url', false, 'Leave blank to use the built-in handoff that drives the site’s configured Telegram Login Widget.' );
						self::text_field( 'Gistwheel bridge site URL', 'bridge_site_url', MM_Settings::bridge_site_url(), 'bridge_site_url' );
						?>
					</tbody>
				</table>

				<h3><?php echo esc_html__( 'App features', 'mediamack-mobile' ); ?></h3>
				<p class="description"><?php echo esc_html__( 'These flags are sent to the app. AI assist remains opt-in for each user and no provider key is stored here.', 'mediamack-mobile' ); ?></p>
				<label>
					<input type="checkbox" name="push_enabled" value="1" <?php checked( '0' !== MM_Settings::option( 'push_enabled' ), true ); ?> />
					<?php echo esc_html__( 'Enable push notifications', 'mediamack-mobile' ); ?>
				</label>
				<br />
				<label>
					<input type="checkbox" name="push_test_enabled" value="1" <?php checked( '0' !== MM_Settings::option( 'push_test_enabled' ), true ); ?> />
					<?php echo esc_html__( 'Allow the app to send a test notification to the signed-in account', 'mediamack-mobile' ); ?>
				</label>
				<br />
				<label>
					<input type="checkbox" name="member_search_enabled" value="1" <?php checked( '0' !== MM_Settings::option( 'member_search_enabled' ), true ); ?> />
					<?php echo esc_html__( 'Enable cross-site member search (also requires Gistwheel Bridge 0.5.0+)', 'mediamack-mobile' ); ?>
				</label>
				<br />
				<label>
					<input type="checkbox" name="ai_assist_enabled" value="1" <?php checked( '0' !== MM_Settings::option( 'ai_assist_enabled' ), true ); ?> />
					<?php echo esc_html__( 'Offer opt-in AI writing assist', 'mediamack-mobile' ); ?>
				</label>

				<h3><?php echo esc_html__( 'Ad spaces', 'mediamack-mobile' ); ?></h3>
				<label>
					<input type="checkbox" name="ads_enabled" value="1" <?php checked( '0' !== MM_Settings::option( 'ads_enabled' ) ); ?> />
					<?php echo esc_html__( 'Send ad configuration to the app', 'mediamack-mobile' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Ad unit IDs are public. The AdMob app ID must also be set in app.json before a signed build. See the README for the full guide.', 'mediamack-mobile' ); ?></p>
				<table class="form-table" role="presentation">
					<tbody>
						<?php
						self::text_field( 'AdMob app ID', 'admob_app_id', MM_Settings::option( 'admob_app_id' ), 'admob_app_id' );
						self::text_field( 'Banner unit ID', 'admob_banner_id', MM_Settings::option( 'admob_banner_id' ), 'admob_banner_id' );
						self::text_field( 'Native unit ID', 'admob_native_id', MM_Settings::option( 'admob_native_id' ), 'admob_native_id' );
						self::text_field( 'Interstitial unit ID', 'admob_interstitial_id', MM_Settings::option( 'admob_interstitial_id' ), 'admob_interstitial_id' );
						?>
					</tbody>
				</table>

				<?php submit_button( __( 'Save setup', 'mediamack-mobile' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'GitHub access', 'mediamack-mobile' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mm_mobile_save_token" />
				<?php wp_nonce_field( 'mm_mobile_save_token' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mm_github_token"><?php echo esc_html__( 'Personal access token', 'mediamack-mobile' ); ?></label></th>
						<td>
							<input type="password" id="mm_github_token" name="mm_github_token" value="" autocomplete="off" class="regular-text" />
							<p class="description">
								<?php
								echo esc_html__(
									'Needed to read the private plugin repository. Use a fine-grained token with Contents: Read-only access to Ozconsultz/mediamack-mobile-plugin, or a classic token with repo scope. Leave blank to clear.',
									'mediamack-mobile'
								);
								?>
							</p>
							<?php if ( $has_token ) : ?>
								<p class="description"><?php echo esc_html( sprintf( __( 'Saved token: %s', 'mediamack-mobile' ), MM_Updater::token_hint() ) ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save token', 'mediamack-mobile' ) ); ?>
			</form>

			<h2><?php echo esc_html__( 'Updates', 'mediamack-mobile' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mm_mobile_check_updates" />
				<?php wp_nonce_field( 'mm_mobile_check_updates' ); ?>
				<?php submit_button( __( 'Check for updates', 'mediamack-mobile' ), 'secondary' ); ?>
			</form>

			<table class="widefat striped" style="max-width: 640px;">
				<tbody>
					<tr><th><?php echo esc_html__( 'Current version', 'mediamack-mobile' ); ?></th><td><?php echo esc_html( MEDIAMACK_MOBILE_VERSION ); ?></td></tr>
					<tr><th><?php echo esc_html__( 'Latest release', 'mediamack-mobile' ); ?></th><td><?php echo esc_html( $latest ); ?></td></tr>
					<tr><th><?php echo esc_html__( 'Last checked', 'mediamack-mobile' ); ?></th><td><?php echo esc_html( '' === $last_check ? __( 'Never', 'mediamack-mobile' ) : $last_check ); ?></td></tr>
					<tr><th><?php echo esc_html__( 'Token', 'mediamack-mobile' ); ?></th><td><?php echo esc_html( $has_token ? __( 'Configured', 'mediamack-mobile' ) : __( 'Not configured', 'mediamack-mobile' ) ); ?></td></tr>
				</tbody>
			</table>

			<p class="description">
				<?php
				echo esc_html__(
					'Once a token is saved, WordPress will show normal plugin updates on the Plugins page. Releases are cached for six hours; use Check for updates to refresh immediately.',
					'mediamack-mobile'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Builds the core upgrade URL for this plugin.
	 *
	 * @return string
	 */
	private static function upgrade_url() {
		return wp_nonce_url(
			admin_url( 'update.php?action=upgrade-plugin&plugin=' . urlencode( MM_Updater::plugin_file() ) ),
			'upgrade-plugin_' . MM_Updater::plugin_file()
		);
	}

	/**
	 * Renders one setup text field.
	 *
	 * @param string $label       Label.
	 * @param string $name        Option and POST field name.
	 * @param string $value       Current value.
	 * @param string $id          Input id.
	 * @param bool   $secret      Whether this is a password field.
	 * @param string $description Optional help text.
	 */
	private static function text_field( $label, $name, $value, $id, $secret = false, $description = '' ) {
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input
					type="<?php echo $secret ? 'password' : 'text'; ?>"
					id="<?php echo esc_attr( $id ); ?>"
					name="<?php echo esc_attr( $name ); ?>"
					value="<?php echo esc_attr( $value ); ?>"
					autocomplete="off"
					class="regular-text"
				/>
				<?php if ( '' !== $description ) : ?>
					<p class="description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Returns a non-secret hint for a configured provider secret.
	 *
	 * @param string $provider google|linkedin.
	 * @return string
	 */
	private static function secret_hint( $provider ) {
		$constant = 'google' === $provider ? 'GWR_GOOGLE_CLIENT_SECRET' : 'GWR_LINKEDIN_CLIENT_SECRET';
		if ( defined( $constant ) && '' !== trim( (string) constant( $constant ) ) ) {
			return __( 'Configured in wp-config.php. Leave blank to keep it.', 'mediamack-mobile' );
		}
		return __( 'Stored on the server; never sent to the app.', 'mediamack-mobile' );
	}

	/**
	 * Prints an admin notice.
	 *
	 * @param string $message Message.
	 * @param string $type    Notice class.
	 */
	private static function notice( $message, $type ) {
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}
}
