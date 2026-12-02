<?php
/**
 * Authenticated WordPress Cron dispatcher for hosts that rewrite direct PHP requests.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Cron_Runner {

	const NS = 'mediamack/v1';
	const MAX_EVENTS = 50;
	const LOCK_TIMEOUT = 60;

	/**
	 * Registers the cron runner endpoint.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the authenticated run endpoint.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/cron/run',
			array(
				'methods'             => 'GET,POST',
				'callback'            => array( __CLASS__, 'run' ),
				'permission_callback' => array( __CLASS__, 'authorize' ),
			)
		);
	}

	/**
	 * Authorizes callers using a secret configured outside the database.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function authorize( $request ) {
		if ( ! defined( 'MEDIAMACK_CRON_SECRET' ) || ! is_string( MEDIAMACK_CRON_SECRET ) || strlen( MEDIAMACK_CRON_SECRET ) < 32 ) {
			return new WP_Error(
				'mm_cron_secret_unconfigured',
				__( 'The cron runner secret is not configured.', 'mediamack-mobile' ),
				array( 'status' => 503 )
			);
		}

		$provided = (string) $request->get_header( 'x-mm-cron-key' );
		if ( '' === $provided ) {
			$provided = (string) $request->get_param( 'key' );
		}

		if ( '' === $provided || ! hash_equals( MEDIAMACK_CRON_SECRET, $provided ) ) {
			return new WP_Error(
				'mm_cron_unauthorized',
				__( 'A valid cron runner secret is required.', 'mediamack-mobile' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Runs due WordPress cron callbacks in this request, without spawning wp-cron.php.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function run( $request ) {
		if ( ! function_exists( 'wp_get_ready_cron_jobs' ) || ! function_exists( 'do_action_ref_array' ) ) {
			return new WP_Error(
				'mm_cron_unavailable',
				__( 'WordPress cron dispatch is unavailable.', 'mediamack-mobile' ),
				array( 'status' => 500 )
			);
		}

		$lock = self::acquire_lock();
		if ( false === $lock ) {
			return new WP_Error(
				'mm_cron_already_running',
				__( 'A cron dispatch is already running.', 'mediamack-mobile' ),
				array( 'status' => 409 )
			);
		}

		$ran = 0;
		try {
			$now   = time();
			$ready = wp_get_ready_cron_jobs();
			if ( is_array( $ready ) ) {
				foreach ( $ready as $timestamp => $hooks ) {
					$timestamp = (int) $timestamp;
					if ( $timestamp > $now || ! is_array( $hooks ) ) {
						continue;
					}

					foreach ( $hooks as $hook => $events ) {
						if ( ! is_array( $events ) ) {
							continue;
						}
						foreach ( $events as $event ) {
							if ( $ran >= self::MAX_EVENTS ) {
								break 3;
							}
							if ( ! is_array( $event ) || ! isset( $event['args'] ) || ! is_array( $event['args'] ) ) {
								continue;
							}

							$args     = $event['args'];
							$schedule = isset( $event['schedule'] ) ? $event['schedule'] : false;
							if ( $schedule ) {
								wp_reschedule_event( $timestamp, $schedule, $hook, $args );
							}
							wp_unschedule_event( $timestamp, $hook, $args );
							do_action_ref_array( $hook, $args );
							++$ran;
						}
					}
				}
			}
		} finally {
			self::release_lock( $lock );
		}

		$summary = class_exists( 'MM_Push_Diagnostics' ) ? MM_Push_Diagnostics::summary() : array();
		$last_receipt = isset( $summary['lastReceipt'] ) && is_array( $summary['lastReceipt'] ) ? $summary['lastReceipt'] : array();

		return rest_ensure_response(
			array(
				'ran'         => $ran,
				'lastReceipt' => $last_receipt,
			)
		);
	}

	/**
	 * Acquires WordPress's standard cron lock.
	 *
	 * @return string|false Lock value, or false if another dispatch owns it.
	 */
	private static function acquire_lock() {
		$existing = get_transient( 'doing_cron' );
		if ( false !== $existing && (float) $existing + self::LOCK_TIMEOUT > microtime( true ) ) {
			return false;
		}

		$lock = sprintf( '%.22F', microtime( true ) );
		set_transient( 'doing_cron', $lock, self::LOCK_TIMEOUT );
		return $lock;
	}

	/**
	 * Clears the cron lock only if it is still owned by this request.
	 *
	 * @param string $lock Lock value.
	 * @return void
	 */
	private static function release_lock( $lock ) {
		if ( hash_equals( (string) get_transient( 'doing_cron' ), $lock ) ) {
			delete_transient( 'doing_cron' );
		}
	}
}
