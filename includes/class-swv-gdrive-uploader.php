<?php
/**
 * Google Drive API v3 resumable chunked uploader for Simple WP Vault.
 *
 * Streams backup archives in 2 MB chunks (exact multiple of 256 KiB as required
 * by Google Drive) using cURL or WordPress HTTP API.
 *
 * STRICT RULE: This class NEVER calls Google Drive DELETE endpoints.
 * Remote backups are permanently preserved unless removed manually by the user.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles stateful, resumable, chunked uploads to a target Google Drive Folder ID.
 */
class SWV_GDrive_Uploader {

	/**
	 * Upload state filename inside the local backup job directory.
	 *
	 * @var string
	 */
	const STATE_FILE = 'gdrive-upload-state.json';

	/**
	 * Chunk size in bytes (2 MB = 8 × 256 KiB, Google Drive compliant).
	 *
	 * @var int
	 */
	const CHUNK_SIZE = 2097152;

	/**
	 * Initialize a resumable upload job for a completed local backup set.
	 *
	 * @param string $backup_id Local backup set ID.
	 * @return array<string, mixed>
	 */
	public static function start_upload( $backup_id ) {
		if ( ! SWV_GDrive_Auth::is_connected() ) {
			return array(
				'error'   => true,
				'message' => __( 'Google Drive is not connected. Connect your account in the Google Drive tab first.', 'simple-wp-vault' ),
			);
		}

		$settings  = SWV_Activator::get_settings();
		$parent_id = isset( $settings['gdrive_folder_id'] ) ? (string) $settings['gdrive_folder_id'] : '';
		if ( '' === $parent_id ) {
			return array(
				'error'   => true,
				'message' => __( 'Google Drive Folder ID is not configured.', 'simple-wp-vault' ),
			);
		}

		$job_dir = SWV_Backup_Engine::get_job_dir( $backup_id, true );
		if ( false === $job_dir ) {
			return array(
				'error'   => true,
				'message' => __( 'Backup set not found or failed path validation.', 'simple-wp-vault' ),
			);
		}

		$manifest_path = $job_dir . '/' . SWV_Backup_Engine::MANIFEST_FILE;
		if ( ! is_readable( $manifest_path ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Backup manifest.json is missing.', 'simple-wp-vault' ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$manifest = json_decode( (string) file_get_contents( $manifest_path ), true );
		if ( ! is_array( $manifest ) || 'complete' !== strtolower( (string) ( $manifest['status'] ?? '' ) ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Only completed local backups can be uploaded to Google Drive.', 'simple-wp-vault' ),
			);
		}

		$token = SWV_GDrive_Auth::get_valid_access_token();
		if ( is_wp_error( $token ) ) {
			return array(
				'error'   => true,
				'message' => $token->get_error_message(),
			);
		}

		// Build upload queue: DB dump, zip parts, and manifest.json.
		$queue       = array();
		$total_bytes = 0;

		$db_file = isset( $manifest['db_file'] ) ? basename( (string) $manifest['db_file'] ) : '';
		if ( '' !== $db_file && is_readable( $job_dir . '/' . $db_file ) ) {
			$size         = (int) filesize( $job_dir . '/' . $db_file );
			$total_bytes += $size;
			$queue[]      = array(
				'name' => $db_file,
				'size' => $size,
				'mime' => 'gz' === strtolower( pathinfo( $db_file, PATHINFO_EXTENSION ) ) ? 'application/gzip' : 'application/sql',
			);
		}

		$parts = isset( $manifest['content_parts'] ) && is_array( $manifest['content_parts'] ) ? $manifest['content_parts'] : array();
		foreach ( $parts as $part ) {
			$part_file = isset( $part['file'] ) ? basename( (string) $part['file'] ) : '';
			if ( '' === $part_file || ! is_readable( $job_dir . '/' . $part_file ) ) {
				continue;
			}
			$size         = (int) filesize( $job_dir . '/' . $part_file );
			$total_bytes += $size;
			$queue[]      = array(
				'name' => $part_file,
				'size' => $size,
				'mime' => 'application/zip',
			);
		}

		if ( empty( $queue ) ) {
			return array(
				'error'   => true,
				'message' => __( 'No backup archive files were found to upload.', 'simple-wp-vault' ),
			);
		}

		// Include manifest.json so the remote backup folder is self-describing.
		$manifest_size = (int) filesize( $manifest_path );
		$total_bytes  += $manifest_size;
		$queue[]       = array(
			'name' => SWV_Backup_Engine::MANIFEST_FILE,
			'size' => $manifest_size,
			'mime' => 'application/json',
		);

		// Create a per-backup subfolder inside target Folder ID (fallback to prefix if creation fails).
		$subfolder_id = self::create_remote_subfolder( $token, $backup_id, $parent_id );
		$use_prefix   = ( false === $subfolder_id );
		$target_id    = $use_prefix ? $parent_id : $subfolder_id;

		foreach ( $queue as &$item ) {
			$item['remote_name'] = $use_prefix ? ( $backup_id . '-' . $item['name'] ) : $item['name'];
		}
		unset( $item );

		$state = array(
			'backup_id'          => $backup_id,
			'remote_folder_id'   => $target_id,
			'use_prefix'         => $use_prefix,
			'files'              => $queue,
			'current_file_index' => 0,
			'session_uri'        => '',
			'byte_offset'        => 0,
			'total_bytes'        => $total_bytes,
			'uploaded_bytes'     => 0,
			'uploaded_files'     => array(),
			'retries'            => 0,
			'started_at'         => gmdate( 'c' ),
		);

		self::save_state( $job_dir, $state );
		self::update_manifest_status( $job_dir, 'uploading', $target_id );

		SWV_Logger::log(
			sprintf(
				'Started Google Drive upload for %s (%d files, %s).',
				$backup_id,
				count( $queue ),
				SWV_Backup_Engine::format_bytes( $total_bytes )
			),
			'INFO'
		);

		return array(
			'backup_id'        => $backup_id,
			'progress_percent' => 1,
			'current_file'     => $queue[0]['name'],
			'message'          => sprintf(
				/* translators: %s: first file name */
				__( 'Upload initialized. Preparing %s...', 'simple-wp-vault' ),
				$queue[0]['name']
			),
			'done'             => false,
			'gdrive_status'    => 'uploading',
		);
	}

	/**
	 * Upload the next 2 MB resumable chunk for a backup job.
	 *
	 * @param string $backup_id Backup set ID.
	 * @return array<string, mixed>
	 */
	public static function upload_step( $backup_id ) {
		$job_dir = SWV_Backup_Engine::get_job_dir( $backup_id, true );
		if ( false === $job_dir ) {
			return array(
				'error'   => true,
				'message' => __( 'Invalid backup job directory.', 'simple-wp-vault' ),
			);
		}

		$state = self::load_state( $job_dir );
		if ( ! is_array( $state ) ) {
			return array(
				'error'   => true,
				'message' => __( 'Google Drive upload state not found.', 'simple-wp-vault' ),
			);
		}

		$files      = isset( $state['files'] ) && is_array( $state['files'] ) ? $state['files'] : array();
		$file_index = isset( $state['current_file_index'] ) ? (int) $state['current_file_index'] : 0;

		if ( $file_index >= count( $files ) ) {
			return self::finalize_upload( $job_dir, $state );
		}

		$token = SWV_GDrive_Auth::get_valid_access_token();
		if ( is_wp_error( $token ) ) {
			self::update_manifest_status( $job_dir, 'failed', (string) ( $state['remote_folder_id'] ?? '' ) );
			return array(
				'error'   => true,
				'message' => $token->get_error_message(),
			);
		}

		$file_info = $files[ $file_index ];
		$file_name = basename( (string) $file_info['name'] );
		$file_path = $job_dir . '/' . $file_name;

		$base_real = realpath( SWV_Storage::get_backup_dir() );
		$file_real = realpath( $file_path );
		if ( false === $base_real || false === $file_real || ! is_readable( $file_real ) || ! SWV_Retention::is_strictly_inside( $file_real, $base_real ) ) {
			return self::fail_upload( $job_dir, $state, sprintf( 'File %s is missing or failed containment check.', $file_name ) );
		}

		$file_size = (int) filesize( $file_real );
		$mime_type = (string) $file_info['mime'];

		// Initiate resumable upload session if none is active for this file.
		if ( empty( $state['session_uri'] ) ) {
			$session_uri = self::init_resumable_session(
				$token,
				(string) $file_info['remote_name'],
				(string) $state['remote_folder_id'],
				$mime_type,
				$file_size
			);

			if ( is_wp_error( $session_uri ) ) {
				return self::fail_upload( $job_dir, $state, $session_uri->get_error_message() );
			}

			$state['session_uri'] = $session_uri;
			$state['byte_offset'] = 0;
			self::save_state( $job_dir, $state );
		}

		$offset     = isset( $state['byte_offset'] ) ? (int) $state['byte_offset'] : 0;
		$chunk_size = self::CHUNK_SIZE;

		// Read the next chunk safely via binary stream.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_real, 'rb' );
		if ( false === $handle ) {
			return self::fail_upload( $job_dir, $state, sprintf( 'Could not open %s for reading.', $file_name ) );
		}

		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$chunk = $file_size > 0 ? fread( $handle, $chunk_size ) : '';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );

		if ( false === $chunk ) {
			return self::fail_upload( $job_dir, $state, sprintf( 'Failed reading chunk from %s.', $file_name ) );
		}

		$chunk_len = strlen( $chunk );
		$range_end = $offset + $chunk_len - 1;

		$response = self::put_resumable_chunk(
			(string) $state['session_uri'],
			$chunk,
			$mime_type,
			$offset,
			$range_end,
			$file_size
		);

		$http_code = (int) $response['code'];

		// Handle expired resumable session by restarting this file once.
		if ( ( 404 === $http_code || 410 === $http_code ) && (int) ( $state['retries'] ?? 0 ) < 2 ) {
			$state['session_uri'] = '';
			$state['byte_offset'] = 0;
			$state['retries']     = (int) ( $state['retries'] ?? 0 ) + 1;
			self::save_state( $job_dir, $state );

			return array(
				'backup_id'        => $backup_id,
				'progress_percent' => self::calculate_progress( $state ),
				'current_file'     => $file_name,
				'message'          => sprintf(
					/* translators: %s: file name */
					__( 'Restarting upload session for %s...', 'simple-wp-vault' ),
					$file_name
				),
				'done'             => false,
				'gdrive_status'    => 'uploading',
			);
		}

		// 308 Resume Incomplete: advance offset and continue.
		if ( 308 === $http_code ) {
			$next_offset = $offset + $chunk_len;
			if ( ! empty( $response['range'] ) && preg_match( '/bytes=0-(\d+)/', $response['range'], $m ) ) {
				$next_offset = (int) $m[1] + 1;
			}

			$delta                   = max( 0, $next_offset - $offset );
			$state['byte_offset']    = $next_offset;
			$state['uploaded_bytes'] = (int) ( $state['uploaded_bytes'] ?? 0 ) + $delta;
			$state['retries']        = 0;
			self::save_state( $job_dir, $state );

			$pct = self::calculate_progress( $state );

			return array(
				'backup_id'        => $backup_id,
				'progress_percent' => $pct,
				'current_file'     => $file_name,
				'message'          => sprintf(
					/* translators: 1: filename, 2: percentage */
					__( 'Uploading %1$s (%2$d%% overall)...', 'simple-wp-vault' ),
					$file_name,
					$pct
				),
				'done'             => false,
				'gdrive_status'    => 'uploading',
			);
		}

		// 200 or 201: current file completed!
		if ( 200 === $http_code || 201 === $http_code ) {
			$body = json_decode( (string) $response['body'], true );

			$remaining_bytes = max( 0, $file_size - $offset );
			$state['uploaded_bytes'] = (int) ( $state['uploaded_bytes'] ?? 0 ) + $remaining_bytes;
			$state['uploaded_files'][] = array(
				'file'      => $file_name,
				'remote_id' => is_array( $body ) && isset( $body['id'] ) ? (string) $body['id'] : '',
				'size'      => $file_size,
			);
			$state['current_file_index'] = $file_index + 1;
			$state['session_uri']        = '';
			$state['byte_offset']        = 0;
			$state['retries']            = 0;

			if ( $state['current_file_index'] >= count( $files ) ) {
				return self::finalize_upload( $job_dir, $state );
			}

			self::save_state( $job_dir, $state );
			$next_name = (string) $files[ $state['current_file_index'] ]['name'];

			return array(
				'backup_id'        => $backup_id,
				'progress_percent' => self::calculate_progress( $state ),
				'current_file'     => $next_name,
				'message'          => sprintf(
					/* translators: 1: finished file, 2: next file */
					__( 'Uploaded %1$s. Starting %2$s...', 'simple-wp-vault' ),
					$file_name,
					$next_name
				),
				'done'             => false,
				'gdrive_status'    => 'uploading',
			);
		}

		$err_msg = ! empty( $response['error'] )
			? (string) $response['error']
			: sprintf( 'Google Drive returned HTTP %d while uploading %s.', $http_code, $file_name );

		return self::fail_upload( $job_dir, $state, $err_msg );
	}

	/**
	 * Find the newest completed local backup that has not yet been uploaded to Google Drive.
	 *
	 * @return string Backup ID or empty string if none pending.
	 */
	public static function find_latest_pending_backup() {
		$backups = SWV_Backup_Engine::list_backups();

		foreach ( $backups as $backup ) {
			$status = isset( $backup['status'] ) ? (string) $backup['status'] : '';
			$gdrive = isset( $backup['gdrive_status'] ) ? (string) $backup['gdrive_status'] : 'pending';

			if ( 'complete' === $status && 'uploaded' !== $gdrive ) {
				return (string) $backup['backup_id'];
			}
		}

		return '';
	}

	/**
	 * Execute a scheduled or post-backup Drive upload tick inside WP-Cron.
	 *
	 * @param string $backup_id Optional specific backup ID.
	 * @return void
	 */
	public static function run_scheduled_upload( $backup_id = '' ) {
		if ( ! SWV_GDrive_Auth::is_connected() ) {
			SWV_Logger::log( 'Scheduled Google Drive upload skipped: Google Drive is not connected.', 'WARNING' );
			return;
		}

		if ( '' === $backup_id ) {
			$backup_id = self::find_latest_pending_backup();
			if ( '' === $backup_id ) {
				SWV_Logger::log( 'Scheduled Google Drive upload skipped: no pending completed backups found.', 'INFO' );
				return;
			}
		}

		$job_dir = SWV_Backup_Engine::get_job_dir( $backup_id, true );
		if ( false === $job_dir ) {
			return;
		}

		if ( ! file_exists( $job_dir . '/' . self::STATE_FILE ) ) {
			$started = self::start_upload( $backup_id );
			if ( ! empty( $started['error'] ) ) {
				SWV_Logger::log( sprintf( 'Scheduled Drive upload failed to start for %s: %s', $backup_id, $started['message'] ), 'ERROR' );
				return;
			}
		}

		$start_time = microtime( true );
		$max_secs   = 20;

		while ( ( microtime( true ) - $start_time ) < $max_secs ) {
			$step = self::upload_step( $backup_id );

			if ( ! empty( $step['error'] ) ) {
				SWV_Logger::log( sprintf( 'Scheduled Drive upload failed for %s: %s', $backup_id, $step['message'] ), 'ERROR' );
				return;
			}

			if ( ! empty( $step['done'] ) ) {
				return;
			}
		}

		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time() + 5, SWV_Scheduler::HOOK_GDRIVE_CONTINUE, array( $backup_id ) );
			SWV_Logger::log( sprintf( 'Scheduled Google Drive upload for %s continuing in background WP-Cron tick.', $backup_id ), 'INFO' );
		}
	}

	/**
	 * Create a per-backup subfolder inside the configured Google Drive target folder.
	 *
	 * @param string $token     Valid access token.
	 * @param string $name      Subfolder name (backup_id).
	 * @param string $parent_id Target Google Drive Folder ID.
	 * @return string|false Created folder ID or false on failure.
	 */
	private static function create_remote_subfolder( $token, $name, $parent_id ) {
		$body = function_exists( 'wp_json_encode' )
			? wp_json_encode(
				array(
					'name'     => $name,
					'mimeType' => 'application/vnd.google-apps.folder',
					'parents'  => array( $parent_id ),
				)
			)
			: json_encode(
				array(
					'name'     => $name,
					'mimeType' => 'application/vnd.google-apps.folder',
					'parents'  => array( $parent_id ),
				)
			);

		$response = wp_remote_post(
			SWV_GDrive_Auth::DRIVE_API_BASE . '/files?supportsAllDrives=true&fields=id',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json; charset=UTF-8',
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return ( is_array( $decoded ) && ! empty( $decoded['id'] ) ) ? (string) $decoded['id'] : false;
	}

	/**
	 * Initiate a Google Drive v3 resumable upload session.
	 *
	 * @param string $token       Valid bearer token.
	 * @param string $remote_name Destination filename on Google Drive.
	 * @param string $parent_id   Target folder ID.
	 * @param string $mime_type   File MIME type.
	 * @param int    $file_size   Total file size in bytes.
	 * @return string|WP_Error Resumable session URI or WP_Error.
	 */
	private static function init_resumable_session( $token, $remote_name, $parent_id, $mime_type, $file_size ) {
		$meta = function_exists( 'wp_json_encode' )
			? wp_json_encode(
				array(
					'name'    => $remote_name,
					'parents' => array( $parent_id ),
				)
			)
			: json_encode(
				array(
					'name'    => $remote_name,
					'parents' => array( $parent_id ),
				)
			);

		$response = wp_remote_post(
			SWV_GDrive_Auth::DRIVE_UPLOAD_BASE . '/files?uploadType=resumable&supportsAllDrives=true',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization'           => 'Bearer ' . $token,
					'Content-Type'            => 'application/json; charset=UTF-8',
					'X-Upload-Content-Type'   => $mime_type,
					'X-Upload-Content-Length' => (string) $file_size,
				),
				'body'    => $meta,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = wp_remote_retrieve_header( $response, 'location' );

		if ( 200 !== $code || empty( $location ) ) {
			return new WP_Error(
				'swv_gdrive_session_failed',
				sprintf(
					/* translators: 1: filename, 2: HTTP status */
					__( 'Failed to start resumable upload session for %1$s (HTTP %2$d).', 'simple-wp-vault' ),
					$remote_name,
					$code
				)
			);
		}

		return (string) $location;
	}

	/**
	 * Send one PUT chunk to a Google Drive resumable session URI via cURL (or wp_remote_request fallback).
	 *
	 * @param string $session_uri Resumable upload URL.
	 * @param string $chunk       Raw binary chunk payload.
	 * @param string $mime_type   MIME type.
	 * @param int    $range_start Inclusive start byte.
	 * @param int    $range_end   Inclusive end byte.
	 * @param int    $total_size  Total file size.
	 * @return array{code: int, range: string, body: string, error: string}
	 */
	private static function put_resumable_chunk( $session_uri, $chunk, $mime_type, $range_start, $range_end, $total_size ) {
		$chunk_len     = strlen( $chunk );
		$content_range = $total_size > 0
			? sprintf( 'bytes %d-%d/%d', $range_start, $range_end, $total_size )
			: 'bytes */0';

		$headers = array(
			'Content-Type: ' . $mime_type,
			'Content-Length: ' . $chunk_len,
			'Content-Range: ' . $content_range,
		);

		if ( function_exists( 'curl_init' ) ) {
			$range_header = '';
			$ch           = curl_init( $session_uri );
			curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, 'PUT' );
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $chunk );
			curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers );
			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
			curl_setopt( $ch, CURLOPT_TIMEOUT, 60 );
			curl_setopt(
				$ch,
				CURLOPT_HEADERFUNCTION,
				static function ( $curl, $header_line ) use ( &$range_header ) {
					if ( 0 === stripos( $header_line, 'range:' ) ) {
						$range_header = trim( substr( $header_line, 6 ) );
					}
					return strlen( $header_line );
				}
			);

			$body       = curl_exec( $ch );
			$http_code  = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$curl_error = curl_errno( $ch ) ? curl_error( $ch ) : '';
			curl_close( $ch );

			return array(
				'code'  => $http_code,
				'range' => $range_header,
				'body'  => false !== $body ? (string) $body : '',
				'error' => $curl_error,
			);
		}

		// Fallback via WordPress HTTP API.
		$response = wp_remote_request(
			$session_uri,
			array(
				'method'  => 'PUT',
				'timeout' => 60,
				'headers' => array(
					'Content-Type'   => $mime_type,
					'Content-Length' => (string) $chunk_len,
					'Content-Range'  => $content_range,
				),
				'body'    => $chunk,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'code'  => 0,
				'range' => '',
				'body'  => '',
				'error' => $response->get_error_message(),
			);
		}

		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $response ),
			'range' => (string) wp_remote_retrieve_header( $response, 'range' ),
			'body'  => (string) wp_remote_retrieve_body( $response ),
			'error' => '',
		);
	}

	/**
	 * Finalize a completed Google Drive upload and record metadata in manifest.json.
	 *
	 * @param string               $job_dir Local backup job directory.
	 * @param array<string, mixed> $state   Upload state.
	 * @return array<string, mixed>
	 */
	private static function finalize_upload( $job_dir, array $state ) {
		$backup_id        = (string) $state['backup_id'];
		$remote_folder_id = isset( $state['remote_folder_id'] ) ? (string) $state['remote_folder_id'] : '';
		$uploaded_files   = isset( $state['uploaded_files'] ) && is_array( $state['uploaded_files'] ) ? $state['uploaded_files'] : array();

		self::update_manifest_status( $job_dir, 'uploaded', $remote_folder_id, $uploaded_files );

		$state_path = $job_dir . '/' . self::STATE_FILE;
		if ( file_exists( $state_path ) && ! is_link( $state_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $state_path );
		}

		SWV_Logger::log(
			sprintf(
				'Google Drive upload complete for %s (%d files uploaded; remote files are never auto-deleted).',
				$backup_id,
				count( $uploaded_files )
			),
			'INFO'
		);

		return array(
			'backup_id'        => $backup_id,
			'progress_percent' => 100,
			'current_file'     => '',
			'message'          => sprintf(
				/* translators: %d: uploaded file count */
				__( 'Uploaded %d file(s) to Google Drive!', 'simple-wp-vault' ),
				count( $uploaded_files )
			),
			'done'             => true,
			'gdrive_status'    => 'uploaded',
		);
	}

	/**
	 * Mark upload as failed, clean state, and log error.
	 *
	 * @param string               $job_dir Local backup directory.
	 * @param array<string, mixed> $state   Upload state.
	 * @param string               $message Error message.
	 * @return array<string, mixed>
	 */
	private static function fail_upload( $job_dir, array $state, $message ) {
		$backup_id = isset( $state['backup_id'] ) ? (string) $state['backup_id'] : '';
		self::update_manifest_status( $job_dir, 'failed', (string) ( $state['remote_folder_id'] ?? '' ) );

		$state_path = $job_dir . '/' . self::STATE_FILE;
		if ( file_exists( $state_path ) && ! is_link( $state_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $state_path );
		}

		SWV_Logger::log( sprintf( 'Google Drive upload failed for %s: %s', $backup_id, $message ), 'ERROR' );

		return array(
			'backup_id'     => $backup_id,
			'error'         => true,
			'done'          => false,
			'message'       => $message,
			'gdrive_status' => 'failed',
		);
	}

	/**
	 * Update Google Drive metadata fields inside the local backup's manifest.json.
	 *
	 * @param string                   $job_dir          Local backup folder path.
	 * @param string                   $status           pending|uploading|uploaded|failed
	 * @param string                   $remote_folder_id Drive folder ID used.
	 * @param array<int, array>|null   $uploaded_files   Uploaded file records.
	 * @return void
	 */
	private static function update_manifest_status( $job_dir, $status, $remote_folder_id = '', $uploaded_files = null ) {
		$manifest_path = $job_dir . '/' . SWV_Backup_Engine::MANIFEST_FILE;
		if ( ! is_readable( $manifest_path ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$manifest = json_decode( (string) file_get_contents( $manifest_path ), true );
		if ( ! is_array( $manifest ) ) {
			return;
		}

		$manifest['gdrive_status'] = $status;
		if ( '' !== $remote_folder_id ) {
			$manifest['gdrive_folder_id'] = $remote_folder_id;
		}
		if ( is_array( $uploaded_files ) ) {
			$manifest['gdrive_uploaded_files'] = $uploaded_files;
			$manifest['gdrive_uploaded_at']    = gmdate( 'c' );
		}

		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
			: json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $manifest_path, (string) $json, LOCK_EX );
	}

	/**
	 * Calculate overall upload progress percentage.
	 *
	 * @param array<string, mixed> $state Upload state.
	 * @return int
	 */
	private static function calculate_progress( array $state ) {
		$total    = max( 1, (int) ( $state['total_bytes'] ?? 1 ) );
		$uploaded = min( $total, (int) ( $state['uploaded_bytes'] ?? 0 ) );

		return max( 1, min( 99, (int) round( ( $uploaded / $total ) * 100 ) ) );
	}

	/**
	 * Load gdrive-upload-state.json.
	 *
	 * @param string $job_dir Local backup job folder.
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
	 * Save gdrive-upload-state.json.
	 *
	 * @param string               $job_dir Local backup job folder.
	 * @param array<string, mixed> $state   Upload state.
	 * @return bool
	 */
	private static function save_state( $job_dir, array $state ) {
		$json = function_exists( 'wp_json_encode' )
			? wp_json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
			: json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false !== file_put_contents( $job_dir . '/' . self::STATE_FILE, (string) $json, LOCK_EX );
	}
}
