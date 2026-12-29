<?php
/**
 * One-click restore orchestrator for Simple WP Vault.
 *
 * Restores wp-content-part-N.zip archives and database.sql(.gz) from a local backup set,
 * automatically detecting domain/URL changes and running serialization-safe search-and-replace.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates init -> extract_files -> import_db -> replace_urls -> finalize.
 */
class SWV_Restore_Engine {

	/**
	 * Restore state file stored at the root of the protected backup directory.
	 *
	 * @var string
	 */
	const STATE_FILE = 'restore-state.json';

	/**
	 * Restore lock file stored at the root of the protected backup directory.
	 *
	 * @var string
	 */
	const LOCK_FILE = 'restore.lock';

	/**
	 * Maximum zip entries extracted per AJAX step.
	 *
	 * @var int
	 */
	const MAX_ZIP_ENTRIES_PER_STEP = 150;

	/**
	 * Maximum wall-clock seconds spent extracting zip entries per step.
	 *
	 * @var int
	 */
	const MAX_SECONDS_PER_STEP = 10;

	/**
	 * Return path to restore-state.json inside the backup root directory.
	 *
	 * @return string
	 */
	public static function get_state_path() {
		return untrailingslashit( wp_normalize_path( SWV_Storage::get_backup_dir() ) ) . '/' . self::STATE_FILE;
	}

	/**
	 * Return path to restore.lock inside the backup root directory.
	 *
	 * @return string
	 */
	public static function get_lock_path() {
		return untrailingslashit( wp_normalize_path( SWV_Storage::get_backup_dir() ) ) . '/' . self::LOCK_FILE;
	}

	/**
	 * Return current normalized site URL and home URL.
	 *
	 * @return array{site_url: string, home_url: string}
	 */
	public static function get_current_urls() {
		$site = function_exists( 'get_site_url' ) ? get_site_url() : ( function_exists( 'site_url' ) ? site_url() : '' );
		$home = function_exists( 'get_home_url' ) ? get_home_url() : ( function_exists( 'home_url' ) ? home_url() : $site );

		return array(
			'site_url' => rtrim( (string) $site, '/' ),
			'home_url' => rtrim( (string) $home, '/' ),
		);
	}

