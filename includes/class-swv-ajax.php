<?php
/**
 * AJAX router for Simple WP Vault.
 *
 * All plugin communication uses admin-ajax.php (wp_ajax_swv_*).
 * Strictly zero custom REST API routes and zero wp_ajax_nopriv_* hooks.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers authenticated wp_ajax_swv_* handlers for the admin interface.
 */
class SWV_Ajax {

	/**
	 * Register all AJAX actions for logged-in administrators.
	 *
	 * @return void
	 */
	public function init() {
		foreach ( $this->get_actions() as $action => $callback ) {
			add_action( 'wp_ajax_' . $action, array( $this, $callback ) );
		}
	}

	/**
	 * Map wp_ajax action slugs to handler method names.
	 *
	 * @return array<string, string>
	 */
	protected function get_actions() {
		return array(
			'swv_save_settings' => 'handle_save_settings',
			'swv_run_retention' => 'handle_run_retention',
			'swv_get_logs'      => 'handle_get_logs',
			'swv_clear_logs'    => 'handle_clear_logs',
			'swv_start_backup'  => 'handle_start_backup',
			'swv_step_backup'   => 'handle_step_backup',
			'swv_cancel_backup' => 'handle_cancel_backup',
			'swv_list_backups'  => 'handle_list_backups',
			'swv_delete_backup'  => 'handle_delete_backup',
			'swv_download_file'  => 'handle_download_file',
			'swv_start_restore'          => 'handle_start_restore',
			'swv_step_restore'           => 'handle_step_restore',
			'swv_cancel_restore'         => 'handle_cancel_restore',
			'swv_save_gdrive_settings'   => 'handle_save_gdrive_settings',
			'swv_gdrive_test_connection' => 'handle_gdrive_test_connection',
			'swv_gdrive_disconnect'      => 'handle_gdrive_disconnect',
			'swv_start_gdrive_upload'    => 'handle_start_gdrive_upload',
			'swv_step_gdrive_upload'     => 'handle_step_gdrive_upload',
		);
	}

	/**
	 * Initialize a new backup job and return backup_id + initial progress.
	 *
	 * @return void
	 */
	public function handle_start_backup() {
		$this->verify_request();

		$result = SWV_Backup_Engine::start_backup();

		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				500
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Run the next single step for an active backup job.
	 *
	 * @return void
	 */
	public function handle_step_backup() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( ! SWV_Backup_Engine::is_valid_backup_id( $backup_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid backup ID.', 'simple-wp-vault' ),
				),
				400
			);
		}

