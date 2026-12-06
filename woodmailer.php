<?php
/**
 * Plugin Name:       WoodMailer – SMTP with Fallback
 * Plugin URI:        https://github.com/holzhannes/woodmailer
 * Description:       Lightweight SMTP mailer with a fallback server.
 * Version:           2.5.2
 * Requires at least: 5.5
 * Requires PHP:      7.4
 * Author:            holzhannes
 * Author URI:        https://github.com/holzhannes
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       woodmailer
 *
 * Further development of "WP SMTP Config" 1.2.0 by Daniel Schröder (GPL-2.0-or-later),
 * https://wordpress.org/plugins/wp-smtp-config/
 *
 * @package WoodMailer
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WOODMAILER_VERSION', '2.5.2' );
define( 'WOODMAILER_FILE', __FILE__ );
define( 'WOODMAILER_DIR', plugin_dir_path( __FILE__ ) );

require_once WOODMAILER_DIR . 'includes/class-woodmailer-crypto.php';
require_once WOODMAILER_DIR . 'includes/class-woodmailer-settings.php';
require_once WOODMAILER_DIR . 'includes/class-woodmailer-plugin.php';

WoodMailer_Plugin::init();

register_activation_hook( __FILE__, array( 'WoodMailer_Settings', 'migrate_legacy_options' ) );

if ( is_admin() ) {
	require_once WOODMAILER_DIR . 'includes/class-woodmailer-admin.php';
	WoodMailer_Admin::init();
}
