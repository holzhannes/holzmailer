<?php
/**
 * Plugin Name:       HolzMailer – SMTP with Fallback
 * Plugin URI:        https://github.com/holzhannes/holzmailer
 * Description:       Lightweight SMTP mailer with a fallback server.
 * Version:           2.6.0
 * Requires at least: 5.5
 * Requires PHP:      7.4
 * Author:            holzhannes
 * Author URI:        https://github.com/holzhannes
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       holzmailer
 *
 * Further development of "WP SMTP Config" 1.2.0 by Daniel Schröder (GPL-2.0-or-later),
 * https://wordpress.org/plugins/wp-smtp-config/
 *
 * @package HolzMailer
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HOLZMAILER_VERSION', '2.6.0' );
define( 'HOLZMAILER_FILE', __FILE__ );
define( 'HOLZMAILER_DIR', plugin_dir_path( __FILE__ ) );

require_once HOLZMAILER_DIR . 'includes/class-holzmailer-crypto.php';
require_once HOLZMAILER_DIR . 'includes/class-holzmailer-settings.php';
require_once HOLZMAILER_DIR . 'includes/class-holzmailer-plugin.php';

HolzMailer_Plugin::init();

register_activation_hook( __FILE__, array( 'HolzMailer_Settings', 'migrate_legacy_options' ) );

if ( is_admin() ) {
	require_once HOLZMAILER_DIR . 'includes/class-holzmailer-admin.php';
	HolzMailer_Admin::init();
}
