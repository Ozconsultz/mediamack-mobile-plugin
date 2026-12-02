<?php
/**
 * Plugin Name:       Mediamack Mobile
 * Plugin URI:        https://github.com/Ozconsultz/mediamack-mobile
 * Description:       Token authentication, app configuration and push notifications for the Mediamack Android app.
 * Version:           1.7.8
 * Author:            Ozconsultz
 * Author URI:        https://gistwheel.com/
 * License:           GPL-2.0-or-later
 * Text Domain:       mediamack-mobile
 */

defined( 'ABSPATH' ) || exit;

define( 'MEDIAMACK_MOBILE_VERSION', '1.7.8' );
define( 'MEDIAMACK_MOBILE_PATH', plugin_dir_path( __FILE__ ) );

require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-auth.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-settings.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-config.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-push.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-push-diagnostics.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-cron-runner.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-push-relay.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-updater.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-otp.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-social.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-handoff.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-bridge-sso.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-app-parity.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-app-data.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-app-notifications.php';
require_once MEDIAMACK_MOBILE_PATH . 'includes/class-mm-admin.php';

register_activation_hook( __FILE__, array( 'MM_Mobile_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'MM_Mobile_Installer', 'deactivate' ) );

final class MM_Mobile_Installer {
	/**
	 * Creates plugin tables.
	 */
	public static function activate() {
		MM_Auth::create_table();
		MM_Push::create_table();
		MM_Updater::activate();
	}

	/**
	 * Placeholder for future cleanup on deactivation.
	 */
	public static function deactivate() {
		// Tokens are intentionally kept so users stay signed in after a temporary deactivation.
	}
}

MM_Auth::init();
MM_Config::init();
MM_Push::init();
MM_Cron_Runner::init();
MM_Push_Relay::init();
MM_OTP::init();
MM_Social::init();
MM_Handoff::init();
MM_Bridge_SSO::init();
MM_App_Data::init();
MM_App_Notifications::init();
MM_Updater::init();
MM_Admin::init();
