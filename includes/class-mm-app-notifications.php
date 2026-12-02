<?php
/**
 * Authenticated mobile inbox for Reviews Pro and app-only activity.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_App_Notifications {

	const NS            = 'mediamack/v1';
	const MOBILE_META   = 'mediamack_mobile_notifications';
	const MAX_ITEMS     = 100;

	/**
	 * Registers the mobile inbox routes.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers authenticated inbox routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/app/notifications',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_route' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
			)
		);
		register_rest_route(
			self::NS,
			'/app/notifications/read',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'read_route' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
			)
		);
	}

	/**
	 * Stores an app-only notification for events not already handled by Reviews Pro.
	 *
	 * @param int    $user_id     Recipient.
	 * @param string $event       Event name.
	 * @param int    $object_id   Event object.
	 * @param string $title       Notification title.
	 * @param string $message     Notification message.
	 * @param string $url         App route.
	 * @param string $dedupe_key  Stable event key.
	 * @return bool
	 */
	public static function add( $user_id, $event, $object_id, $title, $message, $url, $dedupe_key ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return false;
		}

		$items = get_user_meta( $user_id, self::MOBILE_META, true );
		$items = is_array( $items ) ? array_values( $items ) : array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && hash_equals( (string) ( $item['dedupeKey'] ?? '' ), (string) $dedupe_key ) ) {
				return true;
			}
		}

		$items[] = array(
			'id'        => wp_generate_password( 20, false, false ),
			'dedupeKey' => sanitize_text_field( (string) $dedupe_key ),
			'event'     => sanitize_key( (string) $event ),
			'objectId'  => absint( $object_id ),
			'title'     => sanitize_text_field( (string) $title ),
			'message'   => sanitize_text_field( (string) $message ),
			'url'       => esc_url_raw( (string) $url ),
			'read'      => false,
			'createdAt' => time(),
		);
		$items = array_slice( $items, -self::MAX_ITEMS );

		if ( ! update_user_meta( $user_id, self::MOBILE_META, $items ) ) {
			if ( class_exists( 'MM_Push_Diagnostics' ) ) {
				MM_Push_Diagnostics::record_event( 'app_inbox_write_failed' );
			}
			error_log( '[Mediamack Mobile] Could not store an app inbox notification.' );
			return false;
		}

		return true;
	}

	/**
	 * Returns a merged, user-scoped Reviews Pro and app notification inbox.
	 *
	 * @param int $user_id Recipient.
	 * @return array
	 */
	public static function items( $user_id ) {
		$user_id = absint( $user_id );
		$items   = array();

		if ( $user_id && class_exists( 'GWR_Notification_Center' ) && method_exists( 'GWR_Notification_Center', 'items' ) ) {
			foreach ( (array) GWR_Notification_Center::items( $user_id ) as $item ) {
				if ( ! is_array( $item ) || empty( $item['id'] ) ) {
					continue;
				}
				$object_type = sanitize_key( (string) ( $item['object_type'] ?? '' ) );
				$object_id   = absint( $item['object_id'] ?? 0 );
				$url         = esc_url_raw( (string) ( $item['url'] ?? '' ) );
				if ( 'review' === $object_type && $object_id ) {
					$url = '/review/' . $object_id;
				} elseif ( 'request' === $object_type ) {
					$url = '/requests';
				}
				$items[] = array(
					'id'        => 'gwr:' . sanitize_text_field( (string) $item['id'] ),
					'title'     => sanitize_text_field( (string) ( $item['heading'] ?? '' ) ),
					'message'   => sanitize_text_field( (string) ( $item['message'] ?? '' ) ),
					'url'       => $url,
					'createdAt' => gmdate( 'c', absint( $item['created_at'] ?? 0 ) ),
					'isUnread'  => empty( $item['read'] ),
					'_sortAt'   => absint( $item['created_at'] ?? 0 ),
				);
			}
		}

		$mobile_items = get_user_meta( $user_id, self::MOBILE_META, true );
		foreach ( is_array( $mobile_items ) ? $mobile_items : array() as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			$created_at = absint( $item['createdAt'] ?? 0 );
			$items[] = array(
				'id'        => 'mobile:' . sanitize_text_field( (string) $item['id'] ),
				'title'     => sanitize_text_field( (string) ( $item['title'] ?? '' ) ),
				'message'   => sanitize_text_field( (string) ( $item['message'] ?? '' ) ),
				'url'       => esc_url_raw( (string) ( $item['url'] ?? '' ) ),
				'createdAt' => gmdate( 'c', $created_at ),
				'isUnread'  => empty( $item['read'] ),
				'_sortAt'   => $created_at,
			);
		}

		usort(
			$items,
			static function ( $left, $right ) {
				return (int) $right['_sortAt'] <=> (int) $left['_sortAt'];
			}
		);
		$items = array_slice( $items, 0, self::MAX_ITEMS );
		foreach ( $items as &$item ) {
			unset( $item['_sortAt'] );
		}
		unset( $item );

		return $items;
	}

	/**
	 * GET /mediamack/v1/app/notifications
	 *
	 * @return WP_REST_Response
	 */
	public static function list_route() {
		$items = self::items( get_current_user_id() );
		$unread = count(
			array_filter(
				$items,
				static function ( $item ) {
					return ! empty( $item['isUnread'] );
				}
			)
		);

		return rest_ensure_response( array( 'items' => $items, 'unreadCount' => $unread ) );
	}

	/**
	 * POST /mediamack/v1/app/notifications/read
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function read_route( $request ) {
		$user_id = absint( get_current_user_id() );
		$all     = rest_sanitize_boolean( $request->get_param( 'all' ) );
		$raw_ids = $request->get_param( 'ids' );
		if ( null !== $raw_ids && ! is_array( $raw_ids ) ) {
			return new WP_Error( 'mm_invalid_notification_ids', __( 'Notification IDs must be provided as a list.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}
		$ids = array();
		foreach ( (array) $raw_ids as $raw_id ) {
			if ( ! is_scalar( $raw_id ) ) {
				return new WP_Error( 'mm_invalid_notification_ids', __( 'A notification could not be identified.', 'mediamack-mobile' ), array( 'status' => 400 ) );
			}
			$id = sanitize_text_field( (string) $raw_id );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}
		$ids = array_values( array_unique( $ids ) );

		if ( ! $all && empty( $ids ) ) {
			return new WP_Error( 'mm_notifications_ids_required', __( 'Select notifications to mark as read.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}

		$gwr_ids   = array();
		$mobile_ids = array();
		foreach ( $ids as $id ) {
			if ( 0 === strpos( $id, 'gwr:' ) ) {
				$gwr_ids[] = substr( $id, 4 );
			} elseif ( 0 === strpos( $id, 'mobile:' ) ) {
				$mobile_ids[] = substr( $id, 7 );
			} else {
				return new WP_Error( 'mm_invalid_notification_id', __( 'A notification could not be identified.', 'mediamack-mobile' ), array( 'status' => 400 ) );
			}
		}

		$gwr_raw = array();
		$mobile_raw = array();
		$gwr_changed = false;
		$mobile_changed = false;
		if ( $all || $gwr_ids ) {
			$meta_key = class_exists( 'GWR_Notification_Center' ) && defined( 'GWR_Notification_Center::META_KEY' )
				? GWR_Notification_Center::META_KEY
				: 'gwr_notifications';
			$gwr_raw = get_user_meta( $user_id, $meta_key, true );
			$gwr_raw = is_array( $gwr_raw ) ? array_values( $gwr_raw ) : array();
			$found = array();
			foreach ( $gwr_raw as $index => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$item_id = sanitize_text_field( (string) ( $item['id'] ?? '' ) );
				if ( $all || in_array( $item_id, $gwr_ids, true ) ) {
					if ( '' !== $item_id ) {
						$found[] = $item_id;
					}
					if ( empty( $item['read'] ) ) {
						$gwr_raw[ $index ]['read'] = true;
						$gwr_changed = true;
					}
				}
			}
			if ( ! $all && array_diff( $gwr_ids, $found ) ) {
				return new WP_Error( 'mm_notification_not_found', __( 'A notification is no longer available.', 'mediamack-mobile' ), array( 'status' => 404 ) );
			}
		}

		if ( $all || $mobile_ids ) {
			$mobile_raw = get_user_meta( $user_id, self::MOBILE_META, true );
			$mobile_raw = is_array( $mobile_raw ) ? array_values( $mobile_raw ) : array();
			$found = array();
			foreach ( $mobile_raw as $index => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$item_id = sanitize_text_field( (string) ( $item['id'] ?? '' ) );
				if ( $all || in_array( $item_id, $mobile_ids, true ) ) {
					if ( '' !== $item_id ) {
						$found[] = $item_id;
					}
					if ( empty( $item['read'] ) ) {
						$mobile_raw[ $index ]['read'] = true;
						$mobile_changed = true;
					}
				}
			}
			if ( ! $all && array_diff( $mobile_ids, $found ) ) {
				return new WP_Error( 'mm_notification_not_found', __( 'A notification is no longer available.', 'mediamack-mobile' ), array( 'status' => 404 ) );
			}
		}

		if ( $gwr_changed ) {
			$meta_key = class_exists( 'GWR_Notification_Center' ) && defined( 'GWR_Notification_Center::META_KEY' )
				? GWR_Notification_Center::META_KEY
				: 'gwr_notifications';
			if ( ! update_user_meta( $user_id, $meta_key, $gwr_raw ) ) {
				return new WP_Error( 'mm_notifications_update_failed', __( 'Notifications could not be marked as read.', 'mediamack-mobile' ), array( 'status' => 500 ) );
			}
		}
		if ( $mobile_changed && ! update_user_meta( $user_id, self::MOBILE_META, $mobile_raw ) ) {
				return new WP_Error( 'mm_notifications_update_failed', __( 'Notifications could not be marked as read.', 'mediamack-mobile' ), array( 'status' => 500 ) );
		}

		$items = self::items( $user_id );
		$unread = count(
			array_filter(
				$items,
				static function ( $item ) {
					return ! empty( $item['isUnread'] );
				}
			)
		);

		return rest_ensure_response( array( 'marked' => count( $ids ), 'unreadCount' => $unread ) );
	}
}
