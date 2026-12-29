<?php
/**
 * Activation, deactivation, and settings handler for Simple WP Vault.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages plugin activation, deactivation, and swv_settings defaults/validation.
 */
class SWV_Activator {

	/**
	 * Single serialized option key for plugin settings.
	 *
	 * @var string
	 */
	const OPTION_SETTINGS = 'swv_settings';

	/**
	 * Known plugin WP-Cron hook names.
	 *
	 * @var array<int, string>
	 */
	const CRON_HOOKS = array(
		'swv_scheduled_backup_event',
		'swv_continue_backup_event',
		'swv_scheduled_gdrive_upload_event',
		'swv_continue_gdrive_upload_event',
		'swv_local_retention_cleanup_event',
	);

	/**
	 * Allowed backup frequencies.
	 *
	 * @var array<int, string>
	 */
	const BACKUP_FREQUENCIES = array( 'manual', 'daily', 'weekly', 'monthly' );

	/**
	 * Allowed Google Drive upload frequencies.
	 *
	 * @var array<int, string>
	 */
	const GDRIVE_FREQUENCIES = array( 'after_backup', 'daily', 'weekly' );

	/**
	 * Run on plugin activation.
	 *
	 * Creates and hardens the local backup directory, seeds default settings,
	 * and schedules cron events according to stored settings.
	 *
	 * @return void
	 */
	public static function activate() {
		if ( is_multisite() ) {
			return;
		}

		SWV_Storage::ensure_backup_dir();
		SWV_Logger::ensure_log_dir();
		self::seed_default_settings();
		SWV_Scheduler::reschedule_all( self::get_settings() );
	}

	/**
	 * Run on plugin deactivation.
	 *
	 * Clears all scheduled swv_* WP-Cron hooks without deleting backup files or settings.
	 *
	 * @return void
	 */
	public static function deactivate() {
		self::clear_scheduled_events();
	}

