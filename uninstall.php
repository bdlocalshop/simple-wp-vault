<?php
/**
 * Fired when Simple WP Vault is uninstalled.
 *
 * Removes plugin options and scheduled SWV cron hooks cleanly.
 * User backup archives inside the backup directory are intentionally preserved
 * unless an explicit opt-in deletion setting is added in a future phase.
 *
 * @package SimpleWPVault
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove plugin options.
$swv_options_to_delete = array(
	'swv_settings',
	'swv_backup_history',
	'swv_backup_state',
	'swv_gdrive_tokens',
);

foreach ( $swv_options_to_delete as $swv_option ) {
	delete_option( $swv_option );
}

// Remove plugin transients cleanly.
$swv_transients_to_delete = array(
	'swv_gdrive_oauth_state',
	'swv_gdrive_flash_notice',
);

foreach ( $swv_transients_to_delete as $swv_transient ) {
	delete_transient( $swv_transient );
}

// Clear known scheduled WP-Cron hooks.
$swv_cron_hooks = array(
	'swv_cron_run_backup',
	'swv_cron_upload_gdrive',
	'swv_cron_cleanup_local',
);

foreach ( $swv_cron_hooks as $swv_hook ) {
	if ( function_exists( 'wp_unschedule_hook' ) ) {
		wp_unschedule_hook( $swv_hook );
	} else {
		wp_clear_scheduled_hook( $swv_hook );
	}
}

// Clear any additional scheduled hooks using the swv_ prefix.
if ( function_exists( '_get_cron_array' ) ) {
	$swv_crons = _get_cron_array();

	if ( is_array( $swv_crons ) ) {
		$swv_discovered = array();

		foreach ( $swv_crons as $swv_events ) {
			if ( ! is_array( $swv_events ) ) {
				continue;
			}

			foreach ( array_keys( $swv_events ) as $swv_hook_name ) {
				if ( 0 === strpos( $swv_hook_name, 'swv_' ) ) {
					$swv_discovered[ $swv_hook_name ] = true;
				}
			}
		}

		foreach ( array_keys( $swv_discovered ) as $swv_hook_name ) {
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $swv_hook_name );
			} else {
				wp_clear_scheduled_hook( $swv_hook_name );
			}
		}
	}
}
