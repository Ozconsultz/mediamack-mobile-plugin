<?php
/**
 * Expo push notification registration and delivery.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Push {

	const NS = 'mediamack/v1';

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 10, 3 );
	}

	/**
	 * Creates the device token table.
	 */
	public static function create_table() {
		global $wpdb;

		$table   = $wpdb->prefix . 'mediamack_push_tokens';
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			token varchar(255) NOT NULL,
			platform varchar(20) NOT NULL DEFAULT 'android',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY user_token (user_id, token),
			KEY token (token)
		) {$collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Registers push token routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/push/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'register_token' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
			)
		);

		register_rest_route(
			self::NS,
			'/push/unregister',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'unregister_token' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
			)
		);

		register_rest_route(
			self::NS,
			'/push/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'send_test' ),
				'permission_callback' => array( __CLASS__, 'can_test' ),
			)
		);
	}

	/**
	 * Stores (or refreshes) a device push token for the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function register_token( $request ) {
		global $wpdb;

		$token    = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$platform = sanitize_key( (string) $request->get_param( 'platform' ) );

		if ( '' === $token || strlen( $token ) > 255 ) {
			return new WP_Error( 'mm_invalid_token', __( 'Invalid push token.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}

		$registered = $wpdb->replace(
			$wpdb->prefix . 'mediamack_push_tokens',
			array(
				'user_id'    => get_current_user_id(),
				'token'      => $token,
				'platform'   => in_array( $platform, array( 'android', 'ios', 'web' ), true ) ? $platform : 'android',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%s' )
		);
		if ( false === $registered ) {
			return new WP_Error(
				'mm_push_registration_failed',
				__( 'The device could not be registered for push notifications. Please retry.', 'mediamack-mobile' ),
				array( 'status' => 500 )
			);
		}

		return rest_ensure_response( array( 'registered' => true ) );
	}

	/**
	 * Removes a device token for the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function unregister_token( $request ) {
		global $wpdb;

		$token = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$wpdb->delete(
			$wpdb->prefix . 'mediamack_push_tokens',
			array(
				'user_id' => get_current_user_id(),
				'token'   => $token,
			),
			array( '%d', '%s' )
		);

		return rest_ensure_response( array( 'unregistered' => true ) );
	}

	/**
	 * Permission callback for the account-scoped push test.
	 *
	 * @return true|WP_Error
	 */
	public static function can_test() {
		$authenticated = MM_Auth::is_authenticated();
		if ( is_wp_error( $authenticated ) ) {
			return $authenticated;
		}
		if ( '0' === MM_Settings::option( 'push_enabled' ) || '0' === MM_Settings::option( 'push_test_enabled' ) ) {
			return new WP_Error( 'mm_push_test_disabled', __( 'Push testing is disabled on this site.', 'mediamack-mobile' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Sends a diagnostic notification to the signed-in account only.
	 *
	 * The response reports only whether Expo accepted the batch. It never
	 * returns device tokens, user identifiers or delivery receipts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function send_test( $request ) {
		global $wpdb;

		$user_id = absint( get_current_user_id() );
		$key     = 'mm_push_test_' . $user_id;
		if ( get_transient( $key ) ) {
			return new WP_Error(
				'mm_push_test_rate_limited',
				__( 'Please wait a few seconds before sending another test.', 'mediamack-mobile' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $key, 1, 15 );

		$table = $wpdb->prefix . 'mediamack_push_tokens';
		$count = absint(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(DISTINCT token) FROM {$table} WHERE user_id = %d", $user_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);
		if ( 0 === $count ) {
			return new WP_Error(
				'mm_push_token_missing',
				__( 'No device is registered for this account. Reopen the app and retry push setup.', 'mediamack-mobile' ),
				array( 'status' => 400 )
			);
		}

		$batches = self::send(
			__( 'Mediamack push test', 'mediamack-mobile' ),
			__( 'Push notifications are working on this device.', 'mediamack-mobile' ),
			array(
				'type'             => 'test',
				'notificationType' => 'test',
				'url'              => '/settings',
			),
			$user_id
		);

		if ( 0 === $batches ) {
			$summary   = class_exists( 'MM_Push_Diagnostics' ) ? MM_Push_Diagnostics::summary() : array();
			$expo_code = (string) ( $summary['lastExpo']['code'] ?? '' );
			$message   = __( 'The push service did not accept the test notification. Try again shortly.', 'mediamack-mobile' );

			if ( in_array( $expo_code, array( 'expo_devicenotregistered', 'expo_mismatchedsenderid', 'expo_invalidexpotoken' ), true ) ) {
				$message = __( 'This device token is no longer valid, so it was removed. Reinstall the latest APK, reopen the app, then send the test again.', 'mediamack-mobile' );
			}

			return new WP_Error(
				'mm_push_delivery_failed',
				$message,
				array(
					'status'   => 502,
					'expoCode' => $expo_code,
				)
			);
		}

		return rest_ensure_response(
			array(
				'sent'    => true,
				'accepted' => absint( $batches ),
			)
		);
	}

	/**
	 * Sends a push when a post is published.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 */
	public static function on_publish( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status || 'post' !== $post->post_type ) {
			return;
		}

		$body = wp_trim_words( strip_tags( (string) $post->post_content ), 20, '…' );
		self::send(
			get_the_title( $post ),
			$body,
			array(
				'url'    => get_permalink( $post ),
				'postId' => (int) $post->ID,
			)
		);
	}

	/**
	 * Sends a notification to one user or all registered devices in batches of 100.
	 *
	 * @param string $title   Notification title.
	 * @param string $body    Notification body.
	 * @param array  $data    Custom data delivered with the notification.
	 * @param int    $user_id Optional user ID. Zero broadcasts to every device.
	 * @return int Number of batches accepted by Expo.
	 */
	public static function send( $title, $body, $data = array(), $user_id = 0 ) {
		global $wpdb;

		$table   = $wpdb->prefix . 'mediamack_push_tokens';
		$user_id = absint( $user_id );

		/*
		 * Active installs re-register every time the app returns to the
		 * foreground, which refreshes `created_at`. Dropping rows that have not
		 * been refreshed in 90 days keeps uninstalled devices from failing
		 * every batch with DeviceNotRegistered.
		 */
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 90 * DAY_IN_SECONDS ) );
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		if ( $user_id > 0 ) {
			$tokens = $wpdb->get_col(
				$wpdb->prepare( "SELECT DISTINCT token FROM {$table} WHERE user_id = %d LIMIT 5000", $user_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		} else {
			$tokens = $wpdb->get_col( "SELECT DISTINCT token FROM {$table} LIMIT 5000" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		if ( empty( $tokens ) ) {
			MM_Push_Diagnostics::record_expo_result( 0, 0, 0, 0, 0, 'no_tokens' );
			return 0;
		}

		$batch_accepted_total = 0;
		$batch_rejected_total = 0;
		$messages_sent         = 0;
		$messages_rejected    = 0;
		$invalid_removed       = 0;
		$error_code            = '';

		foreach ( array_chunk( $tokens, 100 ) as $batch ) {
			$messages = array();
			foreach ( $batch as $token ) {
				$messages[] = array(
					'to'    => $token,
					'title' => wp_strip_all_tags( $title ),
					'body'  => wp_strip_all_tags( $body ),
					'sound' => 'default',
					'data'  => $data,
				);
			}

			$response = wp_remote_post(
				'https://exp.host/--/api/v2/push/send',
				array(
					'timeout' => 10,
					'headers' => array(
						'Accept'       => 'application/json',
						'Content-Type' => 'application/json',
					),
					'body'    => wp_json_encode( $messages ),
				)
			);

			if ( is_wp_error( $response ) ) {
				++$batch_rejected_total;
				$messages_rejected += count( $batch );
				$error_code = 'expo_request_failed';
				continue;
			}

			$cleanup = self::cleanup_invalid_tokens( $batch, $response );
			if ( is_array( $cleanup ) ) {
				$invalid_removed += absint( $cleanup['invalid_removed'] );
				$batch_accepted = absint( $cleanup['accepted'] );
				$batch_rejected = absint( $cleanup['rejected'] );
				$error_code      = (string) ( $cleanup['error_code'] ?? '' );

				if ( $batch_accepted > 0 ) {
					++$batch_accepted_total;
					$messages_sent += $batch_accepted;
				} else {
					++$batch_rejected_total;
					$messages_rejected += $batch_rejected;
				}
			} else {
				++$batch_rejected_total;
				$messages_rejected += count( $batch );
				$error_code = 'expo_invalid_response';
			}
		}

		MM_Push_Diagnostics::record_expo_result( $batch_accepted_total, $batch_rejected_total, $messages_sent, $messages_rejected, $invalid_removed, $error_code );

		return (int) $batch_accepted_total;
	}

	/**
	 * Removes tokens Expo reports as invalid.
	 *
	 * @param array    $tokens   Tokens sent in this batch, in request order.
	 * @param mixed    $response HTTP response from Expo.
	 * @return array
	 */
	private static function cleanup_invalid_tokens( array $tokens, $response ) {
		global $wpdb;

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['data'] ) || ! is_array( $body['data'] ) ) {
			return array(
				'accepted'       => 0,
				'rejected'       => 1,
				'invalid_removed' => 0,
				'error_code'     => 'expo_invalid_response',
			);
		}

		$accepted = 0;
		$rejected = 0;
		$invalid_removed = 0;
		$error_code = '';

		/*
		 * Expo reports dead devices with DeviceNotRegistered, and tokens minted
		 * for another Firebase sender with MismatchedSenderId. Both are
		 * permanent for that token, so they must be removed or every future
		 * batch keeps failing.
		 */
		$removable = array( 'InvalidExpoToken', 'DeviceNotRegistered', 'MismatchedSenderId' );

		foreach ( $body['data'] as $index => $result ) {
			if ( ! is_array( $result ) || 'error' !== (string) ( $result['status'] ?? '' ) ) {
				if ( is_array( $result ) ) {
					++$accepted;
				}
				continue;
			}

			$details = is_array( $result['details'] ?? null ) ? $result['details'] : array();
			$code    = (string) ( $details['error'] ?? '' );
			if ( '' === $error_code && '' !== $code ) {
				$error_code = $code;
			}
			if ( ! in_array( $code, $removable, true ) ) {
				++$rejected;
				continue;
			}

			$token = $tokens[ $index ] ?? '';
			if ( ! is_string( $token ) || '' === $token ) {
				continue;
			}

			++$rejected;

			$wpdb->delete(
				$wpdb->prefix . 'mediamack_push_tokens',
				array( 'token' => $token ),
				array( '%s' )
			);
			++$invalid_removed;
		}

		return array(
			'accepted'        => $accepted,
			'rejected'        => $rejected,
			'invalid_removed' => $invalid_removed,
			'error_code'      => $error_code,
		);
	}
}