	/**
	 * Return default settings stored inside the swv_settings option.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_settings() {
		return array(
			'version'                 => SWV_VERSION,
			'backup_frequency'        => 'manual',
			'backup_time'             => '02:00',
			'local_retention_enabled' => true,
			'local_keep_count'        => 5,
			'gdrive_schedule_enabled' => false,
			'gdrive_upload_frequency' => 'after_backup',
			'gdrive_upload_time'      => '03:00',
			'chunk_size_mb'           => 50,
			'custom_exclusions'       => "cache/\nupgrade/\nwflogs/",
			'gdrive_client_id'        => '',
			'gdrive_client_secret'    => '',
			'gdrive_folder_id'        => '',
			'gdrive_access_token'     => '',
			'gdrive_refresh_token'    => '',
			'gdrive_token_expires_at' => 0,
			'gdrive_connected_email'  => '',
			'delete_on_uninstall'     => false,
		);
	}

	/**
	 * Retrieve merged plugin settings with safe defaults and Phase 1 migration fallbacks.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings() {
		$defaults = self::get_default_settings();
		$stored   = get_option( self::OPTION_SETTINGS, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		// Map any legacy Phase 1 keys without losing stored values.
		if ( ! isset( $stored['backup_frequency'] ) && isset( $stored['backup_schedule'] ) ) {
			$stored['backup_frequency'] = $stored['backup_schedule'];
		}
		if ( ! isset( $stored['local_keep_count'] ) && isset( $stored['retention_count'] ) ) {
			$stored['local_keep_count'] = $stored['retention_count'];
		}
		if ( isset( $stored['custom_exclusions'] ) && is_array( $stored['custom_exclusions'] ) ) {
			$stored['custom_exclusions'] = empty( $stored['custom_exclusions'] )
				? $defaults['custom_exclusions']
				: implode( "\n", $stored['custom_exclusions'] );
		}

		$settings = array_merge( $defaults, $stored );

		// Guarantee types and bounds on read.
		$settings['backup_frequency']        = in_array( $settings['backup_frequency'], self::BACKUP_FREQUENCIES, true ) ? $settings['backup_frequency'] : 'manual';
		$settings['backup_time']             = self::sanitize_time( $settings['backup_time'], '02:00' );
		$settings['local_retention_enabled'] = (bool) $settings['local_retention_enabled'];
		$settings['local_keep_count']        = max( 1, min( 100, absint( $settings['local_keep_count'] ) ) );
		$settings['gdrive_schedule_enabled'] = (bool) $settings['gdrive_schedule_enabled'];
		$settings['gdrive_upload_frequency'] = in_array( $settings['gdrive_upload_frequency'], self::GDRIVE_FREQUENCIES, true ) ? $settings['gdrive_upload_frequency'] : 'after_backup';
		$settings['gdrive_upload_time']      = self::sanitize_time( $settings['gdrive_upload_time'], '03:00' );
		$settings['chunk_size_mb']           = max( 10, min( 100, absint( $settings['chunk_size_mb'] ) ?: 50 ) );
		$settings['custom_exclusions']       = self::sanitize_exclusions( $settings['custom_exclusions'] );

		return $settings;
	}

	/**
	 * Strictly sanitize partial or full settings input while preserving existing fields
	 * (such as Google Drive OAuth credentials) that were not submitted.
	 *
	 * @param array<string, mixed> $input    Raw submitted values.
	 * @param array<string, mixed> $existing Existing stored settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( array $input, array $existing = array() ) {
		$base = array_merge( self::get_default_settings(), $existing );

		if ( array_key_exists( 'backup_frequency', $input ) ) {
			$freq                     = sanitize_key( (string) $input['backup_frequency'] );
			$base['backup_frequency'] = in_array( $freq, self::BACKUP_FREQUENCIES, true ) ? $freq : 'manual';
		}

		if ( array_key_exists( 'backup_time', $input ) ) {
			$base['backup_time'] = self::sanitize_time( $input['backup_time'], $base['backup_time'] );
		}

		if ( array_key_exists( 'local_retention_enabled', $input ) ) {
			$base['local_retention_enabled'] = self::to_bool( $input['local_retention_enabled'] );
		}

		if ( array_key_exists( 'local_keep_count', $input ) ) {
			$keep                     = absint( $input['local_keep_count'] );
			$base['local_keep_count'] = max( 1, min( 100, $keep > 0 ? $keep : 5 ) );
		}

		if ( array_key_exists( 'gdrive_schedule_enabled', $input ) ) {
			$base['gdrive_schedule_enabled'] = self::to_bool( $input['gdrive_schedule_enabled'] );
		}

		if ( array_key_exists( 'gdrive_upload_frequency', $input ) ) {
			$gfreq                           = sanitize_key( (string) $input['gdrive_upload_frequency'] );
			$base['gdrive_upload_frequency'] = in_array( $gfreq, self::GDRIVE_FREQUENCIES, true ) ? $gfreq : 'after_backup';
		}

		if ( array_key_exists( 'gdrive_upload_time', $input ) ) {
			$base['gdrive_upload_time'] = self::sanitize_time( $input['gdrive_upload_time'], $base['gdrive_upload_time'] );
		}

		if ( array_key_exists( 'chunk_size_mb', $input ) ) {
			$chunk                 = absint( $input['chunk_size_mb'] );
			$base['chunk_size_mb'] = max( 10, min( 100, $chunk > 0 ? $chunk : 50 ) );
		}

		if ( array_key_exists( 'custom_exclusions', $input ) ) {
			$base['custom_exclusions'] = self::sanitize_exclusions( $input['custom_exclusions'] );
		}

		// Always keep current plugin version recorded without overwriting Drive credentials.
		$base['version'] = SWV_VERSION;

		return $base;
	}

	/**
	 * Sanitize and persist updated settings into swv_settings.
	 *
	 * @param array<string, mixed> $input Raw settings input.
	 * @return array<string, mixed> Updated settings array.
	 */
	public static function update_settings( array $input ) {
		$existing = self::get_settings();
		$updated  = self::sanitize_settings( $input, $existing );

		update_option( self::OPTION_SETTINGS, $updated, false );

		return $updated;
	}

