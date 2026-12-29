<?php
/**
 * Plugin Name:       Simple WP Vault
 * Plugin URI:        https://example.com/simple-wp-vault
 * Description:       Lightweight, isolated backup, scheduled Google Drive upload, and one-click restore plugin for single-site WordPress installations.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Simple WP Vault
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       simple-wp-vault
 * Domain Path:       /languages
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

// Plugin constants.
if ( ! defined( 'SWV_VERSION' ) ) {
	define( 'SWV_VERSION', '1.0.0' );
}

if ( ! defined( 'SWV_PLUGIN_DIR' ) ) {
	define( 'SWV_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'SWV_PLUGIN_URL' ) ) {
	define( 'SWV_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

if ( ! defined( 'SWV_PLUGIN_BASENAME' ) ) {
	define( 'SWV_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}

if ( ! defined( 'SWV_BACKUP_DIR_NAME' ) ) {
	define( 'SWV_BACKUP_DIR_NAME', 'swv-backups' );
}

// Register class autoloader.
require_once SWV_PLUGIN_DIR . 'includes/class-swv-autoloader.php';
SWV_Autoloader::register();

/**
 * Display an admin notice when activated on WordPress Multisite.
 *
 * @return void
 */
function swv_multisite_notice() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	printf(
		'<div class="notice notice-error"><p><strong>%1$s:</strong> %2$s</p></div>',
		esc_html__( 'Simple WP Vault', 'simple-wp-vault' ),
		esc_html__( 'This plugin supports single-site WordPress installations only and is disabled on Multisite networks.', 'simple-wp-vault' )
	);
}

// Reject Multisite gracefully with an admin notice.
if ( is_multisite() ) {
	add_action( 'admin_notices', 'swv_multisite_notice' );
	add_action( 'network_admin_notices', 'swv_multisite_notice' );
	return;
}

// Lifecycle hooks.
register_activation_hook( __FILE__, array( 'SWV_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SWV_Activator', 'deactivate' ) );

/**
 * Bootstrap core plugin classes on plugins_loaded.
 *
 * Strictly zero custom REST API routes are registered.
 *
 * @return void
 */
function swv_init() {
	load_plugin_textdomain(
		'simple-wp-vault',
		false,
		dirname( SWV_PLUGIN_BASENAME ) . '/languages'
	);

	// Register WP-Cron intervals and event handlers (runs on frontend/cron too).
	$scheduler = new SWV_Scheduler();
	$scheduler->init();

	// Register AJAX router (wp_ajax_swv_* only).
	$ajax = new SWV_Ajax();
	$ajax->init();

	// Register admin interface shell and OAuth callback handler.
	if ( is_admin() ) {
		$gdrive_auth = new SWV_GDrive_Auth();
		$gdrive_auth->init();

		$admin = new SWV_Admin();
		$admin->init();
	}
}
add_action( 'plugins_loaded', 'swv_init' );
