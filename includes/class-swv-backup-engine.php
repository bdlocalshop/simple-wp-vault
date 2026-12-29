<?php
/**
 * Backup job orchestrator for Simple WP Vault.
 *
 * Coordinates init -> export_db -> scan_files -> zip_files -> finalize
 * using state.json for resumable execution across AJAX ticks and WP-Cron.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manages the full lifecycle, listing, deletion, and safe downloads of backup sets.
 */
class SWV_Backup_Engine {

	/**
	 * Job state filename (removed on finalize).
	 *
	 * @var string
	 */
	const STATE_FILE = 'state.json';

	/**
	 * Final manifest filename.
	 *
	 * @var string
	 */
	const MANIFEST_FILE = 'manifest.json';

	/**
	 * Active backup lock filename.
	 *
	 * @var string
	 */
	const LOCK_FILE = 'backup.lock';

	/**
	 * Strict backup ID regex pattern.
	 *
	 * @var string
	 */
	const ID_PATTERN = '/^swv-backup-\d{8}-\d{6}-[a-f0-9]{6}$/';

	/**
	 * Generate a unique backup job identifier.
	 *
	 * @return string Format: swv-backup-YYYYMMDD-HHMMSS-<6-char-hex>
	 */
	public static function generate_backup_id() {
		try {
			$suffix = substr( bin2hex( random_bytes( 3 ) ), 0, 6 );
		} catch ( Exception $e ) {
			$suffix = substr( md5( uniqid( 'swv', true ) ), 0, 6 );
		}

		return sprintf( 'swv-backup-%s-%s', gmdate( 'Ymd-His' ), $suffix );
	}

	/**
	 * Validate a backup ID strictly against the expected format.
	 *
	 * @param string $backup_id Candidate backup ID.
	 * @return bool
	 */
	public static function is_valid_backup_id( $backup_id ) {
		return 1 === preg_match( self::ID_PATTERN, (string) $backup_id );
	}

	/**
	 * Resolve and verify the absolute directory path for a backup ID inside the protected backup root.
	 *
	 * @param string $backup_id        Backup set identifier.
	 * @param bool   $must_exist       Require the directory to already exist on disk.
	 * @return string|false Normalized path or false if unsafe/invalid.
	 */
	public static function get_job_dir( $backup_id, $must_exist = true ) {
		if ( ! self::is_valid_backup_id( $backup_id ) ) {
			return false;
		}

		$storage_dir = SWV_Storage::get_backup_dir();
		$base_real   = realpath( $storage_dir );

		if ( false === $base_real ) {
			return false;
		}

		$base_real = untrailingslashit( wp_normalize_path( $base_real ) );
		$target    = $base_real . '/' . basename( $backup_id );

		if ( ! $must_exist ) {
			return $target;
		}

		$target_real = realpath( $target );
		if ( false === $target_real || is_link( $target ) || ! is_dir( $target_real ) ) {
			return false;
		}

		if ( ! SWV_Retention::is_strictly_inside( $target_real, $base_real ) ) {
			return false;
		}

		return untrailingslashit( wp_normalize_path( $target_real ) );
	}

