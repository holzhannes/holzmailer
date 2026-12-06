<?php
/**
 * Remove all plugin data (including encrypted passwords) on uninstall.
 *
 * @package WoodMailer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$woodmailer_options = array( 'woodmailer_settings', 'woodmailer_log', 'woodmailer_notify_state' );

foreach ( $woodmailer_options as $woodmailer_option ) {
	delete_option( $woodmailer_option );
	if ( is_multisite() ) {
		delete_site_option( $woodmailer_option );
	}
}

if ( is_multisite() ) {
	$woodmailer_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $woodmailer_sites as $woodmailer_site_id ) {
		switch_to_blog( $woodmailer_site_id );
		foreach ( $woodmailer_options as $woodmailer_option ) {
			delete_option( $woodmailer_option );
		}
		restore_current_blog();
	}
}
