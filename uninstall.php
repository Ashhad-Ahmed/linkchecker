<?php
/**
 * Runs when the user deletes the plugin from the Plugins screen.
 * Removes the table, options and scheduled jobs so nothing is left behind.
 *
 * @package LinkPulse
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes LinkPulse data from the current site.
 */
function linkpulse_uninstall_site() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing our own table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'linkpulse_links' ) );

	delete_option( 'linkpulse_settings' );
	delete_option( 'linkpulse_scan_state' );
	delete_option( 'linkpulse_db_version' );
	delete_transient( 'linkpulse_counts' );
	delete_transient( 'linkpulse_batch_lock' );

	wp_clear_scheduled_hook( 'linkpulse_auto_scan' );
	wp_clear_scheduled_hook( 'linkpulse_process_batch' );
	wp_clear_scheduled_hook( 'linkpulse_check_new_links' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $linkpulse_site_id ) {
		switch_to_blog( $linkpulse_site_id );
		linkpulse_uninstall_site();
		restore_current_blog();
	}
} else {
	linkpulse_uninstall_site();
}
