<?php
/**
 * WP-Cron scheduler for Simple WP Vault.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers custom cron intervals, schedules events in the site timezone,
 * and handles scheduled backup, Google Drive upload, and retention events.
 */
class SWV_Scheduler {

	/**
	 * Cron hook for automated backups.
	 *
	 * @var string
	 */
	const HOOK_BACKUP = 'swv_scheduled_backup_event';

	/**
	 * Cron hook for continuing multi-step scheduled backups.
	 *
	 * @var string
	 */
	const HOOK_CONTINUE = 'swv_continue_backup_event';

	/**
	 * Cron hook for scheduled Google Drive uploads.
	 *
	 * @var string
	 */
	const HOOK_GDRIVE = 'swv_scheduled_gdrive_upload_event';

	/**
	 * Cron hook for continuing multi-step Google Drive uploads.
	 *
	 * @var string
	 */
	const HOOK_GDRIVE_CONTINUE = 'swv_continue_gdrive_upload_event';

	/**
	 * Cron hook for local-only retention cleanup.
	 *
	 * @var string
	 */
	const HOOK_CLEANUP = 'swv_local_retention_cleanup_event';

	/**
	 * Register cron schedules filter and event handler hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'cron_schedules', array( $this, 'register_intervals' ) );
		add_action( self::HOOK_BACKUP, array( $this, 'handle_scheduled_backup' ) );
		add_action( self::HOOK_CONTINUE, array( $this, 'handle_continue_backup' ), 10, 1 );
		add_action( self::HOOK_GDRIVE, array( $this, 'handle_scheduled_gdrive_upload' ) );
		add_action( self::HOOK_GDRIVE_CONTINUE, array( $this, 'handle_continue_gdrive_upload' ), 10, 1 );
		add_action( self::HOOK_CLEANUP, array( $this, 'handle_local_retention_cleanup' ) );
	}

	/**
	 * Add custom weekly and monthly recurrence intervals.
	 *
	 * @param array<string, array<string, mixed>> $schedules Existing cron schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_intervals( $schedules ) {
		if ( ! isset( $schedules['swv_weekly'] ) ) {
			$schedules['swv_weekly'] = array(
				'interval' => defined( 'WEEK_IN_SECONDS' ) ? WEEK_IN_SECONDS : 604800,
				'display'  => __( 'Once Weekly (Simple WP Vault)', 'simple-wp-vault' ),
			);
		}

		if ( ! isset( $schedules['swv_monthly'] ) ) {
			$schedules['swv_monthly'] = array(
				'interval' => ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ) * 30,
				'display'  => __( 'Once Monthly (Simple WP Vault)', 'simple-wp-vault' ),
			);
		}

		return $schedules;
	}

	/**
	 * Run a scheduled backup automatically via SWV_Backup_Engine.
	 *
	 * @return void
	 */
	public function handle_scheduled_backup() {
		SWV_Backup_Engine::run_scheduled_backup();
	}

	/**
	 * Continue an in-progress scheduled backup in a fresh WP-Cron tick.
	 *
	 * @param string $backup_id Backup job identifier.
	 * @return void
	 */
	public function handle_continue_backup( $backup_id = '' ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( ! SWV_Backup_Engine::is_valid_backup_id( $backup_id ) ) {
			return;
		}

		SWV_Backup_Engine::run_scheduled_backup( $backup_id );
	}

	/**
	 * Run a scheduled Google Drive upload automatically via SWV_GDrive_Uploader.
	 *
	 * @return void
	 */
	public function handle_scheduled_gdrive_upload() {
		$settings = SWV_Activator::get_settings();
		if ( empty( $settings['gdrive_schedule_enabled'] ) ) {
			return;
		}

		SWV_GDrive_Uploader::run_scheduled_upload();
	}

	/**
	 * Continue an in-progress Google Drive upload in a fresh WP-Cron tick.
	 *
	 * @param string $backup_id Backup set ID.
	 * @return void
	 */
	public function handle_continue_gdrive_upload( $backup_id = '' ) {
		$backup_id = sanitize_text_field( (string) $backup_id );
		if ( ! SWV_Backup_Engine::is_valid_backup_id( $backup_id ) ) {
			return;
		}

		SWV_GDrive_Uploader::run_scheduled_upload( $backup_id );
	}

