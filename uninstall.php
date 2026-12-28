<?php
/**
 * Runs when the plugin is deleted from the Plugins screen. Removes the plugin's own settings and its scheduled check.
 * Posts Ploma published, and their takeaways and FAQ fields, stay: they are the site's content.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'ploma_connection_key', 'ploma_server_url', 'ploma_last_sync', 'ploma_show_takeaways', 'ploma_show_faqs' ) as $ploma_option ) {
	delete_option( $ploma_option );
}
delete_transient( 'ploma_sync_lock' );
wp_clear_scheduled_hook( 'ploma_sync_event' );
