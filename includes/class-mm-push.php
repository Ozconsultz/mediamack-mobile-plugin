<?php
/**
 * Expo push notification registration and delivery.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Push {

	const NS = 'mediamack/v1';
	const RECEIPT_DELAY = 900;

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 10, 3 );
		add_action( 'mm_process_push_receipts', array( __CLASS__, 'process_receipts' ), 10, 2 );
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
		$target_token = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$count = absint(
			'' !== $target_token
				? $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND token = %s",
						$user_id,
						$target_token
					) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				)
				: $wpdb->get_var(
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
			$user_id,
			$target_token
		);

		if ( 0 === $batches ) {
			$summary   = class_exists( 'MM_Push_Diagnostics' ) ? MM_Push_Diagnostics::summary() : array();
			$expo_code = (string) ( $summary['lastExpo']['code'] ?? '' );
			$message   = __( 'The push service did not accept the test notification. Try again shortly.', 'mediamack-mobile' );

			if ( in_array( $expo_code, array( 'devicenotregistered', 'mismatchedsenderid', 'invalidexpotoken' ), true ) ) {
				$message = __( 'This device token was rejected and removed. Refresh device registration, then send the test again.', 'mediamack-mobile' );
			}

			return new WP_Error(
				'mm_push_delivery_failed',
				$message,
				array(
					'status'      => 502,
					'expoCode'    => $expo_code,
					'receipts'    => $summary['receipts'] ?? array(),
					'lastReceipt' => $summary['lastReceipt'] ?? array(),
				)
			);
		}

		return rest_ensure_response(
			array(
				'sent'       => true,
				'accepted'   => absint( $batches ),
				'delivery'   => 'queued',
				'message'    => __( 'Expo accepted the push request. Delivery receipts are checked asynchronously; acceptance does not confirm that the device displayed it.', 'mediamack-mobile' ),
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
	 * @param string $target_token Optional single registered token for a device-scoped test.
	 * @return int Number of batches accepted by Expo.
	 */
	public static function send( $title, $body, $data = array(), $user_id = 0, $target_token = '' ) {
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

		if ( '' !== $target_token && $user_id > 0 ) {
			$tokens = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT token FROM {$table} WHERE user_id = %d AND token = %s",
					$user_id,
					$target_token
				) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		} elseif ( $user_id > 0 ) {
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
		$tickets_with_receipt_id = 0;
		$tickets_missing_receipt_id = 0;
		$error_code            = '';
		$receipt_map           = array();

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
			$http_status = (int) wp_remote_retrieve_response_code( $response );
			if ( $http_status < 200 || $http_status >= 300 ) {
				++$batch_rejected_total;
				$messages_rejected += count( $batch );
				$error_code = $http_status > 0 ? 'expo_http_' . $http_status : 'expo_invalid_response';
				continue;
			}

			$cleanup = self::cleanup_invalid_tokens( $batch, $response );
			if ( is_array( $cleanup ) ) {
				$invalid_removed += absint( $cleanup['invalid_removed'] );
				$batch_accepted = absint( $cleanup['accepted'] );
				$batch_rejected = absint( $cleanup['rejected'] );
				$error_code      = (string) ( $cleanup['error_code'] ?? '' );
				$receipt_map     = array_merge( $receipt_map, (array) ( $cleanup['receipts'] ?? array() ) );
				$tickets_with_receipt_id += absint( $cleanup['tickets_with_receipt_id'] ?? 0 );
				$tickets_missing_receipt_id += absint( $cleanup['tickets_missing_receipt_id'] ?? 0 );

				if ( $batch_accepted > 0 ) {
					++$batch_accepted_total;
					$messages_sent += $batch_accepted;
				} else {
					++$batch_rejected_total;
				}
				$messages_rejected += $batch_rejected;
			} else {
				++$batch_rejected_total;
				$messages_rejected += count( $batch );
				$error_code = 'expo_invalid_response';
			}
		}

		$schedule_results = self::schedule_receipt_checks( $receipt_map );
		MM_Push_Diagnostics::record_expo_result(
			$batch_accepted_total,
			$batch_rejected_total,
			$messages_sent,
			$messages_rejected,
			$invalid_removed,
			$error_code,
			$tickets_with_receipt_id,
			$tickets_missing_receipt_id,
			$schedule_results['attempted'],
			$schedule_results['failed']
		);

		return (int) $batch_accepted_total;
	}

	/**
	 * Schedules bounded Expo receipt checks without persisting raw device tokens.
	 *
	 * @param array $receipt_map Expo receipt ID to SHA-256 token hash.
	 * @return void
	 */
	private static function schedule_receipt_checks( array $receipt_map ) {
		$results = array(
			'attempted' => 0,
			'failed'    => 0,
		);
		foreach ( array_chunk( $receipt_map, 100, true ) as $batch ) {
			++$results['attempted'];
			$scheduled = wp_schedule_single_event( time() + self::RECEIPT_DELAY, 'mm_process_push_receipts', array( $batch, 1 ) );
			if ( false === $scheduled || is_wp_error( $scheduled ) ) {
				++$results['failed'];
				MM_Push_Diagnostics::record_receipt_result( 0, 0, 0, count( $batch ), 0, 'schedule_failed' );
			}
		}
		return $results;
	}

	/**
	 * Checks asynchronous Expo receipts and removes permanently invalid tokens.
	 *
	 * @param array $receipt_map Expo receipt ID to SHA-256 token hash.
	 * @param int   $attempt Retry count for receipts not ready or transient API failures.
	 * @return void
	 */
	public static function process_receipts( $receipt_map, $attempt = 1 ) {
		global $wpdb;

		$receipt_map = self::sanitize_receipt_map( $receipt_map );
		if ( empty( $receipt_map ) ) {
			return;
		}

		$response = wp_remote_post(
			'https://exp.host/--/api/v2/push/getReceipts',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				'body'    => wp_json_encode( array( 'ids' => array_keys( $receipt_map ) ) ),
			)
		);

		$retry_map = array();
		if ( is_wp_error( $response ) ) {
			MM_Push_Diagnostics::record_receipt_result( 0, 0, 0, count( $receipt_map ), 0, 'request_failed' );
			$retry_map = $receipt_map;
		} else {
			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( $status < 200 || $status >= 300 || ! is_array( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
				$code = $status > 0 ? 'http_' . $status : 'invalid_response';
				MM_Push_Diagnostics::record_receipt_result( $status, 0, 0, count( $receipt_map ), 0, $code );
				$retry_map = $receipt_map;
			} else {
				$handed_off = 0;
				$rejected  = 0;
				$pending   = 0;
				$invalid_hashes = array();
				$error_code = '';

				foreach ( $receipt_map as $receipt_id => $token_hash ) {
					$receipt = $body['data'][ $receipt_id ] ?? null;
					if ( ! is_array( $receipt ) ) {
						++$pending;
						$retry_map[ $receipt_id ] = $token_hash;
						continue;
					}

					if ( 'ok' === (string) ( $receipt['status'] ?? '' ) ) {
						++$handed_off;
						continue;
					}

					++$rejected;
					$details = is_array( $receipt['details'] ?? null ) ? $receipt['details'] : array();
					$code = sanitize_key( (string) ( $details['error'] ?? 'receipt_rejected' ) );
					if ( '' === $error_code ) {
						$error_code = $code;
					}
					if ( in_array( $code, array( 'devicenotregistered', 'invalidexpotoken', 'mismatchedsenderid' ), true ) ) {
						$invalid_hashes[] = $token_hash;
					}
				}

				$invalid_removed = self::delete_tokens_by_hash( $invalid_hashes );
				MM_Push_Diagnostics::record_receipt_result( $status, $handed_off, $rejected, $pending, $invalid_removed, $error_code );
			}
		}

		$attempt = max( 1, absint( $attempt ) );
		if ( ! empty( $retry_map ) && $attempt < 3 ) {
			wp_schedule_single_event( time() + self::RECEIPT_DELAY * $attempt, 'mm_process_push_receipts', array( $retry_map, $attempt + 1 ) );
		}
	}

	/**
	 * Validates receipt IDs and token hashes from a scheduled event.
	 *
	 * @param mixed $receipt_map Scheduled receipt map.
	 * @return array
	 */
	private static function sanitize_receipt_map( $receipt_map ) {
		if ( ! is_array( $receipt_map ) ) {
			return array();
		}
		$valid = array();
		foreach ( $receipt_map as $receipt_id => $token_hash ) {
			if ( is_string( $receipt_id ) && strlen( $receipt_id ) <= 100 && is_string( $token_hash ) && preg_match( '/^[a-f0-9]{64}$/', $token_hash ) ) {
				$valid[ $receipt_id ] = $token_hash;
			}
		}
		return $valid;
	}

	/**
	 * Removes Expo-invalid tokens by hash so the scheduled event never stores tokens.
	 *
	 * @param array $token_hashes SHA-256 token hashes.
	 * @return int Number of removed registrations.
	 */
	private static function delete_tokens_by_hash( array $token_hashes ) {
		global $wpdb;

		$hashes = array_values( array_unique( array_filter( $token_hashes, static function ( $hash ) {
			return is_string( $hash ) && preg_match( '/^[a-f0-9]{64}$/', $hash );
		} ) ) );
		if ( empty( $hashes ) ) {
			return 0;
		}

		$table = $wpdb->prefix . 'mediamack_push_tokens';
		$slots = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );
		$query = $wpdb->prepare( "DELETE FROM {$table} WHERE LOWER(SHA2(token, 256)) IN ({$slots})", $hashes ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return false === $deleted ? 0 : absint( $deleted );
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
		if ( ! is_array( $body ) || ! isset( $body['data'] ) || ! is_array( $body['data'] ) || count( $body['data'] ) !== count( $tokens ) ) {
			return array(
				'accepted'       => 0,
				'rejected'       => count( $tokens ),
				'invalid_removed' => 0,
				'error_code'     => 'expo_invalid_response',
			);
		}

		$accepted = 0;
		$rejected = 0;
		$invalid_removed = 0;
		$error_code = '';
		$receipts = array();
		$tickets_with_receipt_id = 0;
		$tickets_missing_receipt_id = 0;

		/*
		 * Expo reports dead devices with DeviceNotRegistered, and tokens minted
		 * for another Firebase sender with MismatchedSenderId. Both are
		 * permanent for that token, so they must be removed or every future
		 * batch keeps failing.
		 */
		$removable = array( 'InvalidExpoToken', 'DeviceNotRegistered', 'MismatchedSenderId' );

		foreach ( $body['data'] as $index => $result ) {
			if ( ! is_array( $result ) ) {
				++$rejected;
				$error_code = 'expo_invalid_ticket';
				continue;
			}

			$status = (string) ( $result['status'] ?? '' );
			if ( 'ok' === $status ) {
				++$accepted;
				$receipt_id = (string) ( $result['id'] ?? '' );
				$token = $tokens[ $index ] ?? '';
				if ( '' !== $receipt_id && is_string( $token ) && '' !== $token ) {
					$receipts[ $receipt_id ] = hash( 'sha256', $token );
					++$tickets_with_receipt_id;
				} else {
					++$tickets_missing_receipt_id;
					if ( '' === $error_code ) {
						$error_code = 'expo_missing_ticket_id';
					}
				}
				continue;
			}
			if ( 'error' !== $status ) {
				++$rejected;
				if ( '' === $error_code ) {
					$error_code = 'expo_invalid_ticket';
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
			'receipts'        => $receipts,
			'tickets_with_receipt_id' => $tickets_with_receipt_id,
			'tickets_missing_receipt_id' => $tickets_missing_receipt_id,
		);
	}
}
