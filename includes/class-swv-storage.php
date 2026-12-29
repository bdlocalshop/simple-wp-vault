<?php
/**
 * Local backup directory management and security hardening.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Centralizes backup directory paths, protection files, and environment checks.
 */
class SWV_Storage {

	/**
	 * Return the primary backup directory path inside wp-content/.
	 *
	 * @return string Normalized path without trailing slash.
	 */
	public static function get_primary_backup_dir() {
		$content_dir = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );

		return $content_dir . '/' . SWV_BACKUP_DIR_NAME;
	}

	/**
	 * Return the fallback backup directory path inside wp-content/uploads/.
	 *
	 * @return string Normalized path without trailing slash.
	 */
	public static function get_fallback_backup_dir() {
		$uploads = wp_upload_dir( null, false );
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : WP_CONTENT_DIR . '/uploads';

		return untrailingslashit( wp_normalize_path( $basedir ) ) . '/' . SWV_BACKUP_DIR_NAME;
	}

	/**
	 * Return the active backup directory path.
	 *
	 * Prefers wp-content/swv-backups/ and falls back to wp-content/uploads/swv-backups/
	 * when the primary location cannot be written.
	 *
	 * @return string Normalized path without trailing slash.
	 */
	public static function get_backup_dir() {
		$primary  = self::get_primary_backup_dir();
		$fallback = self::get_fallback_backup_dir();

		if ( is_dir( $primary ) && wp_is_writable( $primary ) ) {
			return $primary;
		}

		if ( is_dir( $fallback ) && wp_is_writable( $fallback ) ) {
			return $fallback;
		}

		if ( wp_is_writable( wp_normalize_path( WP_CONTENT_DIR ) ) ) {
			return $primary;
		}

		return $fallback;
	}

	/**
	 * Build a safe absolute path inside the active backup directory.
	 *
	 * @param string $filename Optional filename to append (sanitized with basename).
	 * @return string Normalized absolute path.
	 */
	public static function get_backup_path( $filename = '' ) {
		$dir = self::get_backup_dir();

		if ( '' === $filename ) {
			return $dir;
		}

		return $dir . '/' . basename( $filename );
	}

	/**
	 * Check whether the active backup directory is using the uploads fallback location.
	 *
	 * @return bool
	 */
	public static function is_using_fallback_dir() {
		return self::get_backup_dir() === self::get_fallback_backup_dir();
	}

	/**
	 * Check whether the active backup directory exists and is writable.
	 *
	 * @return bool
	 */
	public static function is_backup_dir_writable() {
		$dir = self::get_backup_dir();

		return is_dir( $dir ) && wp_is_writable( $dir );
	}

	/**
	 * Check whether all required directory protection files exist.
	 *
	 * @param string $dir Optional directory path to check.
	 * @return bool
	 */
	public static function is_backup_dir_protected( $dir = '' ) {
		if ( '' === $dir ) {
			$dir = self::get_backup_dir();
		}

		$dir = untrailingslashit( wp_normalize_path( $dir ) );

		$files = array(
			'.htaccess',
			'web.config',
			'index.php',
		);

		foreach ( $files as $file ) {
			if ( ! file_exists( $dir . '/' . $file ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Create the backup directory (with uploads fallback) and apply hardening files.
	 *
	 * @return array<string, mixed> Result details with success, path, is_fallback, and message.
	 */
	public static function ensure_backup_dir() {
		$primary     = self::get_primary_backup_dir();
		$fallback    = self::get_fallback_backup_dir();
		$target_dir  = '';
		$is_fallback = false;

		if ( wp_mkdir_p( $primary ) && wp_is_writable( $primary ) ) {
			$target_dir = $primary;
		} elseif ( wp_mkdir_p( $fallback ) && wp_is_writable( $fallback ) ) {
			$target_dir  = $fallback;
			$is_fallback = true;
		}

		if ( '' === $target_dir ) {
			return array(
				'success'     => false,
				'path'        => $primary,
				'is_fallback' => false,
				'message'     => __( 'Unable to create a writable backup directory in wp-content/ or wp-content/uploads/.', 'simple-wp-vault' ),
			);
		}

		$hardened = self::protect_directory( $target_dir );

		return array(
			'success'     => $hardened,
			'path'        => $target_dir,
			'is_fallback' => $is_fallback,
			'message'     => $hardened
				? __( 'Backup directory is ready and protected.', 'simple-wp-vault' )
				: __( 'Backup directory was created, but one or more protection files could not be written.', 'simple-wp-vault' ),
		);
	}

	/**
	 * Write .htaccess, web.config, and index.php protection files to a directory.
	 *
	 * @param string $dir Normalized directory path.
	 * @return bool True if all protection files exist after writing.
	 */
	public static function protect_directory( $dir ) {
		$dir = untrailingslashit( wp_normalize_path( $dir ) );

		if ( ! is_dir( $dir ) || ! wp_is_writable( $dir ) ) {
			return false;
		}

		$files = array(
			'.htaccess'  => self::get_htaccess_content(),
			'web.config' => self::get_web_config_content(),
			'index.php'  => "<?php\n// Silence is golden.\n",
		);

		$all_ok = true;

		foreach ( $files as $filename => $content ) {
			$filepath = $dir . '/' . $filename;

			if ( file_exists( $filepath ) ) {
				continue;
			}

			if ( ! self::write_file_safe( $filepath, $content ) ) {
				$all_ok = false;
			}
		}

		return $all_ok;
	}

	/**
	 * Collect server and storage status metrics for the admin environment check banner.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_environment_status() {
		$backup_dir = self::get_backup_dir();
		$exists     = is_dir( $backup_dir );
		$writable   = $exists && wp_is_writable( $backup_dir );

		return array(
			'php_version' => array(
				'value' => PHP_VERSION,
				'ok'    => version_compare( PHP_VERSION, '7.4', '>=' ),
			),
			'zip_archive' => array(
				'available' => class_exists( 'ZipArchive' ),
			),
			'gzopen'      => array(
				'available' => function_exists( 'gzopen' ),
			),
			'curl'        => array(
				'available' => function_exists( 'curl_init' ),
			),
			'backup_dir'  => array(
				'path'        => $backup_dir,
				'exists'      => $exists,
				'writable'    => $writable,
				'is_fallback' => self::is_using_fallback_dir(),
				'protected'   => $exists ? self::is_backup_dir_protected( $backup_dir ) : false,
			),
		);
	}

	/**
	 * Write content to a file inside a writable directory with an exclusive lock.
	 *
	 * @param string $filepath Absolute target file path.
	 * @param string $content  File content.
	 * @return bool
	 */
	private static function write_file_safe( $filepath, $content ) {
		$parent = dirname( $filepath );

		if ( ! is_dir( $parent ) || ! wp_is_writable( $parent ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $filepath, $content, LOCK_EX );
	}

	/**
	 * Return Apache .htaccess protection rules (compatible with Apache 2.2 and 2.4).
	 *
	 * @return string
	 */
	private static function get_htaccess_content() {
		return implode(
			"\n",
			array(
				'# Simple WP Vault - Deny direct web access to backup files.',
				'Options -Indexes',
				'',
				'<IfModule mod_authz_core.c>',
				'    Require all denied',
				'</IfModule>',
				'<IfModule !mod_authz_core.c>',
				'    Order allow,deny',
				'    Deny from all',
				'</IfModule>',
				'',
			)
		);
	}

	/**
	 * Return IIS web.config protection rules.
	 *
	 * @return string
	 */
	private static function get_web_config_content() {
		return implode(
			"\n",
			array(
				'<?xml version="1.0" encoding="UTF-8"?>',
				'<configuration>',
				'    <system.webServer>',
				'        <directoryBrowse enabled="false" />',
				'        <security>',
				'            <authorization>',
				'                <remove users="*" roles="" verbs="" />',
				'                <add accessType="Deny" users="*" />',
				'            </authorization>',
				'        </security>',
				'    </system.webServer>',
				'</configuration>',
				'',
			)
		);
	}
}
