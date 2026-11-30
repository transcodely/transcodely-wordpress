<?php
/**
 * Uninstall: delete every option and transient the plugin created.
 *
 * Videos stay in the Transcodely account; nothing is sent to Transcodely.
 *
 * @package Transcodely
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete the plugin's data on the current site.
 */
function transcodely_uninstall_site() {
	$options = array(
		'transcodely_api_key',
		'transcodely_api_base_url',
		'transcodely_player_base_url',
		'transcodely_signing_key_id',
		'transcodely_signing_secret',
		'transcodely_token_ttl',
		'transcodely_overlay_enabled',
		'transcodely_overlay_template',
		'transcodely_viewer_salt',
		'transcodely_vimeo_runs',
	);
	// The plugin is not loaded during uninstall, so this list is maintained by hand.
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_transient( 'transcodely_videos_cache' );

	// The Progress page's local viewer-id index: a per-site user option ({blog prefix}transcodely_viewer_id).
	global $wpdb;
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'transcodely_viewer_id', '', true );

	// Per-user transients (transcodely_test_result_*, transcodely_uploads_*, transcodely_vimeo_map_*,
	// transcodely_progress_export_*) have names that cannot be listed, so remove every transcodely_
	// transient from the options table.
	foreach ( array( '_transient_transcodely_', '_transient_timeout_transcodely_' ) as $transcodely_prefix ) {
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup on uninstall; transient names are per user and cannot be enumerated through the API.
			$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $transcodely_prefix ) . '%' )
		);
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $transcodely_site_id ) {
		switch_to_blog( $transcodely_site_id );
		transcodely_uninstall_site();
		restore_current_blog();
	}
} else {
	transcodely_uninstall_site();
}
