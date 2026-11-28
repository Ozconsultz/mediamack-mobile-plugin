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

		$payload = array(
			'name'        => get_bloginfo( 'name' ),
			'description' => get_bloginfo( 'description' ),
			'url'         => home_url( '/' ),
			'categories'  => $categories,
		);

		// The app reads these flags to show only the features this site can
		// actually serve. Secrets are never included in this response.
		$payload = array_merge( $payload, MM_Settings::app_config() );

		return rest_ensure_response( $payload );
	}
}