	/**
	 * Execute the local-only retention cleanup sweep.
	 *
	 * @return void
	 */
	public function handle_local_retention_cleanup() {
		$summary = SWV_Retention::cleanup( false );

		if ( ! empty( $summary['disabled'] ) ) {
			SWV_Logger::log( 'Scheduled retention cleanup skipped: local retention is disabled.', 'INFO' );
			return;
		}

		SWV_Logger::log(
			sprintf(
				'Scheduled local retention cleanup completed (deleted: %d, kept: %d, skipped: %d, errors: %d).',
				(int) $summary['deleted_count'],
				(int) $summary['kept_count'],
				(int) $summary['skipped_count'],
				count( $summary['errors'] )
			),
			empty( $summary['errors'] ) ? 'INFO' : 'WARNING'
		);
	}

	/**
	 * Clear and re-schedule all plugin WP-Cron events according to settings.
	 *
	 * @param array<string, mixed> $settings Sanitized plugin settings array.
	 * @return void
	 */
	public static function reschedule_all( array $settings ) {
		self::clear_all();

		$backup_frequency = isset( $settings['backup_frequency'] ) ? (string) $settings['backup_frequency'] : 'manual';
		$backup_time      = isset( $settings['backup_time'] ) ? (string) $settings['backup_time'] : '02:00';
		$backup_recur     = self::map_backup_recurrence( $backup_frequency );

		if ( '' !== $backup_recur ) {
			$timestamp = self::calculate_next_timestamp( $backup_time );
			wp_schedule_event( $timestamp, $backup_recur, self::HOOK_BACKUP );
		}

		$gdrive_enabled = ! empty( $settings['gdrive_schedule_enabled'] );
		$gdrive_freq    = isset( $settings['gdrive_upload_frequency'] ) ? (string) $settings['gdrive_upload_frequency'] : 'after_backup';
		$gdrive_time    = isset( $settings['gdrive_upload_time'] ) ? (string) $settings['gdrive_upload_time'] : '03:00';

		if ( $gdrive_enabled ) {
			$gdrive_recur = self::map_gdrive_recurrence( $gdrive_freq );
			if ( '' !== $gdrive_recur ) {
				$timestamp = self::calculate_next_timestamp( $gdrive_time );
				wp_schedule_event( $timestamp, $gdrive_recur, self::HOOK_GDRIVE );
			}
		}

		if ( ! empty( $settings['local_retention_enabled'] ) ) {
			$cleanup_time = ( '' !== $backup_recur ) ? self::add_minutes_to_time( $backup_time, 30 ) : '03:30';
			$timestamp    = self::calculate_next_timestamp( $cleanup_time );
			wp_schedule_event( $timestamp, 'daily', self::HOOK_CLEANUP );
		}
	}

