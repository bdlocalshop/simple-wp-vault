<?php
/**
 * Protected file logger for Simple WP Vault.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes bounded, secret-redacted activity logs inside the protected backup directory.
 */
class SWV_Logger {

	/**
	 * Maximum log file size in bytes before rotation (~2 MB).
	 *
	 * @var int
	 */
	const MAX_LOG_SIZE = 2097152;

	/**
	 * Log subdirectory name inside the backup directory.
	 *
	 * @var string
	 */
	const LOG_DIR_NAME = 'logs';

	/**
	 * Log filename.
	 *
	 * @var string
	 */
	const LOG_FILE_NAME = 'swv.log';

	/**
	 * Allowed log levels.
	 *
	 * @var array<int, string>
	 */
	const ALLOWED_LEVELS = array( 'INFO', 'WARNING', 'ERROR' );

	/**
	 * Return the normalized logs directory path.
	 *
	 * @return string
	 */
	public static function get_log_dir() {
		return untrailingslashit( wp_normalize_path( SWV_Storage::get_backup_dir() ) ) . '/' . self::LOG_DIR_NAME;
	}

	/**
	 * Return the normalized log file path.
	 *
	 * @return string
	 */
	public static function get_log_file() {
		return self::get_log_dir() . '/' . self::LOG_FILE_NAME;
	}

	/**
	 * Ensure the logs subdirectory exists and is protected from web access.
	 *
	 * @return bool True if directory exists, is writable, and hardened.
	 */
	public static function ensure_log_dir() {
		$log_dir = self::get_log_dir();

		if ( ! wp_mkdir_p( $log_dir ) || ! wp_is_writable( $log_dir ) ) {
			return false;
		}

		return SWV_Storage::protect_directory( $log_dir );
	}

	/**
	 * Write a timestamped entry to the plugin log file.
	 *
	 * @param string $message Log message (secrets are automatically redacted).
	 * @param string $level   Severity level: INFO, WARNING, or ERROR.
	 * @return bool True if written successfully.
	 */
	public static function log( $message, $level = 'INFO' ) {
		if ( ! self::ensure_log_dir() ) {
			return false;
		}

		$normalized_level = strtoupper( sanitize_text_field( (string) $level ) );
		if ( ! in_array( $normalized_level, self::ALLOWED_LEVELS, true ) ) {
			$normalized_level = 'INFO';
		}

		$clean_message = self::redact_secrets( (string) $message );
		$clean_message = trim( (string) preg_replace( '/[\r\n]+/', ' ', $clean_message ) );

		if ( '' === $clean_message ) {
			return false;
		}

		$log_file = self::get_log_file();
		self::maybe_rotate( $log_file );

		$timestamp = self::get_timestamp();
		$line      = sprintf( "[%s] [%s] %s\n", $timestamp, $normalized_level, $clean_message );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $log_file, $line, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Retrieve the most recent log lines from the log file.
	 *
	 * @param int $limit Maximum number of recent lines to return.
	 * @return array<int, string> Recent log lines (oldest to newest).
	 */
	public static function get_recent_logs( $limit = 100 ) {
		$limit    = max( 1, min( 1000, absint( $limit ) ) );
		$log_file = self::get_log_file();

		if ( ! is_readable( $log_file ) ) {
			return array();
		}

		$size = filesize( $log_file );
		if ( false === $size || 0 === $size ) {
			return array();
		}

		// Read at most the trailing 256 KB to keep memory usage bounded.
		$read_bytes = min( $size, 262144 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $log_file, 'rb' );
		if ( false === $handle ) {
			return array();
		}

		if ( $size > $read_bytes ) {
			fseek( $handle, -$read_bytes, SEEK_END );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$content = fread( $handle, $read_bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( false === $content || '' === $content ) {
			return array();
		}

		$lines = preg_split( '/\r\n|\r|\n/', trim( $content ) );
		if ( ! is_array( $lines ) ) {
			return array();
		}

		// Drop the potentially truncated first line when reading from a mid-file offset.
		if ( $size > $read_bytes && count( $lines ) > 1 ) {
			array_shift( $lines );
		}

		$lines = array_values( array_filter( $lines, 'strlen' ) );

		if ( count( $lines ) > $limit ) {
			$lines = array_slice( $lines, -$limit );
		}

		return $lines;
	}

	/**
	 * Truncate the active log file (and remove rotated backup log if present).
	 *
	 * @return bool True on success.
	 */
	public static function clear_logs() {
		$log_file     = self::get_log_file();
		$rotated_file = $log_file . '.1';

		if ( file_exists( $rotated_file ) && ! is_link( $rotated_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $rotated_file );
		}

		if ( ! file_exists( $log_file ) ) {
			return true;
		}

		if ( ! wp_is_writable( $log_file ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $log_file, '', LOCK_EX );
	}

	/**
	 * Rotate the log file when it exceeds MAX_LOG_SIZE.
	 *
	 * @param string $log_file Active log file path.
	 * @return void
	 */
	private static function maybe_rotate( $log_file ) {
		clearstatcache( true, $log_file );

		if ( ! file_exists( $log_file ) ) {
			return;
		}

		$size = filesize( $log_file );
		if ( false === $size || $size < self::MAX_LOG_SIZE ) {
			return;
		}

		$rotated_file = $log_file . '.1';

		if ( file_exists( $rotated_file ) && ! is_link( $rotated_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $rotated_file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $log_file, $rotated_file ) ) {
			// Fallback to truncating in place if rename fails (e.g., Windows file lock).
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $log_file, '', LOCK_EX );
		}
	}

	/**
	 * Format the current timestamp using the WordPress site timezone.
	 *
	 * @return string
	 */
	private static function get_timestamp() {
		if ( function_exists( 'wp_date' ) ) {
			return wp_date( 'Y-m-d H:i:s' );
		}

		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Redact sensitive credentials and tokens before writing to logs.
	 *
	 * @param string $message Raw log message.
	 * @return string
	 */
	private static function redact_secrets( $message ) {
		$patterns = array(
			'/(client_secret["\']?\s*[:=]\s*["\']?)([^"\'\s,&]+)/i',
			'/(access_token["\']?\s*[:=]\s*["\']?)([^"\'\s,&]+)/i',
			'/(refresh_token["\']?\s*[:=]\s*["\']?)([^"\'\s,&]+)/i',
			'/(Authorization:\s*Bearer\s+)([^\s]+)/i',
		);

		foreach ( $patterns as $pattern ) {
			$message = (string) preg_replace( $pattern, '$1[REDACTED]', $message );
		}

		return $message;
	}
}
