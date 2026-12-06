<?php
/**
 * Remove all plugin data (including encrypted passwords) on uninstall.
 *
 * @package HolzMailer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$holzmailer_options = array( 'holzmailer_settings', 'holzmailer_log', 'holzmailer_notify_state' );

foreach ( $holzmailer_options as $holzmailer_option ) {
	delete_option( $holzmailer_option );
	if ( is_multisite() ) {
		delete_site_option( $holzmailer_option );
	}
}

if ( is_multisite() ) {
	$holzmailer_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $holzmailer_sites as $holzmailer_site_id ) {
		switch_to_blog( $holzmailer_site_id );
		foreach ( $holzmailer_options as $holzmailer_option ) {
			delete_option( $holzmailer_option );
		}
		restore_current_blog();
	}
}
