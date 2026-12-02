<?php
/**
 * App parity adapters for editorial, trust and community data.
 *
 * Every third-party call is guarded. This class only reads through public
 * helpers or public class APIs; it never writes to another plugin's or theme's
 * tables, and it never reads private user meta directly.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_App_Parity {

	/** Short cache for public, target-scoped data. */
	const CACHE_TTL = 300;

	/** Maximum number of feed items that receive uncached heavy enrichment. */
	const FEED_ENRICH_LIMIT = 20;

	/** Default review criterion scale. */
	const REVIEW_MAX = 5;

	/**
	 * Registers the parity REST routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		$ns = class_exists( 'MM_App_Data' ) ? MM_App_Data::NS : 'mediamack/v1';

		register_rest_route(
			$ns,
			'/app/review-form',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'review_form_route' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
				'args'                => array(
					'target_post_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'entity_type'    => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/viewer-state',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'viewer_state_route' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
				'args'                => array(
					'target_post_id' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'review_id'      => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/follow',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'follow_route' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
				'args'                => array(
					'targetType' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'targetId'   => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'unfollow'   => array(
						'required'          => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/reports',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_report_route' ),
					'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
					'args'                => array(
						'targetType' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_key',
						),
						'targetId'   => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'reason'     => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_key',
						),
						'detail'     => array(
							'required'          => false,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'reports_route' ),
					'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/request-transparency',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'request_transparency_route' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'limit' => array(
						'required'          => false,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => 50,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/request-review',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'request_review_route' ),
				'permission_callback' => array( 'MM_Auth', 'is_authenticated' ),
				'args'                => array(
					'schema'        => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'title'         => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'note'          => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'reference_url' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'email'         => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_email',
					),
					'fields'        => array(
						'required' => false,
						'type'     => 'object',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/review-request-fields',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'review_request_fields_route' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'schema' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/community-leaders',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'community_leaders_route' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'limit' => array(
						'required'          => false,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => 12,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/app/community-activity',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'community_activity_route' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'limit' => array(
						'required'          => false,
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => 20,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Adds all parity fields to a review detail response.
	 *
	 * @param int    $target_id   Reviewed target ID.
	 * @param string $entity_type Entity type.
	 * @param int    $review_id   Community review ID, when applicable.
	 * @param int    $author_id   Review author ID.
	 * @return array
	 */
	public static function review_extras( $target_id, $entity_type, $review_id = 0, $author_id = 0 ) {
		$target_id  = absint( $target_id );
		$entity     = self::resolve_entity_type( $target_id, $entity_type );
		$review_id  = absint( $review_id );
		$author_id  = absint( $author_id );
		$bundle     = self::target_bundle( $target_id, $entity, $author_id );

		return array(
			'editorial'          => $bundle['editorial'],
			'atAGlance'          => $bundle['atAGlance'],
			'faq'                => $bundle['faq'],
			'community'          => $bundle['community'],
			'authorVerification' => $bundle['authorVerification'],
			'requestedBy'        => $bundle['requestedBy'],
			'viewerState'        => self::viewer_state( $target_id, $review_id ),
			'reviewForm'         => self::review_form( $target_id, $entity ),
		);
	}

	/**
	 * Returns compact feed fields.
	 *
	 * @param int    $target_id   Reviewed target ID.
	 * @param string $entity_type Entity type.
	 * @param int    $review_id   Community review ID, when applicable.
	 * @param int    $author_id   Review author ID.
	 * @param bool   $enabled     Whether to run the full helper set for this row.
	 * @return array
	 */
	public static function feed_extras( $target_id, $entity_type, $review_id = 0, $author_id = 0, $enabled = true ) {
		$target_id = absint( $target_id );
		$review_id = absint( $review_id );
		$author_id = absint( $author_id );

		if ( ! $enabled || ! $target_id ) {
			return self::empty_feed_extras();
		}

		$entity = self::resolve_entity_type( $target_id, $entity_type );
		$bundle = self::target_bundle( $target_id, $entity, $author_id );

		return array(
			'editorialScore'      => (float) $bundle['editorial']['score'],
			'editorialSummary'    => (string) $bundle['editorial']['summary'],
			'editorialBreakdown'  => $bundle['editorial']['breakdown'],
			'atAGlance'           => $bundle['atAGlance'],
			'communityScore'      => $bundle['community'],
			'authorVerification'  => $bundle['authorVerification'],
			'requestedBy'         => $bundle['requestedBy'],
			'viewerState'         => self::viewer_state( $target_id, $review_id ),
		);
	}

	/**
	 * Returns the review form shape for a target.
	 *
	 * @param int    $target_id   Target post ID.
	 * @param string $entity_type Entity type.
	 * @return array
	 */
	public static function review_form( $target_id, $entity_type = 'post' ) {
		$target_id = absint( $target_id );
		$entity    = self::resolve_entity_type( $target_id, $entity_type );

		return array(
			'criteria' => self::criteria_for( $target_id, $entity ),
			'fields'   => array(
				'title'    => '',
				'body'     => '',
				'pros'     => array(),
				'cons'     => array(),
				'location' => '',
				'proofUrl' => '',
				'media'    => array(),
				'coords'   => array(
					'latitude'  => null,
					'longitude' => null,
				),
			),
		);
	}

	/**
	 * Returns the current viewer's follow/report state.
	 *
	 * @param int $target_id Target post ID.
	 * @param int $review_id Community review ID.
	 * @return array
	 */
	public static function viewer_state( $target_id = 0, $review_id = 0 ) {
		$state    = self::viewer_defaults();
		$target_id = absint( $target_id );
		$review_id = absint( $review_id );
		$user_id   = function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0;

		if ( ! $user_id ) {
			return $state;
		}

		$follow_types = self::call_func( 'mediamack_community_follow_types' );
		$types        = is_array( $follow_types ) ? array_keys( $follow_types ) : array( 'item', 'topic', 'member' );

		if ( $target_id && in_array( 'item', $types, true ) ) {
			$state['canFollow'] = function_exists( 'mediamack_community_follow_target_exists' )
				? (bool) self::call_func( 'mediamack_community_follow_target_exists', array( 'item', $target_id ) )
				: false;
			$state['following'] = function_exists( 'mediamack_community_is_following' )
				? (bool) self::call_func( 'mediamack_community_is_following', array( $user_id, 'item', $target_id ) )
				: false;
		}

		$report_type = '';
		$report_id   = 0;
		if ( $target_id ) {
			$report_type = 'post';
			$report_id   = $target_id;
		} elseif ( $review_id ) {
			$report_type = 'review';
			$report_id   = $review_id;
		}

		if ( $report_type && $report_id && function_exists( 'mediamack_community_report_target_exists' ) ) {
			$state['canReport'] = (bool) self::call_func( 'mediamack_community_report_target_exists', array( $report_type, $report_id ) );
		}

		if ( $report_type && $report_id && function_exists( 'mediamack_community_read_user_array' ) ) {
			$reports = self::call_func( 'mediamack_community_read_user_array', array( $user_id, 'reports' ) );
			foreach ( (array) $reports as $report ) {
				if ( ! is_array( $report ) ) {
					continue;
				}
				if ( sanitize_key( (string) ( $report['target_type'] ?? '' ) ) !== $report_type ) {
					continue;
				}
				if ( absint( $report['target_id'] ?? 0 ) !== $report_id ) {
					continue;
				}
				if ( ! in_array( (string) ( $report['status'] ?? '' ), array( 'submitted', 'under_review', 'appeal_pending' ), true ) ) {
					continue;
				}
				++$state['reports'];
			}
		}

		$state['hasReported'] = $state['reports'] > 0;
		return $state;
	}

	/**
	 * GET /mediamack/v1/app/review-form
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function review_form_route( $request ) {
		$target_id = absint( $request->get_param( 'target_post_id' ) );
		if ( ! $target_id ) {
			return new WP_Error( 'mm_invalid_target', __( 'A target post is required.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}

		$entity = sanitize_key( (string) $request->get_param( 'entity_type' ) );
		return rest_ensure_response( self::review_form( $target_id, $entity ) );
	}

	/**
	 * GET /mediamack/v1/app/viewer-state
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function viewer_state_route( $request ) {
		$state = self::viewer_state(
			absint( $request->get_param( 'target_post_id' ) ),
			absint( $request->get_param( 'review_id' ) )
		);
		$state['reasons'] = self::report_reasons();

		return rest_ensure_response( $state );
	}

	/**
	 * POST /mediamack/v1/app/follow
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function follow_route( $request ) {
		$required = array( 'mediamack_community_toggle_follow', 'mediamack_community_is_following', 'mediamack_community_follow_types', 'mediamack_community_follow_target_exists' );
		foreach ( $required as $helper ) {
			if ( ! function_exists( $helper ) ) {
				return self::unavailable( 'follow' );
			}
		}

		$type = sanitize_key( (string) $request->get_param( 'targetType' ) );
		$types = self::call_func( 'mediamack_community_follow_types' );
		$types = is_array( $types ) ? $types : array();
		if ( ! isset( $types[ $type ] ) ) {
			return new WP_Error( 'mm_invalid_follow_type', __( 'That follow type is not supported.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}

		$raw_id = $request->get_param( 'targetId' );
		$raw_id = is_scalar( $raw_id ) ? (string) $raw_id : '';
		$id     = 'topic' === $type ? sanitize_key( $raw_id ) : absint( $raw_id );
		if ( '' === (string) $id || ( 'topic' !== $type && ! $id ) ) {
			return new WP_Error( 'mm_invalid_follow_target', __( 'Enter a valid target.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}
		if ( ! self::call_func( 'mediamack_community_follow_target_exists', array( $type, $id ) ) ) {
			return new WP_Error( 'mm_invalid_follow_target', __( 'That item cannot be followed.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}

		$user_id   = function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0;
		$unfollow  = (bool) $request->get_param( 'unfollow' );
		$following = (bool) self::call_func( 'mediamack_community_is_following', array( $user_id, $type, $id ) );

		if ( $following === ! $unfollow ) {
			return rest_ensure_response(
				array(
					'following' => $following,
					'message'   => $following
						? __( 'Following.', 'mediamack-mobile' )
						: __( 'Not following.', 'mediamack-mobile' ),
				)
			);
		}

		$result = self::call_func( 'mediamack_community_toggle_follow', array( $user_id, $type, $id ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result = is_array( $result ) ? $result : array();
		if ( 'member' === $type && ! empty( $result['following'] ) && class_exists( 'MM_Push' ) ) {
			MM_Push::notify_member_followed( absint( $id ), $user_id );
		}

		return rest_ensure_response(
			array(
				'following' => (bool) ( $result['following'] ?? false ),
				'message'   => self::text( $result['message'] ?? '' ),
			)
		);
	}

	/**
	 * POST /mediamack/v1/app/reports
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function create_report_route( $request ) {
		$required = array( 'mediamack_community_create_report', 'mediamack_community_report_reasons', 'mediamack_community_report_target_exists' );
		foreach ( $required as $helper ) {
			if ( ! function_exists( $helper ) ) {
				return self::unavailable( 'reports' );
			}
		}

		$type   = sanitize_key( (string) $request->get_param( 'targetType' ) );
		$id     = absint( $request->get_param( 'targetId' ) );
		$reason = sanitize_key( (string) $request->get_param( 'reason' ) );
		$detail = (string) $request->get_param( 'detail' );
		$reasons = self::report_reasons();

		if ( ! in_array( $type, array( 'post', 'review', 'request' ), true ) || ! $id || ! isset( $reasons[ $reason ] ) ) {
			return new WP_Error( 'mm_invalid_report', __( 'Check the report details and try again.', 'mediamack-mobile' ), array( 'status' => 400 ) );
		}

		$report = self::call_func(
			'mediamack_community_create_report',
			array(
				function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0,
				$type,
				$id,
				$reason,
				$detail,
			)
		);
		if ( is_wp_error( $report ) ) {
			return $report;
		}

		return rest_ensure_response( array_merge( (array) $report, array( 'reasons' => $reasons ) ) );
	}

	/**
	 * GET /mediamack/v1/app/reports
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function reports_route() {
		if ( ! function_exists( 'mediamack_community_read_user_array' ) || ! function_exists( 'mediamack_community_report_reasons' ) ) {
			return self::unavailable( 'reports' );
		}

		$user_id = function_exists( 'get_current_user_id' ) ? absint( get_current_user_id() ) : 0;
		$reports = $user_id ? self::call_func( 'mediamack_community_read_user_array', array( $user_id, 'reports' ) ) : array();

		return rest_ensure_response(
			array(
				'reports' => array_values( is_array( $reports ) ? $reports : array() ),
				'reasons' => self::report_reasons(),
			)
		);
	}

	/**
	 * GET /mediamack/v1/app/request-transparency
	 *
	 * Mirrors the theme's public transparency shape and adds `requestedBy`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function request_transparency_route( $request ) {
		$data = array(
			'open'      => 0,
			'fulfilled' => 0,
			'approved'  => 0,
			'items'     => array(),
		);

		if ( ! class_exists( 'GWR_Review_Requests' ) ) {
			return rest_ensure_response( $data );
		}

		$can_read = method_exists( 'GWR_Review_Requests', 'count_requests' ) && method_exists( 'GWR_Review_Requests', 'get_requests' );
		if ( ! $can_read ) {
			return rest_ensure_response( $data );
		}

		$data['open']      = absint( self::call_class_method( 'GWR_Review_Requests', 'count_requests', array( array( 'status' => 'open' ) ) ) );
		$data['fulfilled'] = absint( self::call_class_method( 'GWR_Review_Requests', 'count_requests', array( array( 'status' => 'fulfilled' ) ) ) );
		$data['approved']  = absint( self::call_class_method( 'GWR_Review_Requests', 'count_requests', array( array( 'status' => 'approved' ) ) ) );

		$limit = absint( $request->get_param( 'limit' ) );
		$limit = $limit > 0 ? max( 1, min( 50, $limit ) ) : 10;
		$rows  = self::call_class_method(
			'GWR_Review_Requests',
			'get_requests',
			array(
				array(
					'status'   => 'approved',
					'per_page' => $limit,
					'orderby'  => 'updated_at',
					'order'    => 'DESC',
				),
			)
		);

		foreach ( (array) $rows as $row ) {
			if ( ! is_object( $row ) && ! is_array( $row ) ) {
				continue;
			}
			$row    = (array) $row;
			$linked = absint( $row['fulfilled_review_id'] ?? 0 ) ?: absint( $row['post_id'] ?? 0 );
			$done   = $linked && function_exists( 'get_post_status' ) && 'publish' === get_post_status( $linked );
			$url    = $done && function_exists( 'get_permalink' ) ? (string) get_permalink( $linked ) : '';

			$data['items'][] = array(
				'id'            => absint( $row['id'] ?? 0 ),
				'title'         => self::text( $row['title'] ?? '' ),
				// Schema keys are case-sensitive; never lowercase or sanitize_key().
				'schema'        => self::text( $row['schema_key'] ?? '' ),
				'note'          => self::text( $row['note'] ?? '' ),
				'created_at'    => (string) ( $row['created_at'] ?? '' ),
				'updated_at'    => (string) ( $row['updated_at'] ?? '' ),
				'status'        => $done ? 'fulfilled' : 'open',
				'votes'         => absint( $row['upvotes'] ?? 0 ),
				'review_url'    => esc_url_raw( $url ),
				'requestedBy'   => self::requested_by_from_row( $row ),
			);
		}

		return rest_ensure_response( $data );
	}

	/**
	 * POST /mediamack/v1/app/request-review
	 *
	 * Creates a pending request through Reviews Pro's public submit API. No
	 * moderator capabilities are granted to the app user and no third-party
	 * table is written directly by this plugin.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function request_review_route( $request ) {
		if (
			! class_exists( 'GWR_Review_Requests' )
			|| ! method_exists( 'GWR_Review_Requests', 'submit' )
			|| ! method_exists( 'GWR_Review_Requests', 'ready' )
			|| ! self::call_class_method( 'GWR_Review_Requests', 'ready' )
		) {
			return self::unavailable( 'request reviews' );
		}

		$fields = $request->get_param( 'fields' );
		$fields = is_array( $fields ) ? $fields : array();

		$payload = array(
			'schema'        => (string) $request->get_param( 'schema' ),
			'title'         => (string) $request->get_param( 'title' ),
			'note'          => (string) $request->get_param( 'note' ),
			'reference_url' => (string) $request->get_param( 'reference_url' ),
			'email'         => (string) $request->get_param( 'email' ),
			'fields'        => $fields,
		);

		$result = self::call_class_method( 'GWR_Review_Requests', 'submit', array( $payload, true ) );
		if ( is_wp_error( $result ) ) {
			return self::error_response( $result );
		}
		$result = is_array( $result ) ? $result : array();

		return rest_ensure_response(
			array(
				'id'      => absint( $result['id'] ?? 0 ),
				'message' => self::text( $result['message'] ?? '' ),
				'status'  => 'pending',
			)
		);
	}

	/**
	 * GET /mediamack/v1/app/review-request-fields?schema=...
	 *
	 * Returns the selected schema's own item-detail fields. Field names are
	 * emitted exactly as Reviews Pro defines them (for example `byArtist`);
	 * schema keys are never lowercased or passed through sanitize_key().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function review_request_fields_route( $request ) {
		$raw_schema = $request->get_param( 'schema' );
		$schema     = class_exists( 'MM_Config' ) && method_exists( 'MM_Config', 'sanitize_schema_key' )
			? MM_Config::sanitize_schema_key( $raw_schema )
			: sanitize_text_field( is_scalar( $raw_schema ) ? (string) $raw_schema : '' );

		if ( '' === $schema ) {
			return self::unavailable( 'review request fields' );
		}

		$definitions = self::call_class_method( 'GWR_Review_Requests', 'schema_fields', array( $schema ) );
		if ( ! is_array( $definitions ) ) {
			return self::unavailable( 'review request fields' );
		}

		$fields = array();
		foreach ( $definitions as $definition ) {
			if ( ! is_array( $definition ) || ! empty( $definition['omit'] ) ) {
				continue;
			}

			$name = (string) ( $definition['name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}

			$type    = (string) ( $definition['type'] ?? 'text' );
			$options = array();
			if ( isset( $definition['options'] ) && is_array( $definition['options'] ) ) {
				foreach ( $definition['options'] as $value => $label ) {
					$options[] = array(
						'value' => (string) $value,
						'label' => self::text( $label ),
					);
				}
			}
			if ( 'switch' === $type && array() === $options ) {
				$options = array(
					array( 'value' => '', 'label' => __( 'Not specified', 'mediamack-mobile' ) ),
					array( 'value' => '1', 'label' => self::text( $definition['on_label'] ?? __( 'Yes', 'mediamack-mobile' ) ) ),
					array( 'value' => '0', 'label' => self::text( $definition['off_label'] ?? __( 'No', 'mediamack-mobile' ) ) ),
				);
			}

			$fields[] = array(
				'name'       => $name,
				'label'      => self::text( $definition['label'] ?? $name ),
				'type'       => $type,
				'multiline'  => in_array( $type, array( 'textarea', 'description' ), true ) || ! empty( $definition['multiline'] ),
				'required'   => ! empty( $definition['required'] ),
				'options'    => $options,
			);
		}

		return rest_ensure_response(
			array(
				'schema' => $schema,
				'fields' => array_slice( $fields, 0, 40 ),
				'count'  => count( $fields ),
			)
		);
	}

	/**
	 * GET /mediamack/v1/app/community-leaders
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function community_leaders_route( $request ) {
		$limit = absint( $request->get_param( 'limit' ) );
		$limit = $limit > 0 ? max( 1, min( 12, $limit ) ) : 5;

		return rest_ensure_response( self::community_leaders( $limit ) );
	}

	/**
	 * GET /mediamack/v1/app/community-activity
	 *
	 * Mirrors the public homepage activity feed (reviews, requests, new members
	 * and comments) using Reviews Pro's public community hub API. No email or
	 * private profile field is read or returned.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function community_activity_route( $request ) {
		$limit = absint( $request->get_param( 'limit' ) );
		$limit = $limit > 0 ? max( 1, min( 20, $limit ) ) : 7;

		$data = array(
			'available' => false,
			'items'     => array(),
		);

		if ( ! class_exists( 'GWR_Community_Hub' ) || ! method_exists( 'GWR_Community_Hub', 'activity' ) ) {
			return rest_ensure_response( $data );
		}

		$rows = self::call_class_method(
			'GWR_Community_Hub',
			'activity',
			array(
				array(
					'per_page' => $limit,
				),
			)
		);
		if ( ! is_array( $rows ) ) {
			return rest_ensure_response( $data );
		}

		$data['available'] = true;
		$seen              = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$type = sanitize_key( (string) ( $row['type'] ?? 'comment' ) );
			if ( ! in_array( $type, array( 'review', 'request', 'registration', 'comment' ), true ) ) {
				$type = 'comment';
			}

			$actor_name = self::text( $row['actor_name'] ?? '' );
			$title      = self::text( $row['title'] ?? '' );
			$action     = self::text( $row['action'] ?? '' );
			if ( '' === $actor_name || '' === $action ) {
				continue;
			}

			$url       = esc_url_raw( (string) ( $row['url'] ?? '' ) );
			$actor_url = esc_url_raw( (string) ( $row['actor_url'] ?? '' ) );
			$timestamp = absint( $row['timestamp'] ?? 0 );
			$key       = $type . '|' . absint( $row['actor_id'] ?? 0 ) . '|' . $title . '|' . $timestamp;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$data['items'][] = array(
				'id'         => md5( $key ),
				'type'       => $type,
				'actor'      => array(
					'id'   => absint( $row['actor_id'] ?? 0 ),
					'name' => $actor_name,
					'url'  => $actor_url,
				),
				'action'     => $action,
				'title'      => $title,
				'url'        => $url,
				'cta'        => self::text( $row['cta'] ?? '' ),
				'created_at' => $timestamp ? gmdate( 'c', $timestamp ) : '',
				'timestamp'  => $timestamp,
			);
		}

		return rest_ensure_response( $data );
	}

	/**
	 * Builds the cached target-scoped bundle.
	 *
	 * @param int    $target_id  Target ID.
	 * @param string $entity     Entity type.
	 * @param int    $author_id  Review author ID.
	 * @return array
	 */
	private static function target_bundle( $target_id, $entity, $author_id ) {
		$version = defined( 'MEDIAMACK_MOBILE_VERSION' ) ? MEDIAMACK_MOBILE_VERSION : '0';
		$key     = 'mm_app_parity_' . md5( $target_id . '|' . $entity . '|' . $author_id . '|' . $version );
		$cached  = function_exists( 'get_transient' ) ? get_transient( $key ) : false;
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$bundle = array(
			'editorial'          => self::editorial( $target_id ),
			'atAGlance'          => self::item_details( $target_id ),
			'faq'                => self::faq( $target_id ),
			'community'          => self::community_score( $target_id, $entity ),
			'authorVerification' => self::author_verification( $author_id ),
			'requestedBy'        => self::requested_by( $target_id ),
		);

		if ( function_exists( 'set_transient' ) ) {
			set_transient( $key, $bundle, self::CACHE_TTL );
		}

		return $bundle;
	}

	/**
	 * Editorial score, summary, breakdown, notes and links.
	 *
	 * @param int $post_id Target post ID.
	 * @return array
	 */
	private static function editorial( $post_id ) {
		$score_raw = self::call_func( 'gwrp_get_editorial_score', array( $post_id ) );
		$score     = is_array( $score_raw ) ? $score_raw : array();
		$summary   = self::text( self::call_func( 'gwrp_get_editorial_summary', array( $post_id ) ) );
		$notes     = self::call_func( 'gwrp_get_pros_cons', array( $post_id ) );
		$notes     = is_array( $notes ) ? $notes : array();
		$labels    = self::call_func( 'gwrp_get_review_notes_labels', array( $post_id ) );
		$labels    = is_array( $labels ) ? $labels : array();
		$links     = self::call_func( 'gwrp_get_review_links', array( $post_id ) );

		return array(
			'score'      => (float) ( $score['score'] ?? 0 ),
			'max'        => (float) ( $score['max'] ?? self::REVIEW_MAX ),
			'type'       => self::text( $score['type'] ?? '' ),
			'ratingType' => self::text( $score['rating_type'] ?? '' ),
			'hasReview'  => (bool) ( $score['has_review'] ?? false ),
			'summary'    => $summary,
			'verdict'    => $summary,
			'breakdown'  => self::breakdown( self::call_func( 'gwrp_get_editorial_criteria', array( $post_id ) ) ),
			'prosCons'   => array(
				'pros'   => self::string_list( $notes['pros'] ?? array() ),
				'cons'   => self::string_list( $notes['cons'] ?? array() ),
				'labels' => array(
					'pros' => self::text( $labels['pros'] ?? __( 'Pros', 'mediamack-mobile' ) ),
					'cons' => self::text( $labels['cons'] ?? __( 'Cons', 'mediamack-mobile' ) ),
				),
			),
			'links'      => self::review_links( $links ),
		);
	}

	/**
	 * Normalized editorial criteria rows.
	 *
	 * @param mixed $rows Raw criteria.
	 * @return array
	 */
	private static function breakdown( $rows ) {
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = self::text( $row['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$out[] = array(
				'label' => $label,
				'value' => (float) ( $row['value'] ?? 0 ),
				'max'   => (float) ( $row['max'] ?? self::REVIEW_MAX ),
			);
		}
		return $out;
	}

	/**
	 * Normalized review links.
	 *
	 * @param mixed $links Raw links.
	 * @return array
	 */
	private static function review_links( $links ) {
		$out = array();
		foreach ( (array) $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}
			$text = self::text( $link['text'] ?? '' );
			$url  = esc_url_raw( (string) ( $link['url'] ?? '' ), array( 'http', 'https' ) );
			if ( '' === $text || '' === $url ) {
				continue;
			}
			$out[] = array(
				'text'     => $text,
				'url'      => $url,
				'nofollow' => (bool) ( $link['nofollow'] ?? false ),
			);
		}
		return $out;
	}

	/**
	 * At-a-Glance detail rows.
	 *
	 * @param int $post_id Target post ID.
	 * @return array
	 */
	private static function item_details( $post_id ) {
		$rows = self::call_func( 'gwrp_get_item_details', array( $post_id ) );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out[] = array(
				'name'   => self::text( $row['name'] ?? '' ),
				'label'  => self::text( $row['label'] ?? ( $row['name'] ?? '' ) ),
				'type'   => self::text( $row['type'] ?? 'text' ),
				'value'  => self::text( $row['value'] ?? '' ),
				'source' => self::text( $row['source'] ?? '' ),
				'jsonld' => (bool) ( $row['jsonld'] ?? false ),
			);
		}
		return $out;
	}

	/**
	 * Normalized FAQ items with line breaks preserved.
	 *
	 * @param int $post_id Target post ID.
	 * @return array
	 */
	private static function faq( $post_id ) {
		$items = self::raw_faq_items( $post_id );
		if ( empty( $items ) && class_exists( 'GWR_Renderer' ) && method_exists( 'GWR_Renderer', 'faq' ) ) {
			$html  = self::call_class_method( 'GWR_Renderer', 'faq', array( $post_id ) );
			$items = is_string( $html ) ? self::faq_from_html( $html ) : array();
		}

		$out = array();
		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$question = self::faq_text( $item['question'] ?? ( $item['q'] ?? '' ) );
			$answer   = self::faq_text( $item['answer'] ?? ( $item['a'] ?? '' ) );
			if ( '' === $question || '' === $answer ) {
				continue;
			}
			$out[] = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}
		return $out;
	}

	/**
	 * Reads FAQ rows through the plugin's own meta key and filter.
	 *
	 * @param int $post_id Target post ID.
	 * @return array
	 */
	private static function raw_faq_items( $post_id ) {
		$key = '_gwr_faq_items';
		if ( class_exists( 'GWR_Authoring' ) && defined( 'GWR_Authoring::FAQ_KEY' ) ) {
			$key = (string) constant( 'GWR_Authoring::FAQ_KEY' );
		}

		$raw = function_exists( 'get_post_meta' ) ? get_post_meta( absint( $post_id ), $key, true ) : array();
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		$raw = is_array( $raw ) ? $raw : array();

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'gwr_faq_items', $raw, absint( $post_id ) );
			$raw      = is_array( $filtered ) ? $filtered : $raw;
		}

		return $raw;
	}

	/**
	 * Extracts question/answer pairs from the canonical FAQ markup.
	 *
	 * @param string $html Rendered FAQ HTML.
	 * @return array
	 */
	private static function faq_from_html( $html ) {
		if ( ! preg_match_all( '/<dt[^>]*>(.*?)<\/dt>\s*<dd[^>]*>(.*?)<\/dd>/is', (string) $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		$items = array();
		foreach ( $matches as $match ) {
			$items[] = array(
				'question' => $match[1],
				'answer'   => $match[2],
			);
		}
		return $items;
	}

	/**
	 * Community rating shape.
	 *
	 * @param int    $target_id Target ID.
	 * @param string $entity    Entity type.
	 * @return array
	 */
	private static function community_score( $target_id, $entity ) {
		$raw = self::call_func( 'gwrp_get_community_score', array( $target_id, $entity ) );
		$raw = is_array( $raw ) ? $raw : array();
		$count = absint( $raw['count'] ?? 0 );

		return array(
			'score' => (float) ( $raw['score'] ?? 0 ),
			'max'   => (float) ( $raw['max'] ?? self::REVIEW_MAX ),
			'count' => $count,
			'votes' => absint( $raw['votes'] ?? $count ),
		);
	}

	/**
	 * Privacy-safe verification provenance for a review author.
	 *
	 * @param int $user_id Author user ID.
	 * @return array
	 */
	private static function author_verification( $user_id ) {
		$user_id = absint( $user_id );
		$raw     = self::call_func( 'gwrp_verification_methods', array( $user_id ) );
		$raw     = is_array( $raw ) ? $raw : array();
		$methods = array();

		foreach ( $raw as $key => $method ) {
			$method = is_array( $method ) ? $method : array();
			$at     = absint( $method['at'] ?? 0 );
			$key    = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			$methods[] = array(
				'key'    => $key,
				'label'  => self::text( $method['label'] ?? $key ),
				'at'     => $at,
				'status' => $at ? 'active' : 'legacy',
			);
		}

		$provenance = self::call_func( 'mediamack_community_verification_provenance', array( $user_id ) );
		if ( ! is_array( $provenance ) ) {
			$provenance = array();
			foreach ( $methods as $method ) {
				$provenance[] = array(
					'key'    => $method['key'],
					'method' => $method['label'],
					'at'     => $method['at'],
					'status' => $method['status'],
				);
			}
		}

		$clean = array();
		foreach ( $provenance as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean[] = array(
				'key'    => sanitize_key( (string) ( $row['key'] ?? '' ) ),
				'method' => self::text( $row['method'] ?? ( $row['label'] ?? '' ) ),
				'at'     => absint( $row['at'] ?? 0 ),
				'status' => self::text( $row['status'] ?? '' ),
			);
		}

		return array(
			'verified'   => (bool) self::call_func( 'gwrp_is_verified', array( $user_id ) ),
			'methods'    => $methods,
			'provenance' => $clean,
		);
	}

	/**
	 * Request attribution for a reviewed target.
	 *
	 * @param int $target_id Target post ID.
	 * @return array
	 */
	private static function requested_by( $target_id ) {
		if ( ! $target_id || ! class_exists( 'GWR_Review_Requests' ) || ! method_exists( 'GWR_Review_Requests', 'for_post' ) ) {
			return array();
		}

		$row = self::call_class_method( 'GWR_Review_Requests', 'for_post', array( $target_id ) );
		if ( ! is_object( $row ) && ! is_array( $row ) ) {
			return array();
		}

		return self::requested_by_from_row( $row );
	}

	/**
	 * Maps a request row to the public attribution shape.
	 *
	 * @param object|array $row Request row.
	 * @return array
	 */
	private static function requested_by_from_row( $row ) {
		$row = is_object( $row ) ? $row : (object) ( is_array( $row ) ? $row : array() );
		$id  = absint( $row->id ?? 0 );

		$author  = self::call_func( 'gwrp_get_request_author', array( $row ) );
		$author  = is_array( $author ) ? $author : array();
		$user_id = absint( $author['user_id'] ?? ( $row->user_id ?? 0 ) );
		$name    = self::text( $author['name'] ?? '' );
		if ( '' === $name ) {
			$name = $user_id && function_exists( 'get_the_author_meta' )
				? self::text( get_the_author_meta( 'display_name', $user_id ) )
				: __( 'Guest', 'mediamack-mobile' );
		}

		return array(
			'id'        => $id,
			'title'     => self::text( $row->title ?? '' ),
			'status'    => sanitize_key( (string) ( $row->status ?? '' ) ),
			'votes'     => absint( $row->upvotes ?? 0 ),
			'createdAt' => (string) ( $row->created_at ?? '' ),
			'updatedAt' => (string) ( $row->updated_at ?? '' ),
			'reviewUrl' => esc_url_raw( self::request_review_url( $row ) ),
			'name'      => $name,
			'url'       => esc_url_raw( (string) ( $author['url'] ?? '' ) ),
			'userId'    => $user_id,
			'guest'     => (bool) ( $author['guest'] ?? ! $user_id ),
		);
	}

	/**
	 * Resolves the public URL that fulfills a request.
	 *
	 * @param object $row Request row.
	 * @return string
	 */
	private static function request_review_url( $row ) {
		$linked = absint( $row->fulfilled_review_id ?? 0 ) ?: absint( $row->post_id ?? 0 );
		if ( $linked && function_exists( 'get_post_status' ) && 'publish' === get_post_status( $linked ) && function_exists( 'get_permalink' ) ) {
			return (string) get_permalink( $linked );
		}

		if ( class_exists( 'GWR_Review_Requests' ) && method_exists( 'GWR_Review_Requests', 'fulfillment_link' ) ) {
			$url = self::call_class_method( 'GWR_Review_Requests', 'fulfillment_link', array( $row ) );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		$topic = self::call_func( 'gwrp_get_jetonomy_topic_url', array( absint( $row->id ?? 0 ) ) );
		return is_string( $topic ) ? $topic : '';
	}

	/**
	 * Review form criteria for the target.
	 *
	 * @param int    $target_id Target ID.
	 * @param string $entity    Entity type.
	 * @return array
	 */
	private static function criteria_for( $target_id, $entity ) {
		$map = self::call_class_method( 'GWR_Entity', 'criteria_for', array( $target_id, $entity ) );
		if ( ! is_array( $map ) ) {
			$map = self::criteria_from_meta( $target_id );
		}

		$out = array();
		foreach ( $map as $key => $entry ) {
			if ( is_array( $entry ) ) {
				$key   = $entry['key'] ?? $key;
				$entry = $entry['label'] ?? ( $entry['name'] ?? '' );
			}
			$key   = sanitize_key( (string) $key );
			$label = self::text( $entry );
			if ( '' === $key || '' === $label ) {
				continue;
			}
			$out[] = array(
				'key'   => $key,
				'label' => $label,
				'max'   => (float) self::REVIEW_MAX,
			);
		}
		return $out;
	}

	/**
	 * Fallback criteria source from the legacy scorecard meta.
	 *
	 * @param int $target_id Target ID.
	 * @return array
	 */
	private static function criteria_from_meta( $target_id ) {
		$items = function_exists( 'get_post_meta' ) ? get_post_meta( absint( $target_id ), 'wp_review_item', true ) : array();
		$map   = array();
		foreach ( (array) $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$label = self::text( $item['wp_review_item_title'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$map[ sanitize_key( $label ) ] = $label;
		}
		return $map;
	}

	/**
	 * Resolves a visitor-facing entity type to the stored entity type.
	 *
	 * @param int    $target_id Target ID.
	 * @param string $entity    Requested type.
	 * @return string
	 */
	private static function resolve_entity_type( $target_id, $entity ) {
		$entity = sanitize_key( (string) $entity );
		if ( '' !== $entity ) {
			if ( class_exists( 'GWR_Entity' ) && method_exists( 'GWR_Entity', 'normalize_type' ) ) {
				$entity = sanitize_key( (string) self::call_class_method( 'GWR_Entity', 'normalize_type', array( $entity ) ) );
			}
			return '' !== $entity ? $entity : 'post';
		}

		$detected = self::call_class_method( 'GWR_Entity', 'type_for_post', array( absint( $target_id ) ) );
		return is_scalar( $detected ) && '' !== (string) $detected ? sanitize_key( (string) $detected ) : 'post';
	}

	/**
	 * Public report reason labels.
	 *
	 * @return array<string,string>
	 */
	private static function report_reasons() {
		$reasons = self::call_func( 'mediamack_community_report_reasons' );
		if ( ! is_array( $reasons ) ) {
			return array();
		}

		$out = array();
		foreach ( $reasons as $code => $label ) {
			$out[ sanitize_key( (string) $code ) ] = self::text( $label );
		}
		return $out;
	}

	/**
	 * Default viewer state for anonymous or unavailable helpers.
	 *
	 * @return array
	 */
	private static function viewer_defaults() {
		return array(
			'following'   => false,
			'canFollow'   => false,
			'canReport'   => false,
			'hasReported' => false,
			'reports'     => 0,
		);
	}

	/**
	 * Empty compact feed fields.
	 *
	 * @return array
	 */
	private static function empty_feed_extras() {
		return array(
			'editorialScore'     => 0.0,
			'editorialSummary'   => '',
			'editorialBreakdown' => array(),
			'atAGlance'          => array(),
			'communityScore'     => array(
				'score' => 0.0,
				'max'   => (float) self::REVIEW_MAX,
				'count' => 0,
				'votes' => 0,
			),
			'authorVerification' => array(
				'verified'   => false,
				'methods'    => array(),
				'provenance' => array(),
			),
			'requestedBy'        => array(),
			'viewerState'        => self::viewer_defaults(),
		);
	}

	/**
	 * Returns the public community leaderboards.
	 *
	 * @param int $limit Maximum entries per list.
	 * @return array{reviewers:array,requesters:array}
	 */
	private static function community_leaders( $limit ) {
		return array(
			'reviewers'  => self::top_reviewers( $limit ),
			'requesters' => self::top_requesters( $limit ),
		);
	}

	/**
	 * Builds the ranked reviewer list for the app.
	 *
	 * The theme helper is preferred. Fallbacks use only public Reviews Pro
	 * APIs; no plugin table is read or written directly.
	 *
	 * @param int $limit Maximum reviewers.
	 * @return array
	 */
	private static function top_reviewers( $limit ) {
		$rows = self::call_func( 'mediamack_get_top_reviewers', array( $limit ) );

		if ( ! is_array( $rows ) ) {
			$analytics = self::call_class_method( 'GWR_Repository', 'analytics', array( $limit ) );
			$rows      = is_array( $analytics ) && is_array( $analytics['top_reviewers'] ?? null ) ? $analytics['top_reviewers'] : array();
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_object( $row ) && ! is_array( $row ) ) {
				continue;
			}
			$row     = (array) $row;
			$user_id = absint( $row['user_id'] ?? ( $row['userId'] ?? 0 ) );
			if ( ! $user_id ) {
				continue;
			}

			$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
			if ( ! $user && '' === self::text( $row['name'] ?? '' ) ) {
				continue;
			}

			$name = self::text( $row['name'] ?? ( $row['display_name'] ?? '' ) );
			if ( '' === $name && $user ) {
				$name = self::text( $user->display_name );
			}
			if ( '' === $name ) {
				$name = __( 'Community member', 'mediamack-mobile' );
			}

			$url = esc_url_raw( self::text( $row['url'] ?? '' ) );
			if ( '' === $url && $user && function_exists( 'get_author_posts_url' ) ) {
				$url = esc_url_raw( (string) get_author_posts_url( $user_id ) );
			}

			$avatar = function_exists( 'get_avatar_url' )
				? esc_url_raw( (string) get_avatar_url( $user_id, array( 'size' => 96 ) ) )
				: '';

			$stats = function_exists( 'gwrp_get_reviewer_stats' )
				? self::call_func( 'gwrp_get_reviewer_stats', array( $user_id ) )
				: array();
			$stats = is_array( $stats ) ? $stats : array();

			$reviews = absint( $row['reviews'] ?? ( $row['total'] ?? ( $stats['reviews'] ?? ( $stats['total_reviews'] ?? 0 ) ) ) );
			$average = (float) ( $row['average'] ?? ( $row['avg_rating'] ?? ( $stats['average'] ?? 0 ) ) );
			$helpful = absint( $row['helpful'] ?? ( $row['helpful_votes'] ?? ( $stats['helpful_votes'] ?? 0 ) ) );

			if ( isset( $row['verified'] ) ) {
				$verified = (bool) $row['verified'];
			} elseif ( isset( $stats['verified'] ) ) {
				$verified = (bool) $stats['verified'];
			} else {
				$verified = (bool) self::call_func( 'gwrp_is_verified', array( $user_id ) );
			}

			$out[] = array(
				'userId'   => $user_id,
				'name'     => $name,
				'url'      => $url,
				'avatar'   => $avatar,
				'reviews'  => $reviews,
				'average'  => $average,
				'helpful'  => $helpful,
				'verified' => $verified,
				'badges'   => self::leader_badges( $row['badges'] ?? ( $stats['badges'] ?? array() ) ),
			);
		}

		return array_slice( $out, 0, $limit );
	}

	/**
	 * Builds the ranked requester list for the app.
	 *
	 * @param int $limit Maximum requesters.
	 * @return array
	 */
	private static function top_requesters( $limit ) {
		$rows = self::call_func( 'mediamack_get_top_requesters', array( $limit ) );
		if ( ! is_array( $rows ) ) {
			$rows = self::fallback_top_requesters( $limit );
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_object( $row ) && ! is_array( $row ) ) {
				continue;
			}
			$row     = (array) $row;
			$user_id = absint( $row['user_id'] ?? ( $row['userId'] ?? 0 ) );
			if ( ! $user_id ) {
				continue;
			}

			$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : false;
			if ( ! $user && '' === self::text( $row['name'] ?? '' ) ) {
				continue;
			}

			$name = self::text( $row['name'] ?? ( $row['display_name'] ?? '' ) );
			if ( '' === $name && $user ) {
				$name = self::text( $user->display_name );
			}
			if ( '' === $name ) {
				$name = __( 'Community member', 'mediamack-mobile' );
			}

			$url = esc_url_raw( self::text( $row['url'] ?? '' ) );
			if ( '' === $url && $user && function_exists( 'get_author_posts_url' ) ) {
				$url = esc_url_raw( (string) get_author_posts_url( $user_id ) );
			}

			$avatar = function_exists( 'get_avatar_url' )
				? esc_url_raw( (string) get_avatar_url( $user_id, array( 'size' => 96 ) ) )
				: '';

			$out[] = array(
				'userId'    => $user_id,
				'name'      => $name,
				'url'       => $url,
				'avatar'    => $avatar,
				'requests'  => absint( $row['requests'] ?? ( $row['total'] ?? 0 ) ),
				'fulfilled' => absint( $row['fulfilled'] ?? 0 ),
			);
		}

		return array_slice( $out, 0, $limit );
	}

	/**
	 * Fallback requester ranking using the public request list API.
	 *
	 * @param int $limit Maximum requesters.
	 * @return array
	 */
	private static function fallback_top_requesters( $limit ) {
		if ( ! class_exists( 'GWR_Review_Requests' ) || ! method_exists( 'GWR_Review_Requests', 'get_requests' ) ) {
			return array();
		}
		if ( method_exists( 'GWR_Review_Requests', 'ready' ) && ! self::call_class_method( 'GWR_Review_Requests', 'ready' ) ) {
			return array();
		}

		$tally = array();
		for ( $page = 1; $page <= 10; $page += 1 ) {
			$rows = self::call_class_method(
				'GWR_Review_Requests',
				'get_requests',
				array(
					array(
						'status'   => 'approved',
						'per_page' => 100,
						'paged'    => $page,
						'orderby'  => 'created_at',
						'order'    => 'DESC',
					),
				)
			);
			if ( ! is_array( $rows ) || empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$row = is_object( $row ) ? (array) $row : ( is_array( $row ) ? $row : array() );
				if ( ! $row ) {
					continue;
				}

				$user_id = absint( $row['user_id'] ?? 0 );
				if ( ! $user_id ) {
					continue;
				}
				if ( ! isset( $tally[ $user_id ] ) ) {
					$tally[ $user_id ] = array(
						'user_id'   => $user_id,
						'requests'  => 0,
						'fulfilled' => 0,
					);
				}
				++$tally[ $user_id ]['requests'];
				if ( absint( $row['fulfilled_review_id'] ?? 0 ) > 0 ) {
					++$tally[ $user_id ]['fulfilled'];
				}
			}

			if ( count( $rows ) < 100 ) {
				break;
			}
		}

		uasort(
			$tally,
			static function ( $a, $b ) {
				if ( $a['requests'] !== $b['requests'] ) {
					return $b['requests'] <=> $a['requests'];
				}
				if ( $a['fulfilled'] !== $b['fulfilled'] ) {
					return $b['fulfilled'] <=> $a['fulfilled'];
				}
				return $a['user_id'] <=> $b['user_id'];
			}
		);

		return array_slice( array_values( $tally ), 0, $limit );
	}

	/**
	 * Normalizes public badge rows for leader responses.
	 *
	 * @param mixed $badges Raw badges.
	 * @return array
	 */
	private static function leader_badges( $badges ) {
		$out = array();
		foreach ( (array) $badges as $badge ) {
			if ( is_string( $badge ) || is_numeric( $badge ) ) {
				$label = self::text( $badge );
				if ( '' !== $label ) {
					$out[] = array( 'label' => $label );
				}
				continue;
			}
			if ( ! is_array( $badge ) && ! is_object( $badge ) ) {
				continue;
			}

			$badge = (array) $badge;
			$label = self::text( $badge['label'] ?? ( $badge['name'] ?? '' ) );
			if ( '' === $label ) {
				continue;
			}

			$entry = array( 'label' => $label );
			foreach ( array( 'description', 'icon' ) as $key ) {
				$value = self::text( $badge[ $key ] ?? '' );
				if ( '' !== $value ) {
					$entry[ $key ] = $value;
				}
			}
			$out[] = $entry;
		}

		return $out;
	}

	/**
	 * Converts a guarded third-party WP_Error into a REST-safe error.
	 *
	 * @param WP_Error $error Error.
	 * @return WP_Error
	 */
	private static function error_response( $error ) {
		$data   = (array) $error->get_error_data();
		$status = isset( $data['status'] ) ? absint( $data['status'] ) : 400;
		$status = $status >= 400 && $status < 600 ? $status : 400;

		return new WP_Error(
			$error->get_error_code() ?: 'mm_request_failed',
			$error->get_error_message(),
			array( 'status' => $status )
		);
	}

	/**
	 * Missing-wrapper error for follow/report routes.
	 *
	 * @param string $feature Feature name.
	 * @return WP_Error
	 */
	private static function unavailable( $feature ) {
		return new WP_Error(
			'mm_' . sanitize_key( $feature ) . '_unavailable',
			sprintf(
				/* translators: %s: feature name. */
				__( 'Community %s is unavailable right now.', 'mediamack-mobile' ),
				sanitize_key( $feature )
			),
			array( 'status' => 503 )
		);
	}

	/**
	 * Guarded function call.
	 *
	 * @param string $name Function name.
	 * @param array  $args Arguments.
	 * @return mixed
	 */
	private static function call_func( $name, array $args = array() ) {
		if ( ! is_string( $name ) || '' === $name || ! function_exists( $name ) ) {
			return null;
		}
		return call_user_func_array( $name, $args );
	}

	/**
	 * Guarded static class method call.
	 *
	 * @param string $class  Class name.
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	private static function call_class_method( $class, $method, array $args = array() ) {
		if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) {
			return null;
		}
		return call_user_func_array( array( $class, $method ), $args );
	}

	/**
	 * Single-line sanitized text.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function text( $value ) {
		if ( is_array( $value ) ) {
			$value = $value['rendered'] ?? '';
		}
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return '';
		}
		$text = html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' );
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return trim( (string) $text );
	}

	/**
	 * HTML-to-text conversion that keeps intentional line breaks.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function faq_text( $value ) {
		if ( is_array( $value ) ) {
			$value = $value['rendered'] ?? '';
		}
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return '';
		}

		$text = html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/<br\s*\/?>/i', "\n", $text );
		$text = preg_replace( '/<\/(?:p|div|li|dd|dt|h[1-6])>/i', "\n", $text );
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = preg_replace( '/[ \t]{2,}/u', ' ', $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( (string) $text );
	}

	/**
	 * Normalizes a string or list field to strings.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	private static function string_list( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\r\n|\r|\n/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $item ) {
			$item = self::text( $item );
			if ( '' !== $item ) {
				$out[] = $item;
			}
		}
		return $out;
	}
}