	/**
	 * Initialize a new backup job and write initial state.json + backup.lock.
	 *
	 * @return array<string, mixed> Initial response payload (backup_id, phase, progress_percent, message, done).
	 */
	public static function start_backup() {
		$storage = SWV_Storage::ensure_backup_dir();
		if ( empty( $storage['success'] ) ) {
			return array(
				'error'   => true,
				'message' => isset( $storage['message'] ) ? $storage['message'] : __( 'Backup directory is not writable.', 'simple-wp-vault' ),
			);
		}

		$backup_id = self::generate_backup_id();
		$job_dir   = self::get_job_dir( $backup_id, false );

		if ( false === $job_dir || ! wp_mkdir_p( $job_dir ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Unable to create backup job directory.', 'simple-wp-vault' ),
			);
		}

		// Protect individual backup folder as well.
		SWV_Storage::protect_directory( $job_dir );

		// Acquire lock file.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $job_dir . '/' . self::LOCK_FILE, gmdate( 'c' ), LOCK_EX );

		$tables = SWV_DB_Exporter::get_tables();
		$state  = array(
			'backup_id'          => $backup_id,
			'status'             => 'in_progress',
			'phase'              => 'export_db',
			'started_at'         => gmdate( 'c' ),
			'db_tables'          => $tables,
			'db_table_index'     => 0,
			'db_row_offset'      => 0,
			'db_header_written'  => false,
			'db_file'            => '',
			'db_size'            => 0,
			'file_cursor'        => 0,
			'file_byte_offset'   => 0,
			'total_files'        => 0,
			'processed_files'    => 0,
			'current_part'       => 1,
			'current_part_files' => 0,
			'content_parts'      => array(),
		);

		if ( ! self::save_state( $job_dir, $state ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Failed to write backup job state file.', 'simple-wp-vault' ),
			);
		}

		SWV_Logger::log( sprintf( 'Backup job started: %s (%d database tables queued).', $backup_id, count( $tables ) ), 'INFO' );

		return array(
			'backup_id'        => $backup_id,
			'phase'            => 'export_db',
			'progress_percent' => 5,
			'message'          => __( 'Backup initialized. Starting database export...', 'simple-wp-vault' ),
			'done'             => false,
		);
	}

