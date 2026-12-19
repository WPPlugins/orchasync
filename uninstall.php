<?php
/**
 * Runs when the plugin is deleted from Plugins → Installed Plugins.
 * Removes the plugin's settings and request logs. External ID fields saved
 * on products, orders and users are your data and are kept, and so is the
 * list of media files in the cloud (the only record of files whose local
 * copy was removed) with its settings, so nothing is lost if the plugin is
 * installed again.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'orchasync_settings' );
delete_option( 'orchasync_meta_key_migrated' );
delete_option( 'orchasync_db_version' );
delete_option( 'orchasync_failure_buffer' );
delete_option( 'orchasync_failure_state' );
delete_option( 'orchasync_wcn_migrated' );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'orchasync_api_logs' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own log table
