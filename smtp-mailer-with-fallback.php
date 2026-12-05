<?php
/**
 * Plugin Name:       SMTP Mailer with fallback
 * Plugin URI:        https://github.com/holzhannes/smtp-mailer-with-fallback
 * Description:       Send all WordPress email through an external SMTP server. Configure a primary and an optional fallback SMTP account directly in the WordPress admin; the fallback is used automatically when the primary account fails.
 * Version:           2.4.0
 * Requires at least: 5.5
 * Requires PHP:      7.4
 * Author:            holzhannes
 * Author URI:        https://github.com/holzhannes
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smtp-mailer-with-fallback
 *
 * Fork of "WP SMTP Config" (version 1.2) by Daniel Schröder, GPL-2.0-or-later,
 * https://wordpress.org/plugins/wp-smtp-config/ – largely rewritten since.
 *
 * @package SMTP_Mailer_With_Fallback
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SMTP_MAILER_WITH_FALLBACK_VERSION', '2.4.0' );
define( 'SMTP_MAILER_WITH_FALLBACK_FILE', __FILE__ );
define( 'SMTP_MAILER_WITH_FALLBACK_DIR', plugin_dir_path( __FILE__ ) );

require_once SMTP_MAILER_WITH_FALLBACK_DIR . 'includes/class-smtp-mailer-with-fallback-crypto.php';
require_once SMTP_MAILER_WITH_FALLBACK_DIR . 'includes/class-smtp-mailer-with-fallback-settings.php';
require_once SMTP_MAILER_WITH_FALLBACK_DIR . 'includes/class-smtp-mailer-with-fallback-plugin.php';

SMTP_Mailer_With_Fallback_Plugin::init();

register_activation_hook( __FILE__, array( 'SMTP_Mailer_With_Fallback_Settings', 'migrate_legacy_options' ) );

if ( is_admin() ) {
	require_once SMTP_MAILER_WITH_FALLBACK_DIR . 'includes/class-smtp-mailer-with-fallback-admin.php';
	SMTP_Mailer_With_Fallback_Admin::init();
}
