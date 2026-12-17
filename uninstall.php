<?php
/**
 * Removes plugin data only when an administrator explicitly opted in via
 * Settings. Retaining audit history is the secure default.
 *
 * @package WP_Selective_Sync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! get_option( 'wpsync_delete_data_on_uninstall' ) ) {
	return;
}

global $wpdb;
$items = $wpdb->prefix . 'wpsync_items';
$logs  = $wpdb->prefix . 'wpsync_logs';
$wpdb->query( "DROP TABLE IF EXISTS {$items}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$logs}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

delete_option( 'wpsync_connections' );
delete_option( 'wpsync_site_id' );
delete_option( 'wpsync_db_version' );
delete_option( 'wpsync_excluded_meta_keys' );
delete_option( 'wpsync_fallback_author_id' );
delete_option( 'wpsync_delete_data_on_uninstall' );
