<?php
/**
 * App-facing read adapters for existing review data.
 *
 * This class never writes to Reviews Pro tables and never edits that plugin.
 * It only uses public APIs and internal REST requests on this WordPress site.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_App_Data {

	const NS = 'mediamack/v1';

	/** Slug of the WordPress category that holds editorial reviews. */
	const REVIEWS_CATEGORY_SLUG = 'reviews';

	/** Category ID used when the slug cannot be resolved through the REST API. */
	const REVIEWS_CATEGORY_FALLBACK = 463;

	/**
	 * Registers REST routes.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the review feed and full-review endpoints.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/app/reviews',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'review_feed' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'page'     => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'per_page' => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 10,
						'sanitize_callback' => 'absint',
					),
					'schema'   => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => array( 'MM_Config', 'sanitize_schema_key' ),
					),
				),
			)
		);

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

		if ( class_exists( 'MM_App_Parity' ) ) {
			MM_App_Parity::register_routes();
		}
	}

	/**
	 * Returns a combined feed of editorial and approved community reviews.
	 *
	 * Both source lists are read through internal REST requests. Pagination is
	 * applied across the combined list (editorial first, then community) so the
	 * app can page through one feed without knowing either source.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function review_feed( $request ) {
		$page     = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = absint( $request->get_param( 'per_page' ) );
		$per_page = $per_page > 0 ? min( 100, $per_page ) : 10;
		$schema   = self::request_schema( $request );

		$category_id = self::reviews_category_id();

		$editorial_params = array(
			'categories' => array( $category_id ),
			'orderby'    => 'date',
			'order'      => 'desc',
			'_embed'     => 1,
		);
		$community_params = array(
			'status'  => 'approved',
			'orderby' => 'created_at',
			'order'   => 'DESC',
		);

		// Schema filtering happens in this companion because neither upstream
		// list endpoint accepts a schema argument. Pagination and totals are
		// recomputed after both sources have been filtered.
		if ( '' !== $schema ) {
			return self::filtered_review_feed( $page, $per_page, $schema, $editorial_params, $community_params );
		}

		$editorial_total = self::internal_total( '/wp/v2/posts', $editorial_params );
		$community_total = self::internal_total( '/gistwheel/v1/reviews', $community_params );
		$total           = $editorial_total + $community_total;
		$total_pages     = (int) ceil( $total / $per_page );

		$offset = ( $page - 1 ) * $per_page;

		$editorial_slice = self::internal_slice(
			'/wp/v2/posts',
			$editorial_params,
			$offset,
			min( $offset + $per_page, $editorial_total ),
			$per_page
		);

		$community_start = max( 0, $offset - $editorial_total );
		$community_end   = min( $offset + $per_page, $total ) - $editorial_total;
		$community_slice = self::internal_slice(
			'/gistwheel/v1/reviews',
			$community_params,
			$community_start,
			$community_end,
			$per_page
		);

		$items = array();
		foreach ( $editorial_slice as $post ) {
			$item = self::map_editorial_review( $post );
			if ( $item ) {
				$items[] = $item;
			}
		}
		foreach ( $community_slice as $review ) {
			$item = self::map_community_review( $review );
			if ( $item ) {
				$items[] = $item;
			}
		}

		$items = array_slice( $items, 0, $per_page );
		$items = self::enrich_feed_items( $items );

		return self::feed_response( $items, $page, $per_page, $schema, $total, $total_pages );
	}

	/**
	 * Sanitizes the optional schema argument for the feed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string
	 */
	private static function request_schema( $request ) {
		if ( ! class_exists( 'MM_Config' ) || ! method_exists( 'MM_Config', 'sanitize_schema_key' ) ) {
			return '';
		}

		return MM_Config::sanitize_schema_key( $request->get_param( 'schema' ) );
	}

	/**
	 * Builds the paginated feed after filtering both sources by schema.
	 *
	 * @param int    $page             Requested page.
	 * @param int    $per_page         Items per page.
	 * @param string $schema           Validated schema key.
	 * @param array  $editorial_params Core posts query parameters.
	 * @param array  $community_params Reviews Pro query parameters.
	 * @return WP_REST_Response
	 */
	private static function filtered_review_feed( $page, $per_page, $schema, array $editorial_params, array $community_params ) {
		$editorial_items = self::filtered_source_items( '/wp/v2/posts', $editorial_params, $schema, 'editorial' );
		$community_items = self::filtered_source_items( '/gistwheel/v1/reviews', $community_params, $schema, 'community' );

		$items       = array_merge( $editorial_items, $community_items );
		$total       = count( $items );
		$total_pages = (int) ceil( $total / $per_page );
		$offset      = ( $page - 1 ) * $per_page;

		$page_items = self::enrich_feed_items( array_slice( $items, $offset, $per_page ) );

		return self::feed_response( $page_items, $page, $per_page, $schema, $total, $total_pages );
	}

	/**
	 * Reads a whole source list and keeps only rows whose target uses $schema.
	 *
	 * Neither upstream endpoint supports a schema argument, so larger slices
	 * are fetched and filtered here. Totals are counted after filtering.
	 *
	 * @param string $route    REST route.
	 * @param array  $params   Query parameters.
	 * @param string $schema   Validated schema key.
	 * @param string $kind     editorial|community.
	 * @return array
	 */
	private static function filtered_source_items( $route, array $params, $schema, $kind ) {
		$count = self::internal_request( $route, array_merge( $params, array( 'page' => 1, 'per_page' => 1 ) ) );
		if ( is_wp_error( $count ) ) {
			return array();
		}

		$total = max( 0, (int) $count['total'] );
		if ( ! $total ) {
			return array();
		}

		$source_per_page = 100;
		$pages           = (int) ceil( $total / $source_per_page );
		$items           = array();

		for ( $page = 1; $page <= $pages; $page += 1 ) {
			$result = self::internal_request(
				$route,
				array_merge( $params, array( 'page' => $page, 'per_page' => $source_per_page ) )
			);
			if ( is_wp_error( $result ) || ! is_array( $result['data'] ) ) {
				continue;
			}

			foreach ( $result['data'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				if ( 'editorial' === $kind ) {
					$target_id = absint( $row['id'] ?? 0 );
					$item      = self::map_editorial_review( $row );
				} else {
					$target_id = absint( $row['target_post_id'] ?? $row['targetPostId'] ?? 0 );
					$item      = self::map_community_review( $row );
				}

				if ( ! $target_id || $schema !== self::post_schema( $target_id ) ) {
					continue;
				}
				if ( $item ) {
					$items[] = $item;
				}
			}
		}

		return $items;
	}

	/**
	 * Resolves the schema of a reviewed target post.
	 *
	 * @param int $post_id Target post ID.
	 * @return string
	 */
	private static function post_schema( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return '';
		}

		$schema = '';
		if ( function_exists( 'gwrp_get_schema_type' ) ) {
			$found = call_user_func( 'gwrp_get_schema_type', $post_id );
			if ( is_array( $found ) ) {
				$schema = (string) ( $found['schema'] ?? ( $found['key'] ?? '' ) );
			} elseif ( is_string( $found ) ) {
				$schema = $found;
			}
		}

		if ( '' === $schema && class_exists( 'GWR_Schema_Mapping' ) && method_exists( 'GWR_Schema_Mapping', 'for_post' ) ) {
			$mapped = call_user_func( array( 'GWR_Schema_Mapping', 'for_post' ), $post_id );
			if ( is_array( $mapped ) ) {
				$schema = (string) ( $mapped['schema'] ?? '' );
			}
		}

		return self::schema_key_value( $schema );
	}

	/**
	 * Cleans a case-sensitive schema key without lowercasing it.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function schema_key_value( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$key = trim( (string) $value );
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $key ) : $key;
	}

	/**
	 * Builds the common feed response with pagination headers.
	 *
	 * @param array  $items       Feed rows.
	 * @param int    $page        Current page.
	 * @param int    $per_page    Items per page.
	 * @param string $schema      Applied schema key.
	 * @param int    $total       Total matching items.
	 * @param int    $total_pages Total pages.
	 * @return WP_REST_Response
	 */
	private static function feed_response( array $items, $page, $per_page, $schema, $total, $total_pages ) {
		$response = rest_ensure_response(
			array(
				'items'      => $items,
				'page'       => $page,
				'per_page'   => $per_page,
				'schema'     => $schema,
				'total'      => $total,
				'totalPages' => $total_pages,
			)
		);

		if ( is_object( $response ) && method_exists( $response, 'header' ) ) {
			$response->header( 'X-WP-Total', (string) $total );
			$response->header( 'X-WP-TotalPages', (string) $total_pages );
		}

		return $response;
	}

	/**
	 * Adds guarded parity fields to feed rows.
	 *
	 * Heavy helpers are limited to the first configured number of rows; later
	 * rows receive the same keys with empty/default values.
	 *
	 * @param array $items Feed rows.
	 * @return array
	 */
	private static function enrich_feed_items( array $items ) {
		if ( ! class_exists( 'MM_App_Parity' ) ) {
			return $items;
		}

		$limit = (int) MM_App_Parity::FEED_ENRICH_LIMIT;

		foreach ( $items as $index => $item ) {
			$item    = is_array( $item ) ? $item : array();
			$extras  = MM_App_Parity::feed_extras(
				absint( $item['target_post_id'] ?? $item['targetPostId'] ?? 0 ),
				(string) ( $item['entity_type'] ?? $item['entityType'] ?? 'post' ),
				'community' === ( $item['kind'] ?? '' ) ? absint( $item['id'] ?? 0 ) : 0,
				absint( $item['user_id'] ?? $item['authorId'] ?? 0 ),
				$index < $limit
			);
			$items[ $index ] = array_merge( $extras, $item );
		}

		return $items;
	}

	/**
	 * Returns a full review with criteria, media and aggregate rating.
	 *
	 * Existing `review` and `aggregate` fields are preserved. The review now
	 * also carries a permalink and the response includes a best-effort
	 * `targetPost` object loaded from core WordPress REST endpoints.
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

		$target_id   = absint( $row->target_post_id ?? 0 );
		$entity_type = (string) ( $row->entity_type ?? 'post' );

		if ( empty( $review['permalink'] ) ) {
			$review['permalink'] = self::review_permalink( $target_id );
		}

		$aggregate = self::aggregate_for( $target_id, $entity_type );
		$response  = array(
			'review'     => $review,
			'aggregate'  => $aggregate,
			'targetPost' => $target_id ? self::target_post( $target_id ) : array(),
		);

		if ( class_exists( 'MM_App_Parity' ) ) {
			$extras   = MM_App_Parity::review_extras( $target_id, $entity_type, $id, $user_id );
			$response = array_merge( $extras, $response );
		}

		return rest_ensure_response( $response );
	}

	/**
	 * Resolves the editorial reviews category ID through the core REST API.
	 *
	 * @return int
	 */
	private static function reviews_category_id() {
		$result = self::internal_request(
			'/wp/v2/categories',
			array(
				'slug'     => self::REVIEWS_CATEGORY_SLUG,
				'per_page' => 1,
			)
		);

		if ( ! is_wp_error( $result ) && is_array( $result['data'] ) ) {
			foreach ( $result['data'] as $term ) {
				if ( is_array( $term ) && ! empty( $term['id'] ) ) {
					return absint( $term['id'] );
				}
			}
		}

		return self::REVIEWS_CATEGORY_FALLBACK;
	}

	/**
	 * Reads the X-WP-Total header for an internal list endpoint.
	 *
	 * @param string $route  REST route.
	 * @param array  $params Query parameters.
	 * @return int
	 */
	private static function internal_total( $route, array $params ) {
		$result = self::internal_request(
			$route,
			array_merge( $params, array( 'page' => 1, 'per_page' => 1 ) )
		);

		return is_wp_error( $result ) ? 0 : max( 0, (int) $result['total'] );
	}

	/**
	 * Fetches the absolute item range [start, end) from an internal list route.
	 *
	 * @param string $route    REST route.
	 * @param array  $params   Query parameters.
	 * @param int    $start    Absolute start index.
	 * @param int    $end      Absolute end index (exclusive).
	 * @param int    $per_page Items per page used by the source endpoint.
	 * @return array
	 */
	private static function internal_slice( $route, array $params, $start, $end, $per_page ) {
		$start = max( 0, (int) $start );
		$end   = max( $start, (int) $end );
		if ( $end <= $start ) {
			return array();
		}

		$first_page = (int) floor( $start / $per_page ) + 1;
		$last_page  = (int) floor( ( $end - 1 ) / $per_page ) + 1;
		$items      = array();

		for ( $page = $first_page; $page <= $last_page; $page += 1 ) {
			$result = self::internal_request(
				$route,
				array_merge( $params, array( 'page' => $page, 'per_page' => $per_page ) )
			);
			if ( is_wp_error( $result ) || ! is_array( $result['data'] ) ) {
				continue;
			}

			$page_start = ( $page - 1 ) * $per_page;
			foreach ( $result['data'] as $index => $item ) {
				$absolute = $page_start + (int) $index;
				if ( $absolute >= $start && $absolute < $end ) {
					$items[] = $item;
				}
			}
		}

		return $items;
	}

	/**
	 * Dispatches a read-only REST request inside this WordPress site.
	 *
	 * @param string $route  REST route.
	 * @param array  $params Query parameters.
	 * @return array|WP_Error {data: mixed, total: int, total_pages: int}
	 */
	private static function internal_request( $route, array $params = array() ) {
		if ( ! function_exists( 'rest_do_request' ) || ! class_exists( 'WP_REST_Request' ) ) {
			return new WP_Error( 'mm_rest_unavailable', __( 'REST requests are not available.', 'mediamack-mobile' ), array( 'status' => 503 ) );
		}

		$request = new WP_REST_Request( 'GET', $route );
		if ( $params ) {
			$request->set_query_params( $params );
		}

		$response = rest_do_request( $request );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = (int) $response->get_status();
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error( 'mm_rest_failed', sprintf( __( 'Internal REST request failed (HTTP %d).', 'mediamack-mobile' ), $status ), array( 'status' => $status ) );
		}

		/*
		 * rest_do_request() dispatches but does not apply _embed expansion,
		 * which normally happens in WP_REST_Server::serve_request(). Apply it
		 * here so internal post responses include _embedded relations.
		 */
		$data = $response->get_data();
		if ( ! empty( $params['_embed'] ) && function_exists( 'rest_parse_embed_param' ) ) {
			$embed = rest_parse_embed_param( $params['_embed'] );
			if ( $embed ) {
				$data = rest_get_server()->response_to_data( $response, $embed );
			}
		}

		$headers = $response->get_headers();

		return array(
			'data'        => $data,
			'total'       => isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : 0,
			'total_pages' => isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 0,
		);
	}

	/**
	 * Maps an embedded WordPress post to an editorial feed item.
	 *
	 * @param mixed $post Post payload from /wp/v2/posts.
	 * @return array|null
	 */
	private static function map_editorial_review( $post ) {
		if ( ! is_array( $post ) || empty( $post['id'] ) ) {
			return null;
		}

		$fields = self::target_post_fields( $post );
		if ( ! $fields['id'] ) {
			return null;
		}

		return array_merge(
			$fields,
			array(
				'kind'          => 'editorial',
				'id'            => 'post-' . $fields['id'],
				'targetPostId'  => $fields['id'],
				'target_post_id' => $fields['id'],
				'aggregate'     => self::aggregate_for( $fields['id'], 'post' ),
			)
		);
	}

	/**
	 * Maps a hydrated Reviews Pro review to a community feed item.
	 *
	 * @param mixed $review Review payload from /gistwheel/v1/reviews.
	 * @return array|null
	 */
	private static function map_community_review( $review ) {
		$item = is_array( $review ) ? $review : array();
		$id   = absint( $item['id'] ?? 0 );
		if ( ! $id ) {
			return null;
		}

		$target_id = absint( $item['target_post_id'] ?? $item['targetPostId'] ?? 0 );
		$entity    = sanitize_key( (string) ( $item['entity_type'] ?? 'post' ) );
		$user_id   = absint( $item['user_id'] ?? 0 );
		$author    = get_userdata( $user_id );
		$name      = $author ? (string) $author->display_name : (string) ( $item['author_name'] ?? $item['author'] ?? 'Community member' );
		$title     = self::plain_text( $item['review_title'] ?? $item['title'] ?? '' );
		$body      = self::rendered_html( $item['review_body'] ?? $item['body'] ?? '' );
		$date      = (string) ( $item['created_at'] ?? $item['date'] ?? '' );
		$media     = self::review_media( $item );

		return array_merge(
			$item,
			array(
				'kind'          => 'community',
				'id'            => $id,
				'rating'        => (float) ( $item['rating'] ?? 0 ),
				'title'         => $title,
				'review_title'  => $title,
				'body'          => $body,
				'review_body'   => $body,
				'pros'          => self::string_list( $item['pros'] ?? array() ),
				'cons'          => self::string_list( $item['cons'] ?? array() ),
				'author'        => $name,
				'author_name'   => $name,
				'author_avatar' => get_avatar_url( $user_id, array( 'size' => 96 ) ),
				'date'          => $date,
				'created_at'    => $date,
				'permalink'     => self::review_permalink( $target_id ),
				'media'         => $media,
				'criteria'      => is_array( $item['criteria'] ?? null ) ? $item['criteria'] : array(),
				'targetPostId'  => $target_id,
				'target_post_id' => $target_id,
				'aggregate'     => self::aggregate_for( $target_id, $entity ),
			)
		);
	}

	/**
	 * Loads a target post through the core REST API for review detail responses.
	 *
	 * A missing or private post never fails the review request.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private static function target_post( $post_id ) {
		$result = self::internal_request( '/wp/v2/posts/' . absint( $post_id ), array( '_embed' => 1 ) );
		if ( is_wp_error( $result ) || ! is_array( $result['data'] ) ) {
			return array();
		}

		return self::target_post_fields( $result['data'], $post_id );
	}

	/**
	 * Maps a WordPress REST post payload to the app target-post shape.
	 *
	 * @param array    $post    Post payload.
	 * @param int|null $post_id Optional explicit ID.
	 * @return array
	 */
	private static function target_post_fields( $post, $post_id = null ) {
		$post    = is_array( $post ) ? $post : array();
		$post_id = null === $post_id ? absint( $post['id'] ?? 0 ) : absint( $post_id );
		$embed   = is_array( $post['_embedded'] ?? null ) ? $post['_embedded'] : array();

		$featured = self::first_embedded( $embed, 'wp:featuredmedia' );
		$author   = self::first_embedded( $embed, 'author' );

		return array(
			'id'          => $post_id,
			'slug'        => (string) ( $post['slug'] ?? '' ),
			'title'       => self::plain_text( $post['title'] ?? '' ),
			'excerpt'     => self::plain_text( $post['excerpt'] ?? '' ),
			'contentHtml' => self::rendered_html( $post['content'] ?? '' ),
			'permalink'   => esc_url_raw( (string) ( $post['link'] ?? '' ) ),
			'date'        => (string) ( $post['date'] ?? '' ),
			'imageUrl'    => esc_url_raw( (string) ( $featured['source_url'] ?? '' ) ),
			'authorName'  => (string) ( $author['name'] ?? '' ),
			'categories'  => self::embedded_categories( $embed ),
		);
	}

	/**
	 * Returns the first object in an embedded REST relation.
	 *
	 * @param array  $embed Embedded data.
	 * @param string $key   Relation key.
	 * @return array
	 */
	private static function first_embedded( $embed, $key ) {
		if ( empty( $embed[ $key ] ) || ! is_array( $embed[ $key ] ) ) {
			return array();
		}

		$first = reset( $embed[ $key ] );
		return is_array( $first ) ? $first : array();
	}

	/**
	 * Flattens embedded term names for the app category list.
	 *
	 * @param array $embed Embedded data.
	 * @return string[]
	 */
	private static function embedded_categories( $embed ) {
		$names = array();
		if ( empty( $embed['wp:term'] ) || ! is_array( $embed['wp:term'] ) ) {
			return $names;
		}

		foreach ( $embed['wp:term'] as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( $group as $term ) {
				if ( is_array( $term ) && ! empty( $term['name'] ) ) {
					$names[] = (string) $term['name'];
				}
			}
		}

		return $names;
	}

	/**
	 * Converts a REST rendered field to plain text.
	 *
	 * @param mixed $value Field value.
	 * @return string
	 */
	private static function plain_text( $value ) {
		if ( is_array( $value ) ) {
			$value = $value['rendered'] ?? '';
		}
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return '';
		}

		return trim( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Extracts HTML from a REST rendered field.
	 *
	 * @param mixed $value Field value.
	 * @return string
	 */
	private static function rendered_html( $value ) {
		if ( is_array( $value ) ) {
			$value = $value['rendered'] ?? '';
		}

		return ( is_string( $value ) || is_numeric( $value ) ) ? (string) $value : '';
	}

	/**
	 * Normalizes a string or list field to an array of strings.
	 *
	 * @param mixed $value Field value.
	 * @return string[]
	 */
	private static function string_list( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/\r\n|\r|\n/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$items = array();
		foreach ( $value as $item ) {
			if ( is_array( $item ) ) {
				$item = $item['text'] ?? ( $item['label'] ?? '' );
			}
			if ( is_scalar( $item ) && '' !== (string) $item ) {
				$items[] = (string) $item;
			}
		}

		return array_values( $items );
	}

	/**
	 * Resolves review media URLs from attachment IDs.
	 *
	 * @param array $review Review payload.
	 * @return array<int, array{id:int,url:string}>
	 */
	private static function review_media( $review ) {
		$media = array();
		if ( ! empty( $review['media'] ) && is_array( $review['media'] ) ) {
			foreach ( $review['media'] as $entry ) {
				if ( is_array( $entry ) ) {
					$url = (string) ( $entry['url'] ?? '' );
					if ( '' !== $url ) {
						$media[] = array( 'id' => absint( $entry['id'] ?? 0 ), 'url' => esc_url_raw( $url ) );
					}
				} elseif ( is_string( $entry ) && '' !== $entry ) {
					$media[] = array( 'id' => 0, 'url' => esc_url_raw( $entry ) );
				}
			}
		}

		if ( $media ) {
			return $media;
		}

		$ids = $review['media_ids'] ?? $review['mediaIds'] ?? array();
		foreach ( (array) $ids as $media_id ) {
			$media_id = absint( $media_id );
			$url      = $media_id ? wp_get_attachment_url( $media_id ) : false;
			if ( $url ) {
				$media[] = array( 'id' => $media_id, 'url' => esc_url_raw( $url ) );
			}
		}

		return $media;
	}

	/**
	 * Returns the public permalink for a reviewed target.
	 *
	 * @param int $target_id Target post ID.
	 * @return string
	 */
	private static function review_permalink( $target_id ) {
		if ( ! $target_id ) {
			return '';
		}

		$permalink = get_permalink( $target_id );
		return $permalink ? esc_url_raw( $permalink ) : '';
	}

	/**
	 * Reads the aggregate rating without writing to Reviews Pro tables.
	 *
	 * @param int    $target_id   Target ID.
	 * @param string $entity_type Entity type.
	 * @return array
	 */
	private static function aggregate_for( $target_id, $entity_type = 'post' ) {
		$aggregate = array();

		if ( $target_id && class_exists( 'GWR_Repository' ) ) {
			$found     = GWR_Repository::get_aggregate( $target_id, $entity_type ? $entity_type : 'post' );
			$aggregate = is_array( $found ) ? $found : array();
		}

		$aggregate['max'] = (float) ( $aggregate['max'] ?? 5 );
		return $aggregate;
	}
}
