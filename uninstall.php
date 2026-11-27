<?php
/**
 * Removes plugin data on uninstall.
 *
 * @package Mediamack_Mobile
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mediamack_tokens" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mediamack_push_tokens" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
