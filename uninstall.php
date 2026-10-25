<?php
/**
 * Uninstall: only removes data when the admin opted in (Settings → Advanced).
 *
 * @package Uploadcare
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$uploadcare_settings = get_option( 'uploadcare_settings', array() );
if ( ! is_array( $uploadcare_settings ) || empty( $uploadcare_settings['uninstall_remove_data'] ) ) {
	return;
}

global $wpdb;

// Safety: never strip meta from attachments that have no local file — they would break.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$uploadcare_cloud_only = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_uploadcare_has_local' AND meta_value = '0'" );
if ( $uploadcare_cloud_only > 0 ) {
	return;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_uploadcare\\_%'" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}uploadcare_queue" );
// phpcs:enable

foreach ( array( 'uploadcare_settings', 'uploadcare_version', 'uploadcare_db_version', 'uploadcare_log', 'uploadcare_v3_migrated' ) as $uploadcare_option ) {
	delete_option( $uploadcare_option );
}
delete_transient( 'uploadcare_health_project' );
wp_clear_scheduled_hook( 'uploadcare_sync_cron' );
