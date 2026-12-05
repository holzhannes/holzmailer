<?php
/**
 * Remove all plugin data (including encrypted passwords) on uninstall.
 *
 * @package SMTP_Mailer_With_Fallback
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$smtp_mailer_with_fallback_options = array( 'smtp_mailer_with_fallback_settings', 'smtp_mailer_with_fallback_log', 'smtp_mailer_with_fallback_notify_state' );

foreach ( $smtp_mailer_with_fallback_options as $smtp_mailer_with_fallback_option ) {
	delete_option( $smtp_mailer_with_fallback_option );
	if ( is_multisite() ) {
		delete_site_option( $smtp_mailer_with_fallback_option );
	}
}

if ( is_multisite() ) {
	$smtp_mailer_with_fallback_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $smtp_mailer_with_fallback_sites as $smtp_mailer_with_fallback_site_id ) {
		switch_to_blog( $smtp_mailer_with_fallback_site_id );
		foreach ( $smtp_mailer_with_fallback_options as $smtp_mailer_with_fallback_option ) {
			delete_option( $smtp_mailer_with_fallback_option );
		}
		restore_current_blog();
	}
}