	/**
	 * Validate a local backup set before restoring and return URL/prefix preview metadata.
	 *
	 * @param string $backup_id Backup set ID.
	 * @return array<string, mixed>
	 */
	public static function validate_backup( $backup_id ) {
		global $wpdb;

		$job_dir = SWV_Backup_Engine::get_job_dir( $backup_id, true );
		if ( false === $job_dir ) {
			return array(
				'valid'   => false,
				'message' => __( 'Selected backup set was not found or failed path validation.', 'simple-wp-vault' ),
			);
		}

		$manifest_path = $job_dir . '/' . SWV_Backup_Engine::MANIFEST_FILE;
		if ( ! is_readable( $manifest_path ) ) {
			return array(
				'valid'   => false,
				'message' => __( 'Backup manifest.json is missing or unreadable.', 'simple-wp-vault' ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$manifest = json_decode( (string) file_get_contents( $manifest_path ), true );
		if ( ! is_array( $manifest ) || 'complete' !== strtolower( (string) ( $manifest['status'] ?? '' ) ) ) {
			return array(
				'valid'   => false,
				'message' => __( 'Only completed backup sets can be restored.', 'simple-wp-vault' ),
			);
		}

		$base_real = realpath( SWV_Storage::get_backup_dir() );
		if ( false === $base_real ) {
			return array(
				'valid'   => false,
				'message' => __( 'Backup root directory is unavailable.', 'simple-wp-vault' ),
			);
		}

		// Verify database dump file.
		$db_file = isset( $manifest['db_file'] ) ? basename( (string) $manifest['db_file'] ) : '';
		if ( '' === $db_file || 1 !== preg_match( '/^database\.sql(\.gz)?$/', $db_file ) ) {
			return array(
				'valid'   => false,
				'message' => __( 'Backup manifest does not specify a valid database archive.', 'simple-wp-vault' ),
			);
		}

		$db_path = $job_dir . '/' . $db_file;
		$db_real = realpath( $db_path );
		if ( false === $db_real || ! is_readable( $db_real ) || ! SWV_Retention::is_strictly_inside( $db_real, $base_real ) ) {
			return array(
				'valid'   => false,
				'message' => sprintf(
					/* translators: %s: database filename */
					__( 'Database archive %s is missing or unreadable.', 'simple-wp-vault' ),
					$db_file
				),
			);
		}

		if ( 'gz' === strtolower( pathinfo( $db_file, PATHINFO_EXTENSION ) ) && ! function_exists( 'gzopen' ) ) {
			return array(
				'valid'   => false,
				'message' => __( 'PHP zlib (gzopen) extension is required to restore database.sql.gz.', 'simple-wp-vault' ),
			);
		}

		// Verify all expected wp-content-part-N.zip archives.
		$parts = isset( $manifest['content_parts'] ) && is_array( $manifest['content_parts'] ) ? $manifest['content_parts'] : array();
		if ( ! empty( $parts ) && ! class_exists( 'ZipArchive' ) ) {
			return array(
				'valid'   => false,
				'message' => __( 'PHP ZipArchive extension is required to extract wp-content zip archives.', 'simple-wp-vault' ),
			);
		}

		$verified_parts = array();
		$total_entries  = 0;

		foreach ( $parts as $part ) {
			$part_file = isset( $part['file'] ) ? basename( (string) $part['file'] ) : '';
			if ( 1 !== preg_match( '/^wp-content-part-\d+\.zip$/', $part_file ) ) {
				return array(
					'valid'   => false,
					'message' => __( 'Backup manifest contains an invalid zip part filename.', 'simple-wp-vault' ),
				);
			}

			$part_path = $job_dir . '/' . $part_file;
			$part_real = realpath( $part_path );
			if ( false === $part_real || ! is_readable( $part_real ) || ! SWV_Retention::is_strictly_inside( $part_real, $base_real ) ) {
				return array(
					'valid'   => false,
					'message' => sprintf(
						/* translators: %s: zip part filename */
						__( 'Expected archive part %s is missing or unreadable.', 'simple-wp-vault' ),
						$part_file
					),
				);
			}

			$zip = new ZipArchive();
			if ( true !== $zip->open( $part_real ) ) {
				return array(
					'valid'   => false,
					'message' => sprintf(
						/* translators: %s: zip part filename */
						__( 'Archive part %s appears corrupted and could not be opened.', 'simple-wp-vault' ),
						$part_file
					),
				);
			}
			$total_entries += (int) $zip->numFiles;
			$zip->close();

			$verified_parts[] = $part_file;
		}

		$current_urls      = self::get_current_urls();
		$old_site_url      = rtrim( (string) ( $manifest['site_url'] ?? '' ), '/' );
		$old_home_url      = rtrim( (string) ( $manifest['home_url'] ?? $old_site_url ), '/' );
		$needs_url_replace = ( '' !== $old_site_url && $old_site_url !== $current_urls['site_url'] )
			|| ( '' !== $old_home_url && $old_home_url !== $current_urls['home_url'] );

		$backup_prefix        = isset( $manifest['table_prefix'] ) ? (string) $manifest['table_prefix'] : '';
		$current_prefix       = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_';
		$table_prefix_warning = '';

		if ( '' !== $backup_prefix && $backup_prefix !== $current_prefix ) {
			$table_prefix_warning = sprintf(
				/* translators: 1: backup table prefix, 2: current table prefix */
				__( 'Table prefix mismatch detected (backup: %1$s, current site: %2$s). Update $table_prefix in wp-config.php after restore if needed.', 'simple-wp-vault' ),
				$backup_prefix,
				$current_prefix
			);
		}

		return array(
			'valid'                => true,
			'backup_id'            => $backup_id,
			'job_dir'              => $job_dir,
			'manifest'             => $manifest,
			'db_file'              => $db_file,
			'db_path'              => wp_normalize_path( $db_real ),
			'db_size'              => (int) filesize( $db_real ),
			'content_parts'        => $verified_parts,
			'total_zip_entries'    => $total_entries,
			'old_site_url'         => $old_site_url,
			'old_home_url'         => $old_home_url,
			'new_site_url'         => $current_urls['site_url'],
			'new_home_url'         => $current_urls['home_url'],
			'needs_url_replace'    => $needs_url_replace,
			'backup_table_prefix'  => $backup_prefix,
			'current_table_prefix' => $current_prefix,
			'table_prefix_warning' => $table_prefix_warning,
		);
	}

	/**
	 * Initialize a new restore job and acquire restore.lock.
	 *
	 * @param string $backup_id Backup set ID to restore.
	 * @return array<string, mixed>
	 */
	public static function start_restore( $backup_id ) {
		if ( file_exists( self::get_lock_path() ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Another restore appears to be in progress. Please wait or click Cancel first.', 'simple-wp-vault' ),
			);
		}

		$check = self::validate_backup( $backup_id );
		if ( empty( $check['valid'] ) ) {
			return array(
				'error'   => true,
				'message' => $check['message'],
			);
		}

		// Acquire restore lock inside SWV_Storage::get_backup_dir().
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( self::get_lock_path(), gmdate( 'c' ), LOCK_EX ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Could not create restore.lock in backup directory.', 'simple-wp-vault' ),
			);
		}

		$active_plugins = get_option( 'active_plugins', array() );
		if ( ! is_array( $active_plugins ) ) {
			$active_plugins = array();
		}

		$state = array(
			'backup_id'             => $backup_id,
			'status'                => 'in_progress',
			'phase'                 => 'extract_files',
			'started_at'            => gmdate( 'c' ),
			'db_file'               => $check['db_file'],
			'db_size'               => $check['db_size'],
			'db_byte_offset'        => 0,
			'db_queries_executed'   => 0,
			'content_parts'         => $check['content_parts'],
			'current_part_index'    => 0,
			'zip_entry_index'       => 0,
			'total_zip_entries'     => $check['total_zip_entries'],
			'processed_zip_entries' => 0,
			'old_site_url'          => $check['old_site_url'],
			'old_home_url'          => $check['old_home_url'],
			'new_site_url'          => $check['new_site_url'],
			'new_home_url'          => $check['new_home_url'],
			'needs_url_replace'     => $check['needs_url_replace'],
			'url_replaced'          => false,
			'backup_table_prefix'   => $check['backup_table_prefix'],
			'current_table_prefix'  => $check['current_table_prefix'],
			'table_prefix_warning'  => $check['table_prefix_warning'],
			'saved_swv_settings'    => SWV_Activator::get_settings(),
			'saved_active_plugins'  => $active_plugins,
			'saved_plugin_basename' => defined( 'SWV_PLUGIN_BASENAME' ) ? SWV_PLUGIN_BASENAME : 'simple-wp-vault/simple-wp-vault.php',
		);

		if ( ! self::save_state( $state ) ) {
			self::cleanup_control_files();
			return array(
				'error'   => true,
				'message' => __( 'Could not write restore-state.json.', 'simple-wp-vault' ),
			);
		}

		SWV_Logger::log(
			sprintf(
				'Restore started for %s (parts: %d, db: %s, url_replace: %s).',
				$backup_id,
				count( $check['content_parts'] ),
				$check['db_file'],
				$check['needs_url_replace'] ? 'yes' : 'no'
			),
			'INFO'
		);

		if ( '' !== $check['table_prefix_warning'] ) {
			SWV_Logger::log( $check['table_prefix_warning'], 'WARNING' );
		}

		return array(
			'backup_id'            => $backup_id,
			'phase'                => 'extract_files',
			'progress_percent'     => 5,
			'message'              => __( 'Backup validated. Starting file extraction...', 'simple-wp-vault' ),
			'done'                 => false,
			'old_url'              => $check['old_site_url'],
			'new_url'              => $check['new_site_url'],
			'needs_url_replace'    => $check['needs_url_replace'],
			'table_prefix_warning' => $check['table_prefix_warning'],
		);
	}

	/**
	 * Execute the next single step of the active restore job.
	 *
	 * @return array<string, mixed>
	 */
	public static function run_step() {
		$state = self::load_state();
		if ( ! is_array( $state ) ) {
			return array(
				'error'   => true,
				'message' => __( 'No active restore job found.', 'simple-wp-vault' ),
			);
		}

		$backup_id = isset( $state['backup_id'] ) ? (string) $state['backup_id'] : '';
		$job_dir   = SWV_Backup_Engine::get_job_dir( $backup_id, true );
		if ( false === $job_dir ) {
			return self::fail_restore( __( 'Backup folder disappeared or failed containment check.', 'simple-wp-vault' ) );
		}

		$phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'init';

		switch ( $phase ) {
			case 'init':
				$state['phase'] = 'extract_files';
				self::save_state( $state );

				return array(
					'phase'            => 'extract_files',
					'progress_percent' => 5,
					'message'          => __( 'Starting wp-content extraction...', 'simple-wp-vault' ),
					'done'             => false,
					'url_replaced'     => false,
				);

			case 'extract_files':
				$res   = self::extract_files_batch( $state, $job_dir );
				$state = $res['state'];

				if ( ! empty( $res['error'] ) ) {
					return self::fail_restore( $res['message'] );
				}

				if ( ! empty( $res['done'] ) ) {
					$state['phase'] = 'import_db';
					self::save_state( $state );

					return array(
						'phase'            => 'import_db',
						'progress_percent' => 45,
						'message'          => $res['message'] . ' ' . __( 'Importing database...', 'simple-wp-vault' ),
						'done'             => false,
						'url_replaced'     => false,
					);
				}

				self::save_state( $state );

				return array(
					'phase'            => 'extract_files',
					'progress_percent' => self::calculate_progress( $state ),
					'message'          => $res['message'],
					'done'             => false,
					'url_replaced'     => false,
				);

			case 'import_db':
				$db_path = $job_dir . '/' . basename( (string) $state['db_file'] );
				$res     = SWV_DB_Importer::import_batch( $state, $db_path );
				$state   = $res['state'];

				if ( ! empty( $res['error'] ) ) {
					return self::fail_restore( $res['message'] );
				}

				if ( ! empty( $res['done'] ) ) {
					// Preserve current plugin settings and active state immediately after DB import.
					self::preserve_plugin_state( $state );

					if ( ! empty( $state['needs_url_replace'] ) ) {
						$state['phase'] = 'replace_urls';
						self::save_state( $state );

						return array(
							'phase'            => 'replace_urls',
							'progress_percent' => 78,
							'message'          => $res['message'] . ' ' . __( 'Updating site URLs...', 'simple-wp-vault' ),
							'done'             => false,
							'url_replaced'     => false,
						);
					}

					$state['phase'] = 'finalize';
					self::save_state( $state );

					return array(
						'phase'            => 'finalize',
						'progress_percent' => 95,
						'message'          => $res['message'] . ' ' . __( 'Finalizing restore...', 'simple-wp-vault' ),
						'done'             => false,
						'url_replaced'     => false,
					);
				}

				self::save_state( $state );

				return array(
					'phase'            => 'import_db',
					'progress_percent' => self::calculate_progress( $state ),
					'message'          => $res['message'],
					'done'             => false,
					'url_replaced'     => false,
				);

			case 'replace_urls':
				$prefix = (string) ( $state['backup_table_prefix'] ?: $state['current_table_prefix'] );
				if ( '' === $prefix ) {
					global $wpdb;
					$prefix = (string) $wpdb->prefix;
				}

				$res   = SWV_Serializer::search_replace_tables(
					(string) $state['old_site_url'],
					(string) $state['new_site_url'],
					$prefix,
					$state
				);
				$state = $res['state'];

				if ( ! empty( $res['done'] ) ) {
					// Ensure exact home/siteurl options match current environment.
					self::sync_site_url_options( $state, $prefix );
					$state['url_replaced'] = true;
					$state['phase']        = 'finalize';
					self::save_state( $state );

					return array(
						'phase'            => 'finalize',
						'progress_percent' => 95,
						'message'          => $res['message'] . ' ' . __( 'Finalizing restore...', 'simple-wp-vault' ),
						'done'             => false,
						'url_replaced'     => true,
					);
				}

				self::save_state( $state );

				return array(
					'phase'            => 'replace_urls',
					'progress_percent' => self::calculate_progress( $state ),
					'message'          => $res['message'],
					'done'             => false,
					'url_replaced'     => false,
				);

			case 'finalize':
				return self::finalize_restore( $state );

			default:
				return self::fail_restore( __( 'Unknown restore phase encountered.', 'simple-wp-vault' ) );
		}
	}

	/**
	 * Cancel an active restore job and remove lock/state files.
	 *
	 * @return array{success: bool, message: string}
	 */
	public static function cancel_restore() {
		self::cleanup_control_files();
		SWV_Logger::log( 'Restore job cancelled by administrator; lock released.', 'WARNING' );

		return array(
			'success' => true,
			'message' => __( 'Restore cancelled and lock released.', 'simple-wp-vault' ),
		);
	}

	/**
	 * Extract one batch of entries from wp-content-part-N.zip archives safely.
	 *
	 * Never overwrites wp-content/swv-backups/ or wp-content/plugins/simple-wp-vault/.
	 *
	 * @param array<string, mixed> $state   Restore state.
	 * @param string               $job_dir Backup job folder path.
	 * @return array{state: array<string, mixed>, done: bool, message: string, error?: bool}
	 */
	private static function extract_files_batch( array $state, $job_dir ) {
		$parts = isset( $state['content_parts'] ) && is_array( $state['content_parts'] ) ? $state['content_parts'] : array();
		if ( empty( $parts ) ) {
			return array(
				'state'   => $state,
				'done'    => true,
				'message' => __( 'No wp-content archives to extract.', 'simple-wp-vault' ),
			);
		}

		$content_root = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		$part_index   = isset( $state['current_part_index'] ) ? (int) $state['current_part_index'] : 0;
		$entry_index  = isset( $state['zip_entry_index'] ) ? (int) $state['zip_entry_index'] : 0;
		$processed    = isset( $state['processed_zip_entries'] ) ? (int) $state['processed_zip_entries'] : 0;
		$total        = isset( $state['total_zip_entries'] ) ? (int) $state['total_zip_entries'] : 0;

		if ( $part_index >= count( $parts ) ) {
			return array(
				'state'   => $state,
				'done'    => true,
				'message' => __( 'All wp-content archives extracted.', 'simple-wp-vault' ),
			);
		}

		$part_file = basename( (string) $parts[ $part_index ] );
		$part_path = $job_dir . '/' . $part_file;

		$zip = new ZipArchive();
		if ( true !== $zip->open( $part_path ) ) {
			return array(
				'state'   => $state,
				'done'    => false,
				'error'   => true,
				'message' => sprintf(
					/* translators: %s: zip filename */
					__( 'Failed to open archive %s during extraction.', 'simple-wp-vault' ),
					$part_file
				),
			);
		}

		$num_files  = (int) $zip->numFiles;
		$start_time = microtime( true );
		$done_step  = 0;

		while ( $entry_index < $num_files && $done_step < self::MAX_ZIP_ENTRIES_PER_STEP && ( microtime( true ) - $start_time ) < self::MAX_SECONDS_PER_STEP ) {
			$entry_name = (string) $zip->getNameIndex( $entry_index );
			$entry_index++;
			$processed++;
			$done_step++;

			$normalized = str_replace( '\\', '/', $entry_name );

			// Reject zip-slip traversal or absolute paths.
			if ( '' === $normalized || false !== strpos( $normalized, '..' ) || '/' === $normalized[0] || preg_match( '/^[a-zA-Z]:/', $normalized ) ) {
				continue;
			}

			// Strip leading wp-content/ prefix.
			if ( 0 === strpos( $normalized, 'wp-content/' ) ) {
				$rel = substr( $normalized, strlen( 'wp-content/' ) );
			} else {
				continue;
			}

			if ( '' === $rel || self::is_protected_restore_path( $rel ) ) {
				continue;
			}

			$dest = $content_root . '/' . $rel;

			// Directory entry.
			if ( '/' === substr( $normalized, -1 ) ) {
				wp_mkdir_p( $dest );
				continue;
			}

			$dest_dir = dirname( $dest );
			if ( ! wp_mkdir_p( $dest_dir ) ) {
				continue;
			}

			// Verify resolved parent directory stays strictly inside WP_CONTENT_DIR.
			$real_root = realpath( $content_root );
			$real_dir  = realpath( $dest_dir );
			if ( false === $real_root || false === $real_dir ) {
				continue;
			}

			$norm_root = untrailingslashit( wp_normalize_path( $real_root ) );
			$norm_dir  = untrailingslashit( wp_normalize_path( $real_dir ) );
			if ( $norm_dir !== $norm_root && ! SWV_Retention::is_strictly_inside( $norm_dir, $norm_root ) ) {
				continue;
			}

			$src_stream = $zip->getStream( $entry_name );
			if ( false === $src_stream ) {
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$dst_stream = fopen( $dest, 'wb' );
			if ( false !== $dst_stream ) {
				stream_copy_to_stream( $src_stream, $dst_stream );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $dst_stream );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $src_stream );
		}

		$zip->close();

		if ( $entry_index >= $num_files ) {
			$part_index++;
			$entry_index = 0;
		}

		$state['current_part_index']    = $part_index;
		$state['zip_entry_index']       = $entry_index;
		$state['processed_zip_entries'] = $processed;

		if ( $part_index >= count( $parts ) ) {
			return array(
				'state'   => $state,
				'done'    => true,
				'message' => sprintf(
					/* translators: 1: entries extracted, 2: total parts */
					__( 'Extracted %1$d entries from %2$d archive part(s).', 'simple-wp-vault' ),
					$processed,
					count( $parts )
				),
			);
		}

		return array(
			'state'   => $state,
			'done'    => false,
			'message' => sprintf(
				/* translators: 1: current part index, 2: total parts, 3: processed entries, 4: total entries */
				__( 'Extracting wp-content (part %1$d/%2$d): %3$d / %4$d files', 'simple-wp-vault' ),
				$part_index + 1,
				count( $parts ),
				$processed,
				max( 1, $total )
			),
		);
	}

	/**
	 * Determine whether a relative wp-content/ path must be skipped during restore.
	 *
	 * @param string $rel Normalized relative path under WP_CONTENT_DIR.
	 * @return bool
	 */
	public static function is_protected_restore_path( $rel ) {
		$check = ( 0 === stripos( PHP_OS, 'WIN' ) ) ? strtolower( $rel ) : $rel;
		$backup_dir_prefix = strtolower( SWV_BACKUP_DIR_NAME ) . '/';

		if ( 0 === strpos( $check, $backup_dir_prefix ) || rtrim( $check, '/' ) === rtrim( $backup_dir_prefix, '/' ) ) {
			return true;
		}

		if ( 0 === strpos( $check, 'plugins/simple-wp-vault/' ) || 'plugins/simple-wp-vault' === rtrim( $check, '/' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Preserve swv_settings and keep simple-wp-vault active after DB import.
	 *
	 * @param array<string, mixed> $state Restore state.
	 * @return void
	 */
	private static function preserve_plugin_state( array $state ) {
		if ( isset( $state['saved_swv_settings'] ) && is_array( $state['saved_swv_settings'] ) ) {
			update_option( SWV_Activator::OPTION_SETTINGS, $state['saved_swv_settings'], false );
		}

		$basename = isset( $state['saved_plugin_basename'] ) ? (string) $state['saved_plugin_basename'] : 'simple-wp-vault/simple-wp-vault.php';
		$active   = get_option( 'active_plugins', array() );
		if ( ! is_array( $active ) ) {
			$active = array();
		}

		if ( ! in_array( $basename, $active, true ) ) {
			$active[] = $basename;
			sort( $active );
			update_option( 'active_plugins', $active );
		}
	}

	/**
	 * Explicitly synchronize siteurl and home options to the current site URLs.
	 *
	 * @param array<string, mixed> $state  Restore state.
	 * @param string               $prefix Table prefix.
	 * @return void
	 */
	private static function sync_site_url_options( array $state, $prefix ) {
		global $wpdb;

		$options_table = $prefix . 'options';
		$new_site      = isset( $state['new_site_url'] ) ? rtrim( (string) $state['new_site_url'], '/' ) : '';
		$new_home      = isset( $state['new_home_url'] ) ? rtrim( (string) $state['new_home_url'], '/' ) : $new_site;

		if ( '' !== $new_site ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $options_table, array( 'option_value' => $new_site ), array( 'option_name' => 'siteurl' ) );
		}
		if ( '' !== $new_home ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $options_table, array( 'option_value' => $new_home ), array( 'option_name' => 'home' ) );
		}
	}

	/**
	 * Finalize restore: flush rewrite rules & cache, verify plugin active, clean state/lock.
	 *
	 * @param array<string, mixed> $state Restore state.
	 * @return array<string, mixed>
	 */
	private static function finalize_restore( array $state ) {
		self::preserve_plugin_state( $state );

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( true );
		}

		$backup_id    = isset( $state['backup_id'] ) ? (string) $state['backup_id'] : '';
		$url_replaced = ! empty( $state['url_replaced'] );
		$rows_updated = isset( $state['sr_rows_updated'] ) ? (int) $state['sr_rows_updated'] : 0;

		self::cleanup_control_files();

		SWV_Logger::log(
			sprintf(
				'Restore completed for %s (url_replaced: %s, rows_updated: %d).',
				$backup_id,
				$url_replaced ? 'yes' : 'no',
				$rows_updated
			),
			'INFO'
		);

		return array(
			'phase'            => 'complete',
			'progress_percent' => 100,
			'message'          => $url_replaced
				? sprintf(
					/* translators: %d: number of rows updated for new URL */
					__( 'Restore complete! Site URLs updated across %d database row(s).', 'simple-wp-vault' ),
					$rows_updated
				)
				: __( 'Restore complete!', 'simple-wp-vault' ),
			'done'             => true,
			'url_replaced'     => $url_replaced,
		);
	}

	/**
	 * Abort a failing restore cleanly and remove lock/state files.
	 *
	 * @param string $message Error message.
	 * @return array<string, mixed>
	 */
	private static function fail_restore( $message ) {
		self::cleanup_control_files();
		SWV_Logger::log( 'Restore failed: ' . $message, 'ERROR' );

		return array(
			'error'   => true,
			'done'    => false,
			'message' => $message,
		);
	}

	/**
	 * Remove restore-state.json and restore.lock safely.
	 *
	 * @return void
	 */
	private static function cleanup_control_files() {
		foreach ( array( self::get_state_path(), self::get_lock_path() ) as $path ) {
			if ( file_exists( $path ) && ! is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $path );
			}
		}
	}

	/**
	 * Calculate overall restore progress percentage.
	 *
	 * @param array<string, mixed> $state Restore state.
	 * @return int
	 */
	private static function calculate_progress( array $state ) {
		$phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'init';

		switch ( $phase ) {
			case 'init':
				return 5;
			case 'extract_files':
				$total = max( 1, (int) ( $state['total_zip_entries'] ?? 1 ) );
				$done  = (int) ( $state['processed_zip_entries'] ?? 0 );
				return min( 44, 5 + (int) round( ( $done / $total ) * 39 ) );
			case 'import_db':
				$raw_size = max( 1, (int) ( $state['db_size'] ?? 1 ) );
				$is_gz    = ( 'gz' === strtolower( pathinfo( (string) ( $state['db_file'] ?? '' ), PATHINFO_EXTENSION ) ) );
				$est_size = $is_gz ? ( $raw_size * 4 ) : $raw_size;
				$offset   = (int) ( $state['db_byte_offset'] ?? 0 );
				return min( 76, 45 + (int) round( ( min( $offset, $est_size ) / $est_size ) * 31 ) );
			case 'replace_urls':
				$total = isset( $state['sr_tables'] ) && is_array( $state['sr_tables'] ) ? max( 1, count( $state['sr_tables'] ) ) : 1;
				$done  = (int) ( $state['sr_table_index'] ?? 0 );
				return min( 94, 78 + (int) round( ( $done / $total ) * 16 ) );
			case 'finalize':
				return 97;
			default:
				return 100;
		}
	}

	/**
	 * Load restore-state.json.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function load_state() {
		$path = self::get_state_path();
		if ( ! is_readable( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$decoded = json_decode( (string) file_get_contents( $path ), true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Persist restore-state.json.
	 *
	 * @param array<string, mixed> $state Restore state array.
	 * @return bool
	 */
	private static function save_state( array $state ) {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
			: json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( self::get_state_path(), (string) $json, LOCK_EX );
	}
}
