<?php
/**
 * Plugin Name:       WP SMTP Config
 * Plugin URI:        https://github.com/holzhannes/wp-smtp-config-plugin
 * Description:       Send all WordPress email through an external SMTP server. Configure a primary and an optional fallback SMTP account directly in the WordPress admin; the fallback is used automatically when the primary account fails.
 * Version:           2.2.0
 * Requires at least: 5.5
 * Requires PHP:      7.4
 * Author:            Daniel Schröder, holzhannes
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Update URI:        https://github.com/holzhannes/wp-smtp-config-plugin
 * Text Domain:       wp-smtp-config
 * Domain Path:       /languages
 *
 * @package WP_SMTP_Config
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WP_SMTP_CONFIG_VERSION', '2.2.0' );
define( 'WP_SMTP_CONFIG_FILE', __FILE__ );
define( 'WP_SMTP_CONFIG_DIR', plugin_dir_path( __FILE__ ) );

require_once WP_SMTP_CONFIG_DIR . 'includes/class-wp-smtp-config-crypto.php';
require_once WP_SMTP_CONFIG_DIR . 'includes/class-wp-smtp-config-settings.php';
require_once WP_SMTP_CONFIG_DIR . 'includes/class-wp-smtp-config-plugin.php';

WP_SMTP_Config_Plugin::init();

if ( is_admin() ) {
	require_once WP_SMTP_CONFIG_DIR . 'includes/class-wp-smtp-config-admin.php';
	WP_SMTP_Config_Admin::init();
}
