<?php
/**
 * Remove all plugin data (including encrypted passwords) on uninstall.
 *
 * @package WP_SMTP_Config
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$wpsc_options = array( 'wp_smtp_config_settings', 'wp_smtp_config_log', 'wp_smtp_config_notify_state' );

foreach ( $wpsc_options as $wpsc_option ) {
	delete_option( $wpsc_option );
	if ( is_multisite() ) {
		delete_site_option( $wpsc_option );
	}
}

if ( is_multisite() ) {
	$wpsc_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $wpsc_sites as $wpsc_site_id ) {
		switch_to_blog( $wpsc_site_id );
		foreach ( $wpsc_options as $wpsc_option ) {
			delete_option( $wpsc_option );
		}
		restore_current_blog();
	}
}
