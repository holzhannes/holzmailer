<?php
/**
 * Remove all plugin data (including encrypted passwords) on uninstall.
 *
 * @package SMTP_Mailer_FB
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$smfb_options = array( 'smtp_mailer_fb_settings', 'smtp_mailer_fb_log', 'smtp_mailer_fb_notify_state' );

foreach ( $smfb_options as $smfb_option ) {
	delete_option( $smfb_option );
	if ( is_multisite() ) {
		delete_site_option( $smfb_option );
	}
}

if ( is_multisite() ) {
	$smfb_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $smfb_sites as $smfb_site_id ) {
		switch_to_blog( $smfb_site_id );
		foreach ( $smfb_options as $smfb_option ) {
			delete_option( $smfb_option );
		}
		restore_current_blog();
	}
}