		$result = SWV_Backup_Engine::run_step( $backup_id );

		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				500
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Cancel an active backup job and clean up its temporary directory.
	 *
	 * @return void
	 */
	public function handle_cancel_backup() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		$result = SWV_Backup_Engine::cancel_backup( $backup_id );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				400
			);
		}

		wp_send_json_success(
			array(
				'message' => $result['message'],
			)
		);
	}

	/**
	 * Return all local backup sets (newest first) with formatted metadata.
	 *
	 * @return void
	 */
	public function handle_list_backups() {
		$this->verify_request();

		$backups = SWV_Backup_Engine::list_backups();
		$items   = array();

		foreach ( $backups as $backup ) {
			$backup['total_size_formatted'] = SWV_Backup_Engine::format_bytes( $backup['total_size'] );
			$backup['db_size_formatted']    = SWV_Backup_Engine::format_bytes( $backup['db_size'] );
			$backup['db_download_url']      = '' !== $backup['db_file']
				? SWV_Admin::get_download_url( $backup['backup_id'], $backup['db_file'] )
				: '';

			$parts = array();
			foreach ( $backup['content_parts'] as $part ) {
				$part_file = isset( $part['file'] ) ? basename( (string) $part['file'] ) : '';
				if ( '' === $part_file ) {
					continue;
				}
				$part_size = isset( $part['size'] ) ? (int) $part['size'] : 0;
				$parts[]   = array(
					'file'           => $part_file,
					'size'           => $part_size,
					'size_formatted' => SWV_Backup_Engine::format_bytes( $part_size ),
					'download_url'   => SWV_Admin::get_download_url( $backup['backup_id'], $part_file ),
				);
			}

			$backup['content_parts'] = $parts;
			$items[]                 = $backup;
		}

		wp_send_json_success(
			array(
				'backups' => $items,
				'count'   => count( $items ),
			)
		);
	}

	/**
	 * Delete a specific local backup set by backup_id.
	 *
	 * @return void
	 */
	public function handle_delete_backup() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		$result = SWV_Backup_Engine::delete_backup( $backup_id );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				400
			);
		}

		wp_send_json_success(
			array(
				'message' => $result['message'],
			)
		);
	}

	/**
	 * Stream a single backup archive file safely through PHP.
	 *
	 * Verifies nonce, manage_options capability, basename sanitization,
	 * filename whitelist, and realpath() containment inside the backup directory.
	 *
	 * @return void
	 */
	public function handle_download_file() {
		$this->verify_request();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified in verify_request().
		$backup_id = isset( $_REQUEST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['backup_id'] ) ) : '';
		$raw_file  = isset( $_REQUEST['file'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['file'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$filename  = basename( $raw_file );
		$file_path = SWV_Backup_Engine::get_downloadable_file_path( $backup_id, $filename );

		if ( false === $file_path ) {
			wp_die(
				esc_html__( 'Requested backup file was not found or access was denied.', 'simple-wp-vault' ),
				esc_html__( 'Download Error', 'simple-wp-vault' ),
				array( 'response' => 403 )
			);
		}

		$file_size = filesize( $file_path );
		$ext       = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$mime      = 'zip' === $ext ? 'application/zip' : ( 'gz' === $ext ? 'application/gzip' : 'application/octet-stream' );

		$download_name = $backup_id . '-' . $filename;

		// Close any active output buffers so large downloads do not exhaust memory.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@set_time_limit( 0 );
		}

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', basename( $download_name ) ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: no-store, private' );

		if ( false !== $file_size ) {
			header( 'Content-Length: ' . (string) $file_size );
		}

		// Stream file in 1 MB chunks to stay memory-safe.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file_path, 'rb' );
		if ( false !== $handle ) {
			while ( ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				echo fread( $handle, 1048576 );
				if ( ob_get_level() > 0 ) {
					ob_flush();
				}
				flush();
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $handle );
		}

		exit;
	}

	/**
	 * Initialize a one-click restore job for a selected local backup set.
	 *
	 * @return void
	 */
	public function handle_start_restore() {
		$this->verify_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';
		$confirmed = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '1' !== $confirmed ) {
			wp_send_json_error(
				array(
					'message' => __( 'Please confirm that you understand restoring will overwrite your current database and wp-content files.', 'simple-wp-vault' ),
				),
				400
			);
		}

		if ( ! SWV_Backup_Engine::is_valid_backup_id( $backup_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Please select a valid completed backup set.', 'simple-wp-vault' ),
				),
				400
			);
		}

		$result = SWV_Restore_Engine::start_restore( $backup_id );

		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Run the next single step of the active restore job.
	 *
	 * @return void
	 */
	public function handle_step_restore() {
		$this->verify_request();

		$result = SWV_Restore_Engine::run_step();

		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				500
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Cancel the active restore job and clean up lock/state files.
	 *
	 * @return void
	 */
	public function handle_cancel_restore() {
		$this->verify_request();

		$result = SWV_Restore_Engine::cancel_restore();

		wp_send_json_success(
			array(
				'message' => $result['message'],
			)
		);
	}

	/**
	 * Save Google Drive BYO OAuth credentials and target Folder ID.
	 *
	 * Never echoes client_secret back to the browser.
	 *
	 * @return void
	 */
	public function handle_save_gdrive_settings() {
		$this->verify_request();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$client_id     = isset( $_POST['gdrive_client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['gdrive_client_id'] ) ) : '';
		$client_secret = isset( $_POST['gdrive_client_secret'] ) ? wp_unslash( $_POST['gdrive_client_secret'] ) : '';
		$folder_id     = isset( $_POST['gdrive_folder_id'] ) ? sanitize_text_field( wp_unslash( $_POST['gdrive_folder_id'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$status   = SWV_GDrive_Auth::save_credentials( $client_id, is_string( $client_secret ) ? $client_secret : '', $folder_id );
		$auth_url = $status['has_credentials'] ? SWV_GDrive_Auth::get_auth_url() : '';

		wp_send_json_success(
			array(
				'message'  => __( 'Google Drive credentials saved.', 'simple-wp-vault' ),
				'status'   => $status,
				'auth_url' => $auth_url ?: '',
			)
		);
	}

	/**
	 * Test Google Drive OAuth token validity and target folder access.
	 *
	 * @return void
	 */
	public function handle_gdrive_test_connection() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$folder_id = isset( $_POST['gdrive_folder_id'] ) ? sanitize_text_field( wp_unslash( $_POST['gdrive_folder_id'] ) ) : '';
		$result    = SWV_GDrive_Auth::test_folder_access( $folder_id );

		if ( empty( $result['success'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Disconnect Google Drive by clearing stored tokens (remote files untouched).
	 *
	 * @return void
	 */
	public function handle_gdrive_disconnect() {
		$this->verify_request();

		SWV_GDrive_Auth::disconnect();

		wp_send_json_success(
			array(
				'message' => __( 'Google Drive disconnected. Your remote backup files remain safe on Google Drive.', 'simple-wp-vault' ),
				'status'  => SWV_GDrive_Auth::get_public_status(),
			)
		);
	}

	/**
	 * Initialize a resumable Google Drive upload for a completed backup set.
	 *
	 * @return void
	 */
	public function handle_start_gdrive_upload() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( ! SWV_Backup_Engine::is_valid_backup_id( $backup_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid backup ID.', 'simple-wp-vault' ),
				),
				400
			);
		}

		$result = SWV_GDrive_Uploader::start_upload( $backup_id );

		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Upload the next 2 MB resumable chunk for an active Google Drive upload.
	 *
	 * @return void
	 */
	public function handle_step_gdrive_upload() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( ! SWV_Backup_Engine::is_valid_backup_id( $backup_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid backup ID.', 'simple-wp-vault' ),
				),
				400
			);
		}

		$result = SWV_GDrive_Uploader::upload_step( $backup_id );

		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error(
				array(
					'message' => $result['message'],
				),
				500
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Save schedule or general settings, reschedule WP-Cron, and return updated next runs.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		$this->verify_request();

		$allowed_keys = array(
			'backup_frequency',
			'backup_time',
			'local_retention_enabled',
			'local_keep_count',
			'gdrive_schedule_enabled',
			'gdrive_upload_frequency',
			'gdrive_upload_time',
			'chunk_size_mb',
			'custom_exclusions',
		);

		$input = array();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		foreach ( $allowed_keys as $key ) {
			if ( array_key_exists( $key, $_POST ) ) {
				$raw           = wp_unslash( $_POST[ $key ] );
				$input[ $key ] = is_string( $raw ) ? $raw : '';
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( empty( $input ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'No valid settings were submitted.', 'simple-wp-vault' ),
				),
				400
			);
		}

		$updated = SWV_Activator::update_settings( $input );
		SWV_Scheduler::reschedule_all( $updated );
		$next_runs = SWV_Scheduler::get_next_runs( $updated );

		SWV_Logger::log(
			sprintf(
				'Settings updated (fields: %s). WP-Cron schedules synchronized.',
				implode( ', ', array_keys( $input ) )
			),
			'INFO'
		);

		wp_send_json_success(
			array(
				'message'    => __( 'Settings saved and schedules updated.', 'simple-wp-vault' ),
				'settings'   => array(
					'backup_frequency'        => $updated['backup_frequency'],
					'backup_time'             => $updated['backup_time'],
					'local_retention_enabled' => $updated['local_retention_enabled'],
					'local_keep_count'        => $updated['local_keep_count'],
					'gdrive_schedule_enabled' => $updated['gdrive_schedule_enabled'],
					'gdrive_upload_frequency' => $updated['gdrive_upload_frequency'],
					'gdrive_upload_time'      => $updated['gdrive_upload_time'],
					'chunk_size_mb'           => $updated['chunk_size_mb'],
					'custom_exclusions'       => $updated['custom_exclusions'],
				),
				'next_runs'  => $next_runs,
				'exclusions' => SWV_Activator::get_effective_exclusions( $updated ),
			)
		);
	}

	/**
	 * Trigger local-only retention cleanup and return summary stats.
	 *
	 * @return void
	 */
	public function handle_run_retention() {
		$this->verify_request();

		$summary = SWV_Retention::cleanup( false );

		if ( ! empty( $summary['disabled'] ) ) {
			wp_send_json_error(
				array(
					'message' => $summary['message'],
					'summary' => $summary,
				),
				400
			);
		}

		SWV_Logger::log(
			sprintf(
				'Manual local retention cleanup finished (deleted: %d, kept: %d, skipped: %d, errors: %d).',
				(int) $summary['deleted_count'],
				(int) $summary['kept_count'],
				(int) $summary['skipped_count'],
				count( $summary['errors'] )
			),
			empty( $summary['errors'] ) ? 'INFO' : 'WARNING'
		);

		wp_send_json_success(
			array(
				'message' => $summary['message'],
				'summary' => $summary,
			)
		);
	}

	/**
	 * Return recent lines from the protected plugin log file.
	 *
	 * @return void
	 */
	public function handle_get_logs() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verify_request().
		$limit = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 100;
		$limit = max( 10, min( 500, $limit ) );
		$lines = SWV_Logger::get_recent_logs( $limit );

		wp_send_json_success(
			array(
				'lines'   => $lines,
				'count'   => count( $lines ),
				'message' => __( 'Logs refreshed.', 'simple-wp-vault' ),
			)
		);
	}

	/**
	 * Clear the plugin log file.
	 *
	 * @return void
	 */
	public function handle_clear_logs() {
		$this->verify_request();

		$cleared = SWV_Logger::clear_logs();

		if ( ! $cleared ) {
			wp_send_json_error(
				array(
					'message' => __( 'Could not clear the log file. Check directory permissions.', 'simple-wp-vault' ),
				),
				500
			);
		}

		wp_send_json_success(
			array(
				'lines'   => array(),
				'count'   => 0,
				'message' => __( 'Logs cleared successfully.', 'simple-wp-vault' ),
			)
		);
	}

	/**
	 * Verify AJAX nonce and administrator capability.
	 *
	 * Every swv_* handler must call this method first.
	 *
	 * @return void
	 */
	protected function verify_request() {
		check_ajax_referer( SWV_Admin::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'You do not have permission to perform this action.', 'simple-wp-vault' ),
				),
				403
			);
		}
	}
}
