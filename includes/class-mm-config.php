<?php
/**
 * App configuration endpoint.
 *
 * @package Mediamack_Mobile
 */

defined( 'ABSPATH' ) || exit;

final class MM_Config {

	const NS = 'mediamack/v1';

	/**
	 * Registers hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the public configuration route.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NS,
			'/config',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'config' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Returns everything the app needs on first launch.
	 *
	 * @return WP_REST_Response
	 */
	public static function config() {
		$terms      = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => true,
				'number'     => 100,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$categories = array();

		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$categories[] = array(
					'id'    => (int) $term->term_id,
					'name'  => (string) $term->name,
					'slug'  => (string) $term->slug,
					'count' => (int) $term->count,
				);
			}
		}

		$schema_categories = self::schema_categories();

		$payload = array(
			'name'             => get_bloginfo( 'name' ),
			'description'      => get_bloginfo( 'description' ),
			'url'              => home_url( '/' ),
			'categories'       => $categories,
			'schemaCategories' => $schema_categories,
			'schemaCards'      => array_slice( $schema_categories, 0, 8 ),
		);

		// The app reads these flags to show only the features this site can
		// actually serve. Secrets are never included in this response.
		$payload = array_merge( $payload, MM_Settings::app_config() );

		$payload['diagnostics'] = array(
			'summary' => MM_Push_Diagnostics::summary(),
		);

		return rest_ensure_response( $payload );
	}

	/**
	 * Returns public review schema categories.
	 *
	 * Every third-party source is guarded. Schema identifiers are
	 * case-sensitive (for example `MusicRecording`), so keys are preserved
	 * exactly instead of being passed through sanitize_key().
	 *
	 * @return array<int,array{id:string,name:string,slug:string,count:int}>
	 */
	public static function schema_categories() {
		$raw  = array();
		$add  = static function ( $found ) use ( &$raw ) {
			if ( ! is_array( $found ) ) {
				return;
			}
			foreach ( $found as $key => $definition ) {
				$key = self::clean_schema_key( $key );
				if ( '' === $key || 'none' === $key || array_key_exists( $key, $raw ) ) {
					continue;
				}
				$raw[ $key ] = $definition;
			}
		};

		// Union every public schema source. Deprecated keys are intentionally
		// retained because old reviews must remain renderable by the app.
		if ( function_exists( 'gwrp_get_all_schemas' ) ) {
			$add( call_user_func( 'gwrp_get_all_schemas' ) );
		}
		if ( class_exists( 'GWR_Schema_Mapping' ) && method_exists( 'GWR_Schema_Mapping', 'schema_types' ) ) {
			$add( call_user_func( array( 'GWR_Schema_Mapping', 'schema_types' ) ) );
		}
		if ( function_exists( 'wp_review_schema_types' ) ) {
			$add( call_user_func( 'wp_review_schema_types' ) );
		}
		if ( function_exists( 'wp_review_get_supported_schema_types' ) ) {
			$add( call_user_func( 'wp_review_get_supported_schema_types' ) );
		}
		if ( function_exists( 'wp_review_get_deprecated_schema_types' ) ) {
			$add( call_user_func( 'wp_review_get_deprecated_schema_types' ) );
		}

		$categories = array();
		$seen       = array();

		foreach ( $raw as $key => $definition ) {
			$key = self::clean_schema_key( $key );
			if ( '' === $key || 'none' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}

			$label = $key;
			if ( is_array( $definition ) ) {
				$label = $definition['label'] ?? ( $definition['name'] ?? $key );
			} elseif ( is_scalar( $definition ) ) {
				$label = (string) $definition;
			}

			$label = self::schema_label( $label );
			if ( '' === $label ) {
				$label = $key;
			}

			$seen[ $key ] = true;
			$categories[] = array(
				'id'    => $key,
				'name'  => $label,
				'slug'  => $key,
				'count' => 0,
			);
		}

		return $categories;
	}

	/**
	 * Sanitizes a schema key against the public schema categories.
	 *
	 * @param mixed $value Raw value.
	 * @return string Empty string when the key is not a supported schema.
	 */
	public static function sanitize_schema_key( $value ) {
		$key = self::clean_schema_key( $value );
		if ( '' === $key ) {
			return '';
		}

		foreach ( self::schema_categories() as $category ) {
			if ( $key === $category['id'] ) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * Cleans a case-sensitive schema key without lowercasing it.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_schema_key( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$key = trim( (string) $value );
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $key ) : $key;
	}

	/**
	 * Normalizes a human-readable schema label.
	 *
	 * @param mixed $value Raw label.
	 * @return string
	 */
	private static function schema_label( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$label = (string) $value;
		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$label = wp_strip_all_tags( $label );
		}
		if ( function_exists( 'sanitize_text_field' ) ) {
			$label = sanitize_text_field( $label );
		}

		return trim( $label );
	}
}