	/**
	 * Sanitize a 24-hour HH:MM time string.
	 *
	 * @param mixed  $value    Raw time value.
	 * @param string $fallback Fallback HH:MM value.
	 * @return string
	 */
	public static function sanitize_time( $value, $fallback = '02:00' ) {
		$clean = trim( sanitize_text_field( (string) $value ) );

		if ( preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $clean ) ) {
			return $clean;
		}

		return $fallback;
	}

	/**
	 * Sanitize newline-separated relative exclusion paths under wp-content/.
	 *
	 * Always normalizes slashes and strips directory traversal segments.
	 *
	 * @param mixed $raw Raw exclusions string or array.
	 * @return string Clean newline-separated relative paths.
	 */
	public static function sanitize_exclusions( $raw ) {
		if ( is_array( $raw ) ) {
			$lines = $raw;
		} else {
			$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
		}

		if ( ! is_array( $lines ) ) {
			return '';
		}

		$clean  = array();
		$forced = untrailingslashit( SWV_BACKUP_DIR_NAME ) . '/';

		foreach ( $lines as $line ) {
			$path = str_replace( '\\', '/', trim( (string) $line ) );
			$path = sanitize_text_field( $path );
			$path = ltrim( $path, '/' );

			// Remove any relative traversal attempts (../ or ./).
			$path = (string) preg_replace( '#(\.{1,2}/)+#', '', $path );
			$path = trim( $path );

			if ( '' === $path || '.' === $path || '..' === $path ) {
				continue;
			}

			// Avoid duplicating forced backup dir entry in custom list.
			if ( 0 === strcasecmp( rtrim( $path, '/' ) . '/', $forced ) ) {
				continue;
			}

			if ( ! in_array( $path, $clean, true ) ) {
				$clean[] = $path;
			}
		}

		return implode( "\n", $clean );
	}

	/**
	 * Return all active exclusion paths including the force-excluded backup directory.
	 *
	 * @param array<string, mixed>|null $settings Optional settings array.
	 * @return array<int, string>
	 */
	public static function get_effective_exclusions( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::get_settings();
		}

		$list   = array( SWV_BACKUP_DIR_NAME . '/' );
		$custom = isset( $settings['custom_exclusions'] ) ? (string) $settings['custom_exclusions'] : '';

		if ( '' !== $custom ) {
			$lines = preg_split( '/\r\n|\r|\n/', $custom );
			if ( is_array( $lines ) ) {
				foreach ( $lines as $line ) {
					$line = trim( $line );
					if ( '' !== $line && ! in_array( $line, $list, true ) ) {
						$list[] = $line;
					}
				}
			}
		}

		return $list;
	}

	/**
	 * Convert checkbox/AJAX string representations safely to boolean.
	 *
	 * @param mixed $value Raw input value.
	 * @return bool
	 */
	private static function to_bool( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}

		$normalized = strtolower( trim( (string) $value ) );
		return in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Seed default plugin settings if swv_settings does not yet exist.
	 *
	 * @return void
	 */
	private static function seed_default_settings() {
		if ( false === get_option( self::OPTION_SETTINGS, false ) ) {
			add_option( self::OPTION_SETTINGS, self::get_default_settings(), '', false );
		}
	}

	/**
	 * Unschedule all known and dynamically discovered swv_* WP-Cron hooks.
	 *
	 * @return void
	 */
	public static function clear_scheduled_events() {
		$hooks = array_fill_keys( self::CRON_HOOKS, true );

		if ( function_exists( '_get_cron_array' ) ) {
			$crons = _get_cron_array();

			if ( is_array( $crons ) ) {
				foreach ( $crons as $events ) {
					if ( ! is_array( $events ) ) {
						continue;
					}

					foreach ( array_keys( $events ) as $hook_name ) {
						if ( 0 === strpos( $hook_name, 'swv_' ) ) {
							$hooks[ $hook_name ] = true;
						}
					}
				}
			}
		}

		foreach ( array_keys( $hooks ) as $hook_name ) {
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook_name );
			} else {
				wp_clear_scheduled_hook( $hook_name );
			}
		}
	}
}
