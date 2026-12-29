<?php
/**
 * Local-only backup retention cleaner for Simple WP Vault.
 *
 * IMPORTANT: Retention cleanup applies strictly to local server storage.
 * Remote backups stored on Google Drive are NEVER deleted by this plugin.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scans the local backup directory and removes the oldest completed backup sets
 * exceeding the configured retention count.
 */
class SWV_Retention {

	/**
	 * Run local-only retention cleanup.
	 *
	 * @param bool $force When true, enforces local_keep_count even if auto-retention toggle is disabled.
	 * @return array<string, mixed> Summary with deleted_count, kept_count, skipped_count, deleted_ids, errors, message.
	 */
	public static function cleanup( $force = false ) {
		$settings   = SWV_Activator::get_settings();
		$enabled    = ! empty( $settings['local_retention_enabled'] );
		$keep_count = max( 1, min( 100, isset( $settings['local_keep_count'] ) ? absint( $settings['local_keep_count'] ) : 5 ) );

		$summary = array(
			'deleted_count' => 0,
			'kept_count'    => 0,
			'skipped_count' => 0,
			'deleted_ids'   => array(),
			'errors'        => array(),
			'disabled'      => false,
			'message'       => '',
		);

		if ( ! $force && ! $enabled ) {
			$summary['disabled'] = true;
			$summary['message']  = __( 'Local retention cleanup is currently disabled in Schedule settings.', 'simple-wp-vault' );
			return $summary;
		}

		$backup_dir = SWV_Storage::get_backup_dir();
		$base_real  = realpath( $backup_dir );

		if ( false === $base_real || ! is_dir( $base_real ) ) {
			$summary['message'] = __( 'Backup directory does not exist yet; nothing to clean up.', 'simple-wp-vault' );
			return $summary;
		}

		$base_real = untrailingslashit( wp_normalize_path( $base_real ) );
		$scan      = self::scan_backup_sets( $base_real );

		$complete_sets            = $scan['complete'];
		$summary['skipped_count'] = count( $scan['skipped'] );

		// Sort newest first so we keep the most recent $keep_count backup sets.
		usort(
			$complete_sets,
			static function ( $a, $b ) {
				if ( $a['timestamp'] === $b['timestamp'] ) {
					return strcmp( $b['id'], $a['id'] );
				}
				return ( $a['timestamp'] > $b['timestamp'] ) ? -1 : 1;
			}
		);

		$total_complete = count( $complete_sets );

		if ( $total_complete <= $keep_count ) {
			$summary['kept_count'] = $total_complete;
			$summary['message']    = sprintf(
				/* translators: 1: number of kept backup sets, 2: retention limit */
				__( 'No old local backups needed removal (%1$d complete found, keeping up to %2$d).', 'simple-wp-vault' ),
				$total_complete,
				$keep_count
			);
			return $summary;
		}

		$sets_to_keep   = array_slice( $complete_sets, 0, $keep_count );
		$sets_to_delete = array_slice( $complete_sets, $keep_count );

		$summary['kept_count'] = count( $sets_to_keep );

		foreach ( $sets_to_delete as $set ) {
			$result = self::delete_directory_strictly( $set['path'], $base_real );

			if ( true === $result ) {
				$summary['deleted_count']++;
				$summary['deleted_ids'][] = $set['id'];
				SWV_Logger::log(
					sprintf( 'Retention cleanup deleted local backup set: %s (Google Drive copies are untouched).', $set['id'] ),
					'INFO'
				);
			} else {
				$error_msg           = sprintf(
					/* translators: 1: backup ID, 2: error detail */
					__( 'Failed to delete backup set %1$s: %2$s', 'simple-wp-vault' ),
					$set['id'],
					$result
				);
				$summary['errors'][] = $error_msg;
				SWV_Logger::log( $error_msg, 'ERROR' );
			}
		}

		$summary['message'] = sprintf(
			/* translators: 1: deleted count, 2: kept count, 3: skipped count */
			__( 'Local cleanup finished: %1$d deleted, %2$d kept, %3$d skipped (in progress or incomplete). Google Drive backups are never deleted.', 'simple-wp-vault' ),
			$summary['deleted_count'],
			$summary['kept_count'],
			$summary['skipped_count']
		);

		return $summary;
	}

