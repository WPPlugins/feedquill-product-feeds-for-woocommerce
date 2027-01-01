<?php
/**
 * Uninstall FeedQuill: remove options, scheduled events and feed files.
 *
 * Runs only when the plugin is deleted from the WordPress admin.
 *
 * @package FeedQuill
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'feedquill_settings' );
delete_option( 'feedquill_last_log' );
delete_option( 'feedquill_feed_token' );
delete_option( 'feedquill_generation_lock' );

wp_clear_scheduled_hook( 'feedquill_regenerate_feeds' );
wp_clear_scheduled_hook( 'feedquill_regenerate_feeds_soon' );

// Remove generated feed files (uploads/feedquill/<token>/...).
$feedquill_uploads = wp_upload_dir();
$feedquill_dir     = trailingslashit( $feedquill_uploads['basedir'] ) . 'feedquill';

if ( is_dir( $feedquill_dir ) ) {
	global $wp_filesystem;
	if ( ! $wp_filesystem ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
	}
	if ( $wp_filesystem ) {
		$wp_filesystem->rmdir( $feedquill_dir, true );
	}
}
