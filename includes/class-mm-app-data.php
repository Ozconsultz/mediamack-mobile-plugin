<?php
/**
 * App-facing read adapters for existing review data.
 *
 * This class never writes to Reviews Pro tables and never edits that plugin.
 * It only uses its public static API when the plugin is available.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_App_Data {

	const NS = 'mediamack/v1';

	/**
	 * Registers REST routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the full-review endpoint.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/app/reviews/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'review_detail' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Returns a full review with criteria, media and aggregate rating.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function review_detail( $request ) {
		if ( ! class_exists( 'GWR_Repository' ) ) {
			return new WP_Error( 'mm_reviews_unavailable', __( 'The advanced reviews plugin is not active.', 'mediamack-mobile' ), array( 'status' => 503 ) );
		}

		$id  = absint( $request['id'] );
		$row = GWR_Repository::get( $id );
		if ( ! $row ) {
			return new WP_Error( 'mm_review_not_found', __( 'Review not found.', 'mediamack-mobile' ), array( 'status' => 404 ) );
		}

		$status = (string) ( $row->status ?? '' );
		$user_id = (int) ( $row->user_id ?? 0 );
		if ( 'approved' !== $status && $user_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mm_review_not_found', __( 'Review not found.', 'mediamack-mobile' ), array( 'status' => 404 ) );
		}

		$review = GWR_Repository::hydrate( $row );
		if ( is_object( $review ) ) {
			$review = (array) $review;
		}
		if ( ! is_array( $review ) ) {
			return new WP_Error( 'mm_review_invalid', __( 'The review could not be loaded.', 'mediamack-mobile' ), array( 'status' => 500 ) );
		}

		$criteria = GWR_Repository::get_criteria( $id );
		$review['criteria'] = is_array( $criteria ) ? $criteria : array();

		$author = get_userdata( $user_id );
		$review['author_name']   = $author ? (string) $author->display_name : (string) ( $row->author_name ?? 'Community member' );
		$review['author_avatar'] = get_avatar_url( $user_id, array( 'size' => 96 ) );

		$media = array();
		if ( ! empty( $review['media_ids'] ) && is_array( $review['media_ids'] ) ) {
			foreach ( $review['media_ids'] as $media_id ) {
				$url = wp_get_attachment_url( absint( $media_id ) );
				if ( $url ) {
					$media[] = array( 'id' => absint( $media_id ), 'url' => esc_url_raw( $url ) );
				}
			}
		}
		$review['media'] = $media;

		$aggregate = GWR_Repository::get_aggregate(
			absint( $row->target_post_id ?? 0 ),
			(string) ( $row->entity_type ?? 'post' )
		);

		return rest_ensure_response(
			array(
				'review'    => $review,
				'aggregate' => is_array( $aggregate ) ? $aggregate : array(),
			)
		);
	}
}