	/**
	 * Execute the next single step for an active backup job.
	 *
	 * @param string $backup_id Backup job ID.
	 * @return array<string, mixed> Step result payload.
	 */
	public static function run_step( $backup_id ) {
		$job_dir = self::get_job_dir( $backup_id, true );
		if ( false === $job_dir ) {
			return array(
				'error'   => true,
				'message' => __( 'Invalid or missing backup job directory.', 'simple-wp-vault' ),
			);
		}

		$state = self::load_state( $job_dir );
		if ( ! is_array( $state ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Backup job state could not be read.', 'simple-wp-vault' ),
			);
		}

		$settings = SWV_Activator::get_settings();
		$phase    = isset( $state['phase'] ) ? (string) $state['phase'] : 'init';

		switch ( $phase ) {
			case 'init':
				if ( ! file_exists( $job_dir . '/' . self::LOCK_FILE ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					file_put_contents( $job_dir . '/' . self::LOCK_FILE, gmdate( 'c' ), LOCK_EX );
				}
				$state['db_tables'] = SWV_DB_Exporter::get_tables();
				$state['phase']     = 'export_db';
				self::save_state( $job_dir, $state );

				return array(
					'backup_id'        => $backup_id,
					'phase'            => 'export_db',
					'progress_percent' => 5,
					'message'          => __( 'Initialized backup job. Exporting database...', 'simple-wp-vault' ),
					'done'             => false,
				);

			case 'export_db':
				$res   = SWV_DB_Exporter::export_batch( $state, $job_dir );
				$state = $res['state'];

				if ( ! empty( $res['error'] ) ) {
					return self::fail_job( $job_dir, $state, $res['message'] );
				}

				if ( ! empty( $res['done'] ) ) {
					$state['phase'] = 'scan_files';
					self::save_state( $job_dir, $state );

					return array(
						'backup_id'        => $backup_id,
						'phase'            => 'scan_files',
						'progress_percent' => 35,
						'message'          => $res['message'] . ' ' . __( 'Scanning wp-content/...', 'simple-wp-vault' ),
						'done'             => false,
					);
				}

				self::save_state( $job_dir, $state );

				return array(
					'backup_id'        => $backup_id,
					'phase'            => 'export_db',
					'progress_percent' => self::calculate_progress( $state ),
					'message'          => $res['message'],
					'done'             => false,
				);

			case 'scan_files':
				$scan = SWV_File_Archiver::scan_files( $job_dir, $settings );

				if ( empty( $scan['success'] ) ) {
					return self::fail_job( $job_dir, $state, $scan['message'] );
				}

				$state['total_files'] = (int) $scan['total_files'];
				$state['phase']       = 'zip_files';
				self::save_state( $job_dir, $state );

				return array(
					'backup_id'        => $backup_id,
					'phase'            => 'zip_files',
					'progress_percent' => 40,
					'message'          => $scan['message'],
					'done'             => false,
				);

			case 'zip_files':
				$res   = SWV_File_Archiver::archive_batch( $state, $job_dir, $settings );
				$state = $res['state'];

				if ( ! empty( $res['error'] ) ) {
					return self::fail_job( $job_dir, $state, $res['message'] );
				}

				if ( ! empty( $res['done'] ) ) {
					$state['phase'] = 'finalize';
					self::save_state( $job_dir, $state );

					return array(
						'backup_id'        => $backup_id,
						'phase'            => 'finalize',
						'progress_percent' => 96,
						'message'          => __( 'Finalizing backup manifest...', 'simple-wp-vault' ),
						'done'             => false,
					);
				}

				self::save_state( $job_dir, $state );

				return array(
					'backup_id'        => $backup_id,
					'phase'            => 'zip_files',
					'progress_percent' => self::calculate_progress( $state ),
					'message'          => $res['message'],
					'done'             => false,
				);

			case 'finalize':
				return self::finalize_job( $job_dir, $state );

			default:
				return self::fail_job( $job_dir, $state, __( 'Unknown backup job phase encountered.', 'simple-wp-vault' ) );
		}
	}

	/**
	 * Execute a scheduled backup automatically inside WP-Cron with time guards.
	 *
	 * @param string $backup_id Optional existing backup ID when continuing a run.
	 * @return void
	 */
	public static function run_scheduled_backup( $backup_id = '' ) {
		if ( '' === $backup_id ) {
			$started = self::start_backup();
			if ( ! empty( $started['error'] ) ) {
				SWV_Logger::log( 'Scheduled backup failed to start: ' . $started['message'], 'ERROR' );
				return;
			}
			$backup_id = (string) $started['backup_id'];
		}

		$start_time = microtime( true );
		$max_secs   = 20;

		while ( ( microtime( true ) - $start_time ) < $max_secs ) {
			$step = self::run_step( $backup_id );

			if ( ! empty( $step['error'] ) ) {
				SWV_Logger::log( sprintf( 'Scheduled backup %s failed: %s', $backup_id, $step['message'] ), 'ERROR' );
				return;
			}

			if ( ! empty( $step['done'] ) ) {
				return;
			}
		}

		// More steps remain: schedule a single immediate continuation event.
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 5, SWV_Scheduler::HOOK_CONTINUE, array( $backup_id ) );
			SWV_Logger::log( sprintf( 'Scheduled backup %s continuing in background WP-Cron tick.', $backup_id ), 'INFO' );
		}
	}

	/**
	 * Cancel and remove an incomplete backup job cleanly.
	 *
	 * @param string $backup_id Backup job identifier.
	 * @return array{success: bool, message: string}
	 */
	public static function cancel_backup( $backup_id ) {
		if ( ! self::is_valid_backup_id( $backup_id ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid backup ID.', 'simple-wp-vault' ),
			);
		}

		$deleted = self::delete_backup( $backup_id );
		if ( ! empty( $deleted['success'] ) ) {
			SWV_Logger::log( sprintf( 'Backup job cancelled and cleaned up: %s', $backup_id ), 'WARNING' );
			return array(
				'success' => true,
				'message' => __( 'Backup cancelled and temporary files removed.', 'simple-wp-vault' ),
			);
		}

		return $deleted;
	}

	/**
	 * List all local backup sets (newest first) with manifest/state metadata.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_backups() {
		$storage_dir = SWV_Storage::get_backup_dir();
		$base_real   = realpath( $storage_dir );

		if ( false === $base_real || ! is_dir( $base_real ) ) {
			return array();
		}

		$base_real = untrailingslashit( wp_normalize_path( $base_real ) );
		$entries   = scandir( $base_real );

		if ( ! is_array( $entries ) ) {
			return array();
		}

		$tz      = SWV_Scheduler::get_site_timezone();
		$backups = array();

		foreach ( $entries as $entry ) {
			if ( ! self::is_valid_backup_id( $entry ) ) {
				continue;
			}

			$full_path = $base_real . '/' . $entry;
			if ( is_link( $full_path ) || ! is_dir( $full_path ) ) {
				continue;
			}

			$real_entry = realpath( $full_path );
			if ( false === $real_entry || ! SWV_Retention::is_strictly_inside( $real_entry, $base_real ) ) {
				continue;
			}

			$manifest_path = $full_path . '/' . self::MANIFEST_FILE;
			$state_path    = $full_path . '/' . self::STATE_FILE;
			$has_lock      = file_exists( $full_path . '/' . self::LOCK_FILE ) || file_exists( $full_path . '/.lock' );
			$record        = null;

			if ( is_readable( $manifest_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$decoded = json_decode( (string) file_get_contents( $manifest_path ), true );
				if ( is_array( $decoded ) ) {
					$record = $decoded;
				}
			} elseif ( is_readable( $state_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$decoded = json_decode( (string) file_get_contents( $state_path ), true );
				if ( is_array( $decoded ) ) {
					$record = array(
						'backup_id'     => $entry,
						'status'        => $has_lock ? 'in_progress' : 'incomplete',
						'created_at'    => isset( $decoded['started_at'] ) ? $decoded['started_at'] : gmdate( 'c', (int) filemtime( $full_path ) ),
						'db_file'       => isset( $decoded['db_file'] ) ? $decoded['db_file'] : '',
						'db_size'       => isset( $decoded['db_size'] ) ? (int) $decoded['db_size'] : 0,
						'content_parts' => isset( $decoded['content_parts'] ) && is_array( $decoded['content_parts'] ) ? $decoded['content_parts'] : array(),
					);
				}
			}

			if ( null === $record ) {
				$record = array(
					'backup_id'     => $entry,
					'status'        => 'incomplete',
					'created_at'    => gmdate( 'c', (int) filemtime( $full_path ) ),
					'db_file'       => '',
					'db_size'       => 0,
					'content_parts' => SWV_File_Archiver::collect_part_metadata( $full_path ),
				);
			}

			$db_file       = isset( $record['db_file'] ) ? basename( (string) $record['db_file'] ) : '';
			$db_size       = isset( $record['db_size'] ) ? (int) $record['db_size'] : 0;
			$content_parts = isset( $record['content_parts'] ) && is_array( $record['content_parts'] ) ? $record['content_parts'] : array();
			$total_size    = isset( $record['total_size'] ) ? (int) $record['total_size'] : $db_size;

			if ( ! isset( $record['total_size'] ) ) {
				foreach ( $content_parts as $part ) {
					$total_size += isset( $part['size'] ) ? (int) $part['size'] : 0;
				}
			}

			$created_raw = isset( $record['created_at'] ) ? (string) $record['created_at'] : '';
			$timestamp   = '' !== $created_raw ? strtotime( $created_raw ) : false;
			if ( false === $timestamp ) {
				$timestamp = (int) filemtime( $full_path );
			}

			$formatted_date = function_exists( 'wp_date' )
				? wp_date( 'Y-m-d H:i:s', (int) $timestamp, $tz )
				: ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( $tz )->format( 'Y-m-d H:i:s' );

			$backups[] = array(
				'backup_id'      => $entry,
				'status'         => isset( $record['status'] ) ? (string) $record['status'] : 'incomplete',
				'created_at'     => $created_raw,
				'timestamp'      => (int) $timestamp,
				'date_formatted' => $formatted_date,
				'site_url'       => isset( $record['site_url'] ) ? rtrim( (string) $record['site_url'], '/' ) : '',
				'home_url'       => isset( $record['home_url'] ) ? rtrim( (string) $record['home_url'], '/' ) : '',
				'table_prefix'   => isset( $record['table_prefix'] ) ? (string) $record['table_prefix'] : '',
				'db_file'        => ( '' !== $db_file && file_exists( $full_path . '/' . $db_file ) ) ? $db_file : '',
				'db_size'        => $db_size,
				'content_parts'  => array_values( $content_parts ),
				'total_size'            => $total_size,
				'has_lock'              => $has_lock,
				'gdrive_status'         => isset( $record['gdrive_status'] ) ? (string) $record['gdrive_status'] : 'pending',
				'gdrive_folder_id'      => isset( $record['gdrive_folder_id'] ) ? (string) $record['gdrive_folder_id'] : '',
				'gdrive_uploaded_files' => isset( $record['gdrive_uploaded_files'] ) && is_array( $record['gdrive_uploaded_files'] ) ? $record['gdrive_uploaded_files'] : array(),
			);
		}

		usort(
			$backups,
			static function ( $a, $b ) {
				if ( $a['timestamp'] === $b['timestamp'] ) {
					return strcmp( $b['backup_id'], $a['backup_id'] );
				}
				return ( $a['timestamp'] > $b['timestamp'] ) ? -1 : 1;
			}
		);

		return $backups;
	}

	/**
	 * Delete a specific local backup set after strict realpath containment checks.
	 *
	 * @param string $backup_id Backup set identifier.
	 * @return array{success: bool, message: string}
	 */
	public static function delete_backup( $backup_id ) {
		if ( ! self::is_valid_backup_id( $backup_id ) ) {
			return array(
				'success' => false,
				'message' => __( 'Invalid backup ID format.', 'simple-wp-vault' ),
			);
		}

		$storage_dir = SWV_Storage::get_backup_dir();
		$base_real   = realpath( $storage_dir );
		if ( false === $base_real ) {
			return array(
				'success' => false,
				'message' => __( 'Backup directory not found.', 'simple-wp-vault' ),
			);
		}

		$base_real   = untrailingslashit( wp_normalize_path( $base_real ) );
		$target_path = $base_real . '/' . basename( $backup_id );
		$target_real = realpath( $target_path );

		if ( false === $target_real || is_link( $target_path ) || ! is_dir( $target_real ) ) {
			return array(
				'success' => false,
				'message' => __( 'Backup set not found.', 'simple-wp-vault' ),
			);
		}

		if ( ! SWV_Retention::is_strictly_inside( $target_real, $base_real ) ) {
			return array(
				'success' => false,
				'message' => __( 'Blocked deletion outside the protected backup directory.', 'simple-wp-vault' ),
			);
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $target_real, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			$item_real = realpath( $item->getPathname() );
			if ( $item->isLink() || false === $item_real || ! SWV_Retention::is_strictly_inside( $item_real, $base_real ) ) {
				return array(
					'success' => false,
					'message' => __( 'Unsafe symbolic link or path detected inside backup folder.', 'simple-wp-vault' ),
				);
			}

			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				if ( ! @rmdir( $item_real ) ) {
					return array(
						'success' => false,
						'message' => __( 'Failed to remove backup subdirectory.', 'simple-wp-vault' ),
					);
				}
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				if ( ! @unlink( $item_real ) ) {
					return array(
						'success' => false,
						'message' => __( 'Failed to remove backup file.', 'simple-wp-vault' ),
					);
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		if ( ! @rmdir( $target_real ) ) {
			return array(
				'success' => false,
				'message' => __( 'Failed to remove backup directory.', 'simple-wp-vault' ),
			);
		}

		SWV_Logger::log( sprintf( 'Deleted local backup set: %s', $backup_id ), 'INFO' );

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: %s: backup ID */
				__( 'Backup %s deleted.', 'simple-wp-vault' ),
				$backup_id
			),
		);
	}

	/**
	 * Resolve a safe downloadable artifact path inside a backup set.
	 *
	 * @param string $backup_id Backup job identifier.
	 * @param string $filename  Requested archive filename.
	 * @return string|false Absolute path or false if disallowed/invalid.
	 */
	public static function get_downloadable_file_path( $backup_id, $filename ) {
		$job_dir = self::get_job_dir( $backup_id, true );
		if ( false === $job_dir ) {
			return false;
		}

		$clean_file = basename( (string) $filename );

		// Allow only database dumps and wp-content zip parts.
		if ( 1 !== preg_match( '/^(database\.sql(\.gz)?|wp-content-part-\d+\.zip)$/', $clean_file ) ) {
			return false;
		}

		$base_real = realpath( SWV_Storage::get_backup_dir() );
		$file_path = $job_dir . '/' . $clean_file;
		$file_real = realpath( $file_path );

		if ( false === $base_real || false === $file_real || is_link( $file_path ) || ! is_file( $file_real ) || ! is_readable( $file_real ) ) {
			return false;
		}

		if ( ! SWV_Retention::is_strictly_inside( $file_real, $base_real ) ) {
			return false;
		}

		return wp_normalize_path( $file_real );
	}

	/**
	 * Finalize the backup job: write manifest.json, clean temporary files, log, and run local retention.
	 *
	 * @param string               $job_dir Job directory path.
	 * @param array<string, mixed> $state   Final state array.
	 * @return array<string, mixed>
	 */
	private static function finalize_job( $job_dir, array $state ) {
		global $wpdb, $wp_version;

		$backup_id = (string) $state['backup_id'];
		$db_file   = isset( $state['db_file'] ) ? basename( (string) $state['db_file'] ) : '';
		$db_path   = '' !== $db_file ? $job_dir . '/' . $db_file : '';

		clearstatcache();
		$db_size       = ( '' !== $db_path && file_exists( $db_path ) ) ? (int) filesize( $db_path ) : 0;
		$content_parts = SWV_File_Archiver::collect_part_metadata( $job_dir );

		$total_size = $db_size;
		foreach ( $content_parts as $part ) {
			$total_size += (int) $part['size'];
		}

		$manifest = array(
			'backup_id'      => $backup_id,
			'status'         => 'complete',
			'plugin_version' => SWV_VERSION,
			'created_at'     => gmdate( 'c' ),
			'started_at'     => isset( $state['started_at'] ) ? (string) $state['started_at'] : gmdate( 'c' ),
			'site_url'       => function_exists( 'site_url' ) ? site_url() : '',
			'home_url'       => function_exists( 'home_url' ) ? home_url() : '',
			'table_prefix'   => isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '',
			'wp_version'     => isset( $wp_version ) ? (string) $wp_version : '',
			'php_version'    => PHP_VERSION,
			'db_file'        => $db_file,
			'db_size'        => $db_size,
			'content_parts'  => $content_parts,
			'total_files'    => isset( $state['processed_files'] ) ? (int) $state['processed_files'] : 0,
			'total_size'     => $total_size,
		);

		$manifest_json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
			: json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $job_dir . '/' . self::MANIFEST_FILE, (string) $manifest_json, LOCK_EX ) ) {
			return self::fail_job( $job_dir, $state, __( 'Could not write manifest.json.', 'simple-wp-vault' ) );
		}

		// Clean temporary working files.
		$temp_files = array(
			self::STATE_FILE,
			SWV_File_Archiver::FILE_LIST_NAME,
			self::LOCK_FILE,
		);

		foreach ( $temp_files as $tmp ) {
			$tmp_path = $job_dir . '/' . $tmp;
			if ( file_exists( $tmp_path ) && ! is_link( $tmp_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $tmp_path );
			}
		}

		SWV_Logger::log(
			sprintf(
				'Backup completed: %s (DB: %s, parts: %d, total: %s).',
				$backup_id,
				$db_file,
				count( $content_parts ),
				self::format_bytes( $total_size )
			),
			'INFO'
		);

		// Enforce local-only retention after each completed backup (Google Drive untouched).
		SWV_Retention::cleanup( false );

		// Trigger automatic Google Drive upload when set to "after_backup" and connected.
		$settings = SWV_Activator::get_settings();
		if (
			! empty( $settings['gdrive_schedule_enabled'] ) &&
			'after_backup' === $settings['gdrive_upload_frequency'] &&
			SWV_GDrive_Auth::is_connected() &&
			function_exists( 'wp_schedule_single_event' )
		) {
			wp_schedule_single_event( time() + 5, SWV_Scheduler::HOOK_GDRIVE_CONTINUE, array( $backup_id ) );
			SWV_Logger::log( sprintf( 'Queued post-backup Google Drive upload for %s.', $backup_id ), 'INFO' );
		}

		return array(
			'backup_id'        => $backup_id,
			'phase'            => 'complete',
			'progress_percent' => 100,
			'message'          => __( 'Backup complete!', 'simple-wp-vault' ),
			'done'             => true,
			'manifest'         => $manifest,
		);
	}

	/**
	 * Mark a backup job as failed, remove its lock file, and log the error.
	 *
	 * @param string               $job_dir Job directory path.
	 * @param array<string, mixed> $state   Current job state.
	 * @param string               $message Failure reason.
	 * @return array<string, mixed>
	 */
	private static function fail_job( $job_dir, array $state, $message ) {
		$state['status'] = 'failed';
		$state['error']  = $message;
		self::save_state( $job_dir, $state );

		$lock = $job_dir . '/' . self::LOCK_FILE;
		if ( file_exists( $lock ) && ! is_link( $lock ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $lock );
		}

		$backup_id = isset( $state['backup_id'] ) ? (string) $state['backup_id'] : 'unknown';
		SWV_Logger::log( sprintf( 'Backup %s failed: %s', $backup_id, $message ), 'ERROR' );

		return array(
			'backup_id' => $backup_id,
			'error'     => true,
			'done'      => false,
			'message'   => $message,
		);
	}

	/**
	 * Calculate overall progress percentage from job state.
	 *
	 * @param array<string, mixed> $state Job state.
	 * @return int Percentage from 0 to 100.
	 */
	private static function calculate_progress( array $state ) {
		$phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'init';

		switch ( $phase ) {
			case 'init':
				return 2;
			case 'export_db':
				$total = isset( $state['db_tables'] ) && is_array( $state['db_tables'] ) ? max( 1, count( $state['db_tables'] ) ) : 1;
				$done  = isset( $state['db_table_index'] ) ? (int) $state['db_table_index'] : 0;
				return min( 34, 5 + (int) round( ( $done / $total ) * 29 ) );
			case 'scan_files':
				return 38;
			case 'zip_files':
				$total = max( 1, isset( $state['total_files'] ) ? (int) $state['total_files'] : 1 );
				$done  = isset( $state['processed_files'] ) ? (int) $state['processed_files'] : 0;
				return min( 95, 40 + (int) round( ( $done / $total ) * 55 ) );
			case 'finalize':
				return 98;
			default:
				return 100;
		}
	}

	/**
	 * Load state.json from a backup job directory.
	 *
	 * @param string $job_dir Job directory path.
	 * @return array<string, mixed>|null
	 */
	private static function load_state( $job_dir ) {
		$path = $job_dir . '/' . self::STATE_FILE;
		if ( ! is_readable( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$decoded = json_decode( (string) file_get_contents( $path ), true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Persist state.json inside a backup job directory.
	 *
	 * @param string               $job_dir Job directory path.
	 * @param array<string, mixed> $state   State data.
	 * @return bool
	 */
	private static function save_state( $job_dir, array $state ) {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
			: json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $job_dir . '/' . self::STATE_FILE, (string) $json, LOCK_EX );
	}

	/**
	 * Format byte count into human-readable units.
	 *
	 * @param int $bytes Byte size.
	 * @return string
	 */
	public static function format_bytes( $bytes ) {
		$bytes = max( 0, (int) $bytes );

		if ( function_exists( 'size_format' ) ) {
			$formatted = size_format( $bytes, 2 );
			if ( false !== $formatted ) {
				return $formatted;
			}
		}

		if ( $bytes >= 1073741824 ) {
			return number_format( $bytes / 1073741824, 2 ) . ' GB';
		}
		if ( $bytes >= 1048576 ) {
			return number_format( $bytes / 1048576, 2 ) . ' MB';
		}
		if ( $bytes >= 1024 ) {
			return number_format( $bytes / 1024, 2 ) . ' KB';
		}

		return $bytes . ' B';
	}
}
