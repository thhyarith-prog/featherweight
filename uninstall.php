<?php
/**
 * Uninstall: removes Featherweight's settings. Converted .webp / .webm files and the originals
 * stay in the uploads folder.
 *
 * @package Featherweight
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The shared Prasat Digital dashboard's data (Premium key, last check, plan) goes with the last plugin of the family.
$prasat_others = array_filter(
	array_diff( array( 'bastion-security', 'lifeboat-backup', 'slipstream', 'compass', 'featherweight' ), array( basename( __DIR__ ) ) ),
	function ( $slug ) {
		return is_dir( WP_PLUGIN_DIR . '/' . $slug );
	}
);
if ( ! $prasat_others ) {
	foreach ( is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 ) as $prasat_site ) {
		if ( $prasat_site ) {
			switch_to_blog( $prasat_site );
		}
		foreach ( array( 'prasat_premium_key', 'prasat_ai_plan', 'prasat_ai_fixes', 'prasat_site_check', 'prasat_late' ) as $prasat_option ) {
			delete_option( $prasat_option );
		}
		if ( $prasat_site ) {
			restore_current_blog();
		}
	}
}

function featherweight_uninstall_site() {
	global $wpdb;
	foreach ( array( 'featherweight_settings', 'featherweight_alt_settings', 'featherweight_force', 'featherweight_migrated', 'featherweight_version', 'featherweight_alt_ai_day' ) as $option ) {
		delete_option( $option );
	}
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'featherweight_alt_batch_' ) . '%' ) ) as $option ) {
		delete_option( $option );
	}
	foreach ( array( '_featherweight_webp_done', '_featherweight_webm_done', '_featherweight_webm_started', '_featherweight_webm_saved', '_featherweight_alt_source', '_featherweight_alt_failed', '_featherweight_alt_queued' ) as $key ) {
		delete_post_meta_by_key( $key );
	}
	wp_unschedule_hook( 'featherweight_alt_ai' );
	wp_unschedule_hook( 'featherweight_videos' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $featherweight_site ) {
		switch_to_blog( $featherweight_site );
		featherweight_uninstall_site();
		restore_current_blog();
	}
} else {
	featherweight_uninstall_site();
}