	/**
	 * Scan the local backup directory for complete and skipped backup sets.
	 *
	 * @param string $base_real Normalized realpath of the backup directory.
	 * @return array{complete: array<int, array<string, mixed>>, skipped: array<int, string>}
	 */
	public static function scan_backup_sets( $base_real ) {
		$complete = array();
		$skipped  = array();

		$entries = scandir( $base_real );
		if ( ! is_array( $entries ) ) {
			return array(
				'complete' => $complete,
				'skipped'  => $skipped,
			);
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry || SWV_Logger::LOG_DIR_NAME === $entry ) {
				continue;
			}

			$full_path = $base_real . '/' . $entry;

			// Ignore regular files (such as .htaccess, web.config, index.php) and symlinks.
			if ( is_link( $full_path ) || ! is_dir( $full_path ) ) {
				continue;
			}

			// Match expected backup set directory naming (swv-backup-YYYYMMDD-HHMMSS-<hash>).
			if ( ! preg_match( '/^swv-backup-(\d{8})-(\d{6})-[a-zA-Z0-9_-]+$/', $entry, $matches ) ) {
				continue;
			}

			$real_entry = realpath( $full_path );
			if ( false === $real_entry || ! self::is_strictly_inside( $real_entry, $base_real ) ) {
				$skipped[] = $entry;
				continue;
			}

			// Skip any backup set with an active lock file.
			if ( file_exists( $full_path . '/.lock' ) || file_exists( $full_path . '/backup.lock' ) ) {
				$skipped[] = $entry;
				continue;
			}

			// Require a valid manifest.json whose status is explicitly "complete".
			$manifest_file = $full_path . '/manifest.json';
			if ( ! is_readable( $manifest_file ) ) {
				$skipped[] = $entry;
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw_manifest = file_get_contents( $manifest_file );
			$manifest     = is_string( $raw_manifest ) ? json_decode( $raw_manifest, true ) : null;

			if ( ! is_array( $manifest ) ) {
				$skipped[] = $entry;
				continue;
			}

			$status = isset( $manifest['status'] ) ? strtolower( (string) $manifest['status'] ) : '';
			if ( 'complete' !== $status ) {
				$skipped[] = $entry;
				continue;
			}

			$timestamp = self::resolve_set_timestamp( $manifest, $matches[1], $matches[2], $full_path );

			$complete[] = array(
				'id'        => $entry,
				'path'      => $full_path,
				'timestamp' => $timestamp,
			);
		}

		return array(
			'complete' => $complete,
			'skipped'  => $skipped,
		);
	}

	/**
	 * Determine the Unix timestamp for sorting a backup set.
	 *
	 * @param array<string, mixed> $manifest  Decoded manifest data.
	 * @param string               $date_part YYYYMMDD from directory name.
	 * @param string               $time_part HHMMSS from directory name.
	 * @param string               $full_path Directory path.
	 * @return int
	 */
	private static function resolve_set_timestamp( array $manifest, $date_part, $time_part, $full_path ) {
		if ( ! empty( $manifest['created_at'] ) ) {
			$parsed = strtotime( (string) $manifest['created_at'] );
			if ( false !== $parsed ) {
				return (int) $parsed;
			}
		}

		if ( isset( $manifest['timestamp'] ) && is_numeric( $manifest['timestamp'] ) ) {
			return (int) $manifest['timestamp'];
		}

		$from_name = DateTimeImmutable::createFromFormat( 'YmdHis', $date_part . $time_part, new DateTimeZone( 'UTC' ) );
		if ( false !== $from_name ) {
			return $from_name->getTimestamp();
		}

		$mtime = filemtime( $full_path );
		return false !== $mtime ? (int) $mtime : 0;
	}

	/**
	 * Verify that $candidate path is strictly inside $base_real (not equal to it).
	 *
	 * @param string $candidate Path returned by realpath().
	 * @param string $base_real Base directory path returned by realpath().
	 * @return bool
	 */
	public static function is_strictly_inside( $candidate, $base_real ) {
		$candidate = untrailingslashit( wp_normalize_path( $candidate ) );
		$base_real = untrailingslashit( wp_normalize_path( $base_real ) );

		if ( '' === $base_real || '' === $candidate || $candidate === $base_real ) {
			return false;
		}

		$base_prefix = $base_real . '/';

		// Windows filesystems are case-insensitive.
		if ( 0 === stripos( PHP_OS, 'WIN' ) ) {
			return 0 === stripos( $candidate, $base_prefix );
		}

		return 0 === strpos( $candidate, $base_prefix );
	}

	/**
	 * Recursively delete a backup directory after strict realpath containment checks.
	 *
	 * @param string $dir_path  Target backup directory path.
	 * @param string $base_real Normalized realpath of the backup root directory.
	 * @return true|string True on success, or an error message string on failure.
	 */
	private static function delete_directory_strictly( $dir_path, $base_real ) {
		$real_dir = realpath( $dir_path );

		if ( false === $real_dir || is_link( $dir_path ) ) {
			return __( 'Target path is invalid or a symbolic link.', 'simple-wp-vault' );
		}

		if ( ! self::is_strictly_inside( $real_dir, $base_real ) ) {
			return __( 'Blocked deletion outside the protected backup directory.', 'simple-wp-vault' );
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real_dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			$item_path = $item->getPathname();
			$item_real = realpath( $item_path );

			if ( $item->isLink() || false === $item_real || ! self::is_strictly_inside( $item_real, $base_real ) ) {
				return __( 'Encountered an unsafe path or symbolic link inside backup set.', 'simple-wp-vault' );
			}

			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				if ( ! @rmdir( $item_real ) ) {
					return __( 'Could not remove subdirectory.', 'simple-wp-vault' );
				}
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				if ( ! @unlink( $item_real ) ) {
					return __( 'Could not remove file.', 'simple-wp-vault' );
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		if ( ! @rmdir( $real_dir ) ) {
			return __( 'Could not remove backup set directory.', 'simple-wp-vault' );
		}

		return true;
	}
}