	/**
	 * Unschedule all WP-Cron events managed by SWV_Scheduler.
	 *
	 * @return void
	 */
	public static function clear_all() {
		$hooks = array(
			self::HOOK_BACKUP,
			self::HOOK_CONTINUE,
			self::HOOK_GDRIVE,
			self::HOOK_GDRIVE_CONTINUE,
			self::HOOK_CLEANUP,
		);

		foreach ( $hooks as $hook ) {
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook );
			} else {
				wp_clear_scheduled_hook( $hook );
			}
		}
	}

	/**
	 * Return formatted next run timestamps in the WordPress site timezone.
	 *
	 * @param array<string, mixed>|null $settings Optional settings array for display context.
	 * @return array<string, mixed>
	 */
	public static function get_next_runs( $settings = null ) {
		if ( null === $settings ) {
			$settings = SWV_Activator::get_settings();
		}

		$tz       = self::get_site_timezone();
		$tz_label = self::get_timezone_label( $tz );

		$backup_ts  = wp_next_scheduled( self::HOOK_BACKUP );
		$gdrive_ts  = wp_next_scheduled( self::HOOK_GDRIVE );
		$cleanup_ts = wp_next_scheduled( self::HOOK_CLEANUP );

		$gdrive_label = __( 'Not scheduled', 'simple-wp-vault' );
		if ( false !== $gdrive_ts ) {
			$gdrive_label = self::format_timestamp( $gdrive_ts, $tz );
		} elseif ( ! empty( $settings['gdrive_schedule_enabled'] ) && isset( $settings['gdrive_upload_frequency'] ) && 'after_backup' === $settings['gdrive_upload_frequency'] ) {
			$gdrive_label = __( 'Runs automatically after each backup', 'simple-wp-vault' );
		}

		$cleanup_label = ( false !== $cleanup_ts )
			? self::format_timestamp( $cleanup_ts, $tz )
			: ( empty( $settings['local_retention_enabled'] ) ? __( 'Disabled', 'simple-wp-vault' ) : __( 'Not scheduled', 'simple-wp-vault' ) );

		return array(
			'timezone'          => $tz_label,
			'backup'            => array(
				'timestamp' => false !== $backup_ts ? (int) $backup_ts : 0,
				'formatted' => false !== $backup_ts ? self::format_timestamp( $backup_ts, $tz ) : __( 'Not scheduled (Manual only)', 'simple-wp-vault' ),
			),
			'gdrive_upload'     => array(
				'timestamp' => false !== $gdrive_ts ? (int) $gdrive_ts : 0,
				'formatted' => $gdrive_label,
			),
			'retention_cleanup' => array(
				'timestamp' => false !== $cleanup_ts ? (int) $cleanup_ts : 0,
				'formatted' => $cleanup_label,
			),
		);
	}

	/**
	 * Calculate the next UTC Unix timestamp for a given HH:MM time in the site timezone.
	 *
	 * @param string $time_hhmm 24-hour time string (HH:MM).
	 * @return int UTC Unix timestamp.
	 */
	public static function calculate_next_timestamp( $time_hhmm ) {
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time_hhmm, $matches ) ) {
			$hour   = 2;
			$minute = 0;
		} else {
			$hour   = (int) $matches[1];
			$minute = (int) $matches[2];
		}

		$tz     = self::get_site_timezone();
		$now    = new DateTimeImmutable( 'now', $tz );
		$target = $now->setTime( $hour, $minute, 0 );

		// If the target time has already passed (or is within the next 60s), schedule tomorrow.
		if ( $target->getTimestamp() <= ( $now->getTimestamp() + 60 ) ) {
			$target = $target->modify( '+1 day' );
		}

		return $target->getTimestamp();
	}

	/**
	 * Get the WordPress site DateTimeZone safely.
	 *
	 * @return DateTimeZone
	 */
	public static function get_site_timezone() {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}

		return new DateTimeZone( 'UTC' );
	}

	/**
	 * Return a readable timezone label matching WordPress General Settings.
	 *
	 * @param DateTimeZone $tz Timezone object.
	 * @return string
	 */
	private static function get_timezone_label( DateTimeZone $tz ) {
		if ( function_exists( 'wp_timezone_string' ) ) {
			$str = wp_timezone_string();
			if ( '' !== $str ) {
				return $str;
			}
		}

		return $tz->getName();
	}

	/**
	 * Format a UTC timestamp in the WordPress site timezone.
	 *
	 * @param int          $timestamp UTC Unix timestamp.
	 * @param DateTimeZone $tz        Site timezone.
	 * @return string
	 */
	private static function format_timestamp( $timestamp, DateTimeZone $tz ) {
		if ( function_exists( 'wp_date' ) ) {
			return wp_date( 'Y-m-d H:i', (int) $timestamp, $tz );
		}

		$dt = new DateTimeImmutable( '@' . (int) $timestamp );
		return $dt->setTimezone( $tz )->format( 'Y-m-d H:i' );
	}

	/**
	 * Map backup frequency setting to WP-Cron recurrence key.
	 *
	 * @param string $frequency Setting value.
	 * @return string Recurrence key or empty string for manual.
	 */
	private static function map_backup_recurrence( $frequency ) {
		switch ( $frequency ) {
			case 'daily':
				return 'daily';
			case 'weekly':
				return 'swv_weekly';
			case 'monthly':
				return 'swv_monthly';
			default:
				return '';
		}
	}

	/**
	 * Map Google Drive upload frequency setting to WP-Cron recurrence key.
	 *
	 * @param string $frequency Setting value.
	 * @return string Recurrence key or empty string when not cron-based.
	 */
	private static function map_gdrive_recurrence( $frequency ) {
		switch ( $frequency ) {
			case 'daily':
				return 'daily';
			case 'weekly':
				return 'swv_weekly';
			default:
				return '';
		}
	}

	/**
	 * Add minutes to a 24-hour HH:MM time string (wrapping around midnight).
	 *
	 * @param string $time_hhmm Base time (HH:MM).
	 * @param int    $minutes   Minutes to add.
	 * @return string New HH:MM string.
	 */
	private static function add_minutes_to_time( $time_hhmm, $minutes ) {
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time_hhmm, $matches ) ) {
			return '03:30';
		}

		$total = ( (int) $matches[1] * 60 ) + (int) $matches[2] + (int) $minutes;
		$total = ( $total % 1440 + 1440 ) % 1440;

		return sprintf( '%02d:%02d', (int) floor( $total / 60 ), $total % 60 );
	}
}
