<?php
/**
 * Admin menu registration, asset loading, and tabbed dashboard UI.
 *
 * @package SimpleWPVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles the Simple WP Vault WordPress admin interface.
 */
class SWV_Admin {

	/**
	 * Top-level admin menu slug.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'simple-wp-vault';

	/**
	 * Expected hook suffix for the plugin admin screen.
	 *
	 * @var string
	 */
	const HOOK_SUFFIX = 'toplevel_page_simple-wp-vault';

	/**
	 * Dedicated nonce action for plugin AJAX requests.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'swv_admin_nonce';

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the top-level "Simple WP Vault" admin menu page.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Simple WP Vault', 'simple-wp-vault' ),
			__( 'Simple WP Vault', 'simple-wp-vault' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-database-export',
			80
		);
	}

	/**
	 * Enqueue CSS and Vanilla JS strictly on the plugin's own admin page.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( self::HOOK_SUFFIX !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'swv-admin',
			SWV_PLUGIN_URL . 'assets/css/swv-admin.css',
			array(),
			SWV_VERSION
		);

		wp_enqueue_script(
			'swv-admin',
			SWV_PLUGIN_URL . 'assets/js/swv-admin.js',
			array(),
			SWV_VERSION,
			true
		);

		wp_localize_script(
			'swv-admin',
			'swvAdminData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'slug'    => self::PAGE_SLUG,
				'version' => SWV_VERSION,
				'i18n'    => array(
					'saving'           => __( 'Saving...', 'simple-wp-vault' ),
					'runningCleanup'   => __( 'Running cleanup...', 'simple-wp-vault' ),
					'loadingLogs'      => __( 'Loading...', 'simple-wp-vault' ),
					'confirmClearLogs' => __( 'Clear all activity log entries?', 'simple-wp-vault' ),
					'noLogs'           => __( 'No log entries recorded yet.', 'simple-wp-vault' ),
					'requestFailed'    => __( 'Request failed. Please check your connection and try again.', 'simple-wp-vault' ),
					'entriesSuffix'       => __( 'entries', 'simple-wp-vault' ),
					'entrySingular'       => __( 'entry', 'simple-wp-vault' ),
					'startingBackup'      => __( 'Starting backup...', 'simple-wp-vault' ),
					'cancellingBackup'    => __( 'Cancelling...', 'simple-wp-vault' ),
					'confirmCancelBackup' => __( 'Cancel the active backup and remove temporary files?', 'simple-wp-vault' ),
					'confirmDeleteBackup' => __( 'Permanently delete this local backup set? Google Drive copies are never deleted.', 'simple-wp-vault' ),
					'noBackups'           => __( 'No local backups found yet. Click "Create Backup Now" to create your first backup.', 'simple-wp-vault' ),
					'statusComplete'      => __( 'Complete', 'simple-wp-vault' ),
					'statusIncomplete'    => __( 'Incomplete', 'simple-wp-vault' ),
					'statusInProgress'    => __( 'In Progress', 'simple-wp-vault' ),
					'deleteLabel'         => __( 'Delete', 'simple-wp-vault' ),
					'backupCountSingular'   => __( 'backup', 'simple-wp-vault' ),
					'backupCountPlural'     => __( 'backups', 'simple-wp-vault' ),
					'startingRestore'       => __( 'Validating backup...', 'simple-wp-vault' ),
					'cancellingRestore'     => __( 'Cancelling restore...', 'simple-wp-vault' ),
					'confirmCancelRestore'  => __( 'Cancel the active restore job? Note: files or tables already processed will not be automatically rolled back.', 'simple-wp-vault' ),
					'restoreConfirmNeeded'  => __( 'Please check the confirmation box before starting restore.', 'simple-wp-vault' ),
					'urlReplaceYes'         => __( 'URL replacement will run automatically', 'simple-wp-vault' ),
					'urlReplaceNo'          => __( 'Same site URL (no URL replacement needed)', 'simple-wp-vault' ),
					'gdriveConnected'       => SWV_GDrive_Auth::is_connected(),
					'testingConnection'     => __( 'Testing folder access...', 'simple-wp-vault' ),
					'disconnecting'         => __( 'Disconnecting...', 'simple-wp-vault' ),
					'confirmDisconnect'     => __( 'Disconnect Google Drive from this site? Your uploaded backup files on Google Drive will NOT be deleted.', 'simple-wp-vault' ),
					'copied'                => __( 'Redirect URI copied to clipboard!', 'simple-wp-vault' ),
					'copyFailed'            => __( 'Could not auto-copy. Please select and copy the Redirect URI manually.', 'simple-wp-vault' ),
					'uploadToDrive'         => __( 'Upload to Drive', 'simple-wp-vault' ),
					'startingUpload'        => __( 'Starting Drive upload...', 'simple-wp-vault' ),
					'gdriveUploaded'        => __( 'Uploaded', 'simple-wp-vault' ),
					'gdriveUploading'       => __( 'Uploading', 'simple-wp-vault' ),
					'gdriveFailed'          => __( 'Failed', 'simple-wp-vault' ),
					'gdrivePending'         => __( 'Not Uploaded', 'simple-wp-vault' ),
					'connectFirst'          => __( 'Connect Google Drive first', 'simple-wp-vault' ),
				),
			)
		);
	}

	/**
	 * Build a nonce-protected admin-ajax.php download URL for a backup artifact.
	 *
	 * @param string $backup_id Backup job identifier.
	 * @param string $filename  Archive filename.
	 * @return string
	 */
	public static function get_download_url( $backup_id, $filename ) {
		return add_query_arg(
			array(
				'action'    => 'swv_download_file',
				'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
				'backup_id' => $backup_id,
				'file'      => basename( $filename ),
			),
			admin_url( 'admin-ajax.php' )
		);
	}

	/**
	 * Return the ordered list of admin navigation tabs.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function get_tabs() {
		return array(
			'backups'  => array(
				'label'       => __( 'Backups', 'simple-wp-vault' ),
				'description' => '',
			),
			'schedule' => array(
				'label'       => __( 'Schedule', 'simple-wp-vault' ),
				'description' => '',
			),
			'gdrive'   => array(
				'label'       => __( 'Google Drive', 'simple-wp-vault' ),
				'description' => '',
			),
			'restore'  => array(
				'label'       => __( 'Restore', 'simple-wp-vault' ),
				'description' => '',
			),
			'settings' => array(
				'label'       => __( 'Settings', 'simple-wp-vault' ),
				'description' => '',
			),
			'logs'     => array(
				'label'       => __( 'Logs', 'simple-wp-vault' ),
				'description' => '',
			),
		);
	}

	/**
	 * Render the plugin admin page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'simple-wp-vault' ) );
		}

		$tabs = $this->get_tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'backups';
		$active_tab    = array_key_exists( $requested_tab, $tabs ) ? $requested_tab : 'backups';
		$env_status    = SWV_Storage::get_environment_status();
		$settings      = SWV_Activator::get_settings();
		?>
		<div class="wrap swv-wrap" id="swv-admin-app">
			<div class="swv-header">
				<h1 class="swv-title">
					<span class="dashicons dashicons-database-export" aria-hidden="true"></span>
					<?php esc_html_e( 'Simple WP Vault', 'simple-wp-vault' ); ?>
				</h1>
				<span class="swv-version-badge">
					<?php
					printf(
						/* translators: %s: plugin version number */
						esc_html__( 'v%s', 'simple-wp-vault' ),
						esc_html( SWV_VERSION )
					);
					?>
				</span>
			</div>

			<?php $this->render_environment_banner( $env_status ); ?>

			<nav class="nav-tab-wrapper swv-nav-tabs" aria-label="<?php esc_attr_e( 'Simple WP Vault Sections', 'simple-wp-vault' ); ?>">
				<?php foreach ( $tabs as $tab_key => $tab ) : ?>
					<?php
					$tab_url = add_query_arg(
						array(
							'page' => self::PAGE_SLUG,
							'tab'  => $tab_key,
						),
						admin_url( 'admin.php' )
					);
					$classes = 'nav-tab' . ( $active_tab === $tab_key ? ' nav-tab-active' : '' );
					?>
					<a
						href="<?php echo esc_url( $tab_url ); ?>"
						class="<?php echo esc_attr( $classes ); ?>"
						<?php echo $active_tab === $tab_key ? 'aria-current="page"' : ''; ?>
					>
						<?php echo esc_html( $tab['label'] ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="swv-panel" role="region" aria-label="<?php echo esc_attr( $tabs[ $active_tab ]['label'] ); ?>">
				<div id="swv-toast" class="swv-toast" role="status" aria-live="polite" hidden></div>

				<?php
				switch ( $active_tab ) {
					case 'backups':
						$this->render_backups_tab( $settings );
						break;
					case 'schedule':
						$this->render_schedule_tab( $settings );
						break;
					case 'gdrive':
						$this->render_gdrive_tab();
						break;
					case 'restore':
						$this->render_restore_tab();
						break;
					case 'settings':
						$this->render_settings_tab( $settings );
						break;
					case 'logs':
						$this->render_logs_tab();
						break;
					default:
						$this->render_placeholder_tab( $tabs[ $active_tab ]['label'], $tabs[ $active_tab ]['description'] );
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Backups tab with manual trigger, progress bar, and history table.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private function render_backups_tab( array $settings ) {
		$backups          = SWV_Backup_Engine::list_backups();
		$count            = count( $backups );
		$chunk_mb         = isset( $settings['chunk_size_mb'] ) ? (int) $settings['chunk_size_mb'] : 50;
		$tz_label         = SWV_Scheduler::get_next_runs( $settings )['timezone'];
		$gdrive_connected = SWV_GDrive_Auth::is_connected();
		?>
		<div class="swv-panel-header">
			<h2><?php esc_html_e( 'Local Backups', 'simple-wp-vault' ); ?></h2>
			<span id="swv-backup-count" class="swv-phase-tag">
				<?php
				printf(
					/* translators: %d: number of local backup sets */
					esc_html( _n( '%d backup', '%d backups', $count, 'simple-wp-vault' ) ),
					(int) $count
				);
				?>
			</span>
		</div>

		<div class="swv-backup-hero">
			<div class="swv-backup-hero-info">
				<p>
					<?php
					printf(
						/* translators: %d: chunk size in MB */
						esc_html__( 'Creates separate database.sql.gz and chunked wp-content-part-N.zip archives (up to %d MB per part) inside the protected backup directory.', 'simple-wp-vault' ),
						(int) $chunk_mb
					);
					?>
				</p>
			</div>
			<div class="swv-inline-controls">
				<button type="button" class="button button-primary button-hero" id="swv-start-backup-btn">
					<?php esc_html_e( 'Create Backup Now', 'simple-wp-vault' ); ?>
				</button>
			</div>
		</div>

		<section id="swv-progress-panel" class="swv-progress-panel" aria-live="polite" hidden>
			<div class="swv-progress-header">
				<strong id="swv-progress-phase"><?php esc_html_e( 'Preparing backup...', 'simple-wp-vault' ); ?></strong>
				<span id="swv-progress-percent" class="swv-progress-percent">0%</span>
			</div>
			<div class="swv-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="swv-progress-track">
				<div id="swv-progress-fill" class="swv-progress-fill" style="width: 0%;"></div>
			</div>
			<div class="swv-progress-footer">
				<span id="swv-progress-message" class="swv-progress-message"><?php esc_html_e( 'Initializing...', 'simple-wp-vault' ); ?></span>
				<button type="button" class="button swv-button-danger" id="swv-cancel-backup-btn">
					<?php esc_html_e( 'Cancel Backup', 'simple-wp-vault' ); ?>
				</button>
			</div>
		</section>

		<section id="swv-gdrive-progress-panel" class="swv-progress-panel swv-progress-panel--drive" aria-live="polite" hidden>
			<div class="swv-progress-header">
				<strong id="swv-gdrive-progress-phase"><?php esc_html_e( 'Uploading to Google Drive...', 'simple-wp-vault' ); ?></strong>
				<span id="swv-gdrive-progress-percent" class="swv-progress-percent">0%</span>
			</div>
			<div class="swv-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="swv-gdrive-progress-track">
				<div id="swv-gdrive-progress-fill" class="swv-progress-fill swv-progress-fill--drive" style="width: 0%;"></div>
			</div>
			<div class="swv-progress-footer">
				<span id="swv-gdrive-progress-message" class="swv-progress-message"><?php esc_html_e( 'Initializing resumable upload...', 'simple-wp-vault' ); ?></span>
			</div>
		</section>

		<div class="swv-table-wrap">
			<table class="wp-list-table widefat fixed striped swv-backups-table">
				<thead>
					<tr>
						<th scope="col" class="swv-col-date">
							<?php
							printf(
								/* translators: %s: site timezone */
								esc_html__( 'Date / Time (%s)', 'simple-wp-vault' ),
								esc_html( $tz_label )
							);
							?>
						</th>
						<th scope="col" class="swv-col-id"><?php esc_html_e( 'Backup ID', 'simple-wp-vault' ); ?></th>
						<th scope="col" class="swv-col-size"><?php esc_html_e( 'Total Size', 'simple-wp-vault' ); ?></th>
						<th scope="col" class="swv-col-status"><?php esc_html_e( 'Status', 'simple-wp-vault' ); ?></th>
						<th scope="col" class="swv-col-gdrive"><?php esc_html_e( 'Google Drive', 'simple-wp-vault' ); ?></th>
						<th scope="col" class="swv-col-files"><?php esc_html_e( 'Archives & Downloads', 'simple-wp-vault' ); ?></th>
						<th scope="col" class="swv-col-actions"><?php esc_html_e( 'Actions', 'simple-wp-vault' ); ?></th>
					</tr>
				</thead>
				<tbody id="swv-backups-tbody">
					<?php if ( empty( $backups ) ) : ?>
						<tr class="swv-empty-row">
							<td colspan="7"><?php esc_html_e( 'No local backups found yet. Click "Create Backup Now" to create your first backup.', 'simple-wp-vault' ); ?></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $backups as $backup ) : ?>
							<?php
							$status       = isset( $backup['status'] ) ? (string) $backup['status'] : 'incomplete';
							$badge_class  = 'complete' === $status ? 'is-ok' : ( 'in_progress' === $status ? 'is-warn' : 'is-error' );
							$status_label = 'complete' === $status
								? __( 'Complete', 'simple-wp-vault' )
								: ( 'in_progress' === $status ? __( 'In Progress', 'simple-wp-vault' ) : __( 'Incomplete', 'simple-wp-vault' ) );

							$gd_status = isset( $backup['gdrive_status'] ) ? (string) $backup['gdrive_status'] : 'pending';
							$gd_class  = 'uploaded' === $gd_status ? 'is-ok' : ( 'uploading' === $gd_status ? 'is-warn' : ( 'failed' === $gd_status ? 'is-error' : 'is-muted' ) );
							$gd_label  = 'uploaded' === $gd_status
								? __( 'Uploaded', 'simple-wp-vault' )
								: ( 'uploading' === $gd_status ? __( 'Uploading', 'simple-wp-vault' ) : ( 'failed' === $gd_status ? __( 'Failed', 'simple-wp-vault' ) : __( 'Not Uploaded', 'simple-wp-vault' ) ) );
							?>
							<tr data-backup-id="<?php echo esc_attr( $backup['backup_id'] ); ?>">
								<td><?php echo esc_html( $backup['date_formatted'] ); ?></td>
								<td><code class="swv-code-path"><?php echo esc_html( $backup['backup_id'] ); ?></code></td>
								<td><?php echo esc_html( SWV_Backup_Engine::format_bytes( $backup['total_size'] ) ); ?></td>
								<td>
									<span class="swv-status-badge <?php echo esc_attr( $badge_class ); ?>">
										<?php echo esc_html( $status_label ); ?>
									</span>
								</td>
								<td>
									<span class="swv-status-badge <?php echo esc_attr( $gd_class ); ?>">
										<?php echo esc_html( $gd_label ); ?>
									</span>
								</td>
								<td>
									<div class="swv-download-links">
										<?php if ( '' !== $backup['db_file'] ) : ?>
											<a
												href="<?php echo esc_url( self::get_download_url( $backup['backup_id'], $backup['db_file'] ) ); ?>"
												class="swv-download-chip"
											>
												<?php
												printf(
													'%1$s (%2$s)',
													esc_html( $backup['db_file'] ),
													esc_html( SWV_Backup_Engine::format_bytes( $backup['db_size'] ) )
												);
												?>
											</a>
										<?php endif; ?>
										<?php foreach ( $backup['content_parts'] as $part ) : ?>
											<?php $part_file = isset( $part['file'] ) ? basename( (string) $part['file'] ) : ''; ?>
											<?php if ( '' !== $part_file ) : ?>
												<a
													href="<?php echo esc_url( self::get_download_url( $backup['backup_id'], $part_file ) ); ?>"
													class="swv-download-chip"
												>
													<?php
													printf(
														'%1$s (%2$s)',
														esc_html( $part_file ),
														esc_html( SWV_Backup_Engine::format_bytes( isset( $part['size'] ) ? (int) $part['size'] : 0 ) )
													);
													?>
												</a>
											<?php endif; ?>
										<?php endforeach; ?>
										<?php if ( '' === $backup['db_file'] && empty( $backup['content_parts'] ) ) : ?>
											<span class="swv-muted">—</span>
										<?php endif; ?>
									</div>
								</td>
								<td>
									<div class="swv-row-actions">
										<?php if ( 'complete' === $status ) : ?>
											<button
												type="button"
												class="button button-small button-secondary swv-upload-drive-btn"
												data-backup-id="<?php echo esc_attr( $backup['backup_id'] ); ?>"
												<?php echo ! $gdrive_connected ? 'disabled title="' . esc_attr__( 'Connect Google Drive first', 'simple-wp-vault' ) . '"' : ''; ?>
											>
												<?php esc_html_e( 'Upload to Drive', 'simple-wp-vault' ); ?>
											</button>
										<?php endif; ?>
										<button
											type="button"
											class="button button-small swv-button-danger swv-delete-backup-btn"
											data-backup-id="<?php echo esc_attr( $backup['backup_id'] ); ?>"
										>
											<?php esc_html_e( 'Delete', 'simple-wp-vault' ); ?>
										</button>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the Google Drive Bring-Your-Own OAuth 2.0 tab.
	 *
	 * @return void
	 */
	private function render_gdrive_tab() {
		$status   = SWV_GDrive_Auth::get_public_status();
		$flash    = SWV_GDrive_Auth::consume_flash_notice();
		$auth_url = $status['has_credentials'] ? SWV_GDrive_Auth::get_auth_url() : '';
		?>
		<div class="swv-panel-header">
			<h2><?php esc_html_e( 'Google Drive Integration (BYO OAuth 2.0)', 'simple-wp-vault' ); ?></h2>
			<span id="swv-gdrive-status-badge" class="swv-status-badge <?php echo $status['connected'] ? 'is-ok' : 'is-warn'; ?>">
				<?php
				if ( $status['connected'] ) {
					echo '' !== $status['connected_email']
						? esc_html(
							sprintf(
								/* translators: %s: connected Google email */
								__( 'Connected as %s', 'simple-wp-vault' ),
								$status['connected_email']
							)
						)
						: esc_html__( 'Connected', 'simple-wp-vault' );
				} else {
					esc_html_e( 'Not Connected', 'simple-wp-vault' );
				}
				?>
			</span>
		</div>

		<?php if ( is_array( $flash ) && ! empty( $flash['message'] ) ) : ?>
			<?php $flash_type = 'success' === ( $flash['type'] ?? '' ) ? 'is-success' : 'is-error'; ?>
			<div class="swv-toast <?php echo esc_attr( $flash_type ); ?>" role="status">
				<?php echo esc_html( (string) $flash['message'] ); ?>
			</div>
		<?php endif; ?>

		<div class="swv-callout">
			<strong><?php esc_html_e( 'Remote Retention Guarantee:', 'simple-wp-vault' ); ?></strong>
			<?php esc_html_e( 'Retention rules apply to local server backups only. Files uploaded to Google Drive are never auto-deleted.', 'simple-wp-vault' ); ?>
		</div>

		<form id="swv-gdrive-form" class="swv-form" novalidate>
			<table class="form-table swv-form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row">
							<label for="swv-gdrive-redirect-uri"><?php esc_html_e( 'Authorized Redirect URI', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<div class="swv-inline-controls swv-redirect-row">
								<input
									type="text"
									id="swv-gdrive-redirect-uri"
									class="regular-text code swv-input-wide"
									value="<?php echo esc_attr( $status['redirect_uri'] ); ?>"
									readonly
								>
								<button type="button" class="button button-secondary" id="swv-copy-redirect-btn">
									<?php esc_html_e( 'Copy', 'simple-wp-vault' ); ?>
								</button>
							</div>
							<p class="description"><?php esc_html_e( 'Paste this exact URL into your Google Cloud OAuth 2.0 Web Client ID under Authorized redirect URIs.', 'simple-wp-vault' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="swv-gdrive-client-id"><?php esc_html_e( 'Client ID', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<input
								type="text"
								id="swv-gdrive-client-id"
								name="gdrive_client_id"
								class="regular-text swv-input-wide"
								value="<?php echo esc_attr( $status['client_id'] ); ?>"
								autocomplete="off"
								placeholder="123456789-abcdef.apps.googleusercontent.com"
							>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="swv-gdrive-client-secret"><?php esc_html_e( 'Client Secret', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<input
								type="password"
								id="swv-gdrive-client-secret"
								name="gdrive_client_secret"
								class="regular-text swv-input-wide"
								value=""
								autocomplete="new-password"
								placeholder="<?php echo $status['has_secret'] ? esc_attr( SWV_GDrive_Auth::SECRET_MASK ) : esc_attr__( 'Enter Google OAuth Client Secret', 'simple-wp-vault' ); ?>"
							>
							<p class="description">
								<?php
								echo $status['has_secret']
									? esc_html__( 'A Client Secret is already saved. Leave blank to keep the existing secret.', 'simple-wp-vault' )
									: esc_html__( 'Stored privately inside WordPress options and never exposed to front-end JavaScript or logs.', 'simple-wp-vault' );
								?>
							</p>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="swv-gdrive-folder-id"><?php esc_html_e( 'Google Drive Folder ID', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<input
								type="text"
								id="swv-gdrive-folder-id"
								name="gdrive_folder_id"
								class="regular-text code swv-input-wide"
								value="<?php echo esc_attr( $status['folder_id'] ); ?>"
								autocomplete="off"
								placeholder="1AbCdEfGhIjKlMnOpQrStUvWxYz"
							>
							<p class="description">
								<?php esc_html_e( 'Open your target folder in Google Drive and copy the ID after /folders/ in the URL (or paste the full folder URL).', 'simple-wp-vault' ); ?>
							</p>
						</td>
					</tr>
				</tbody>
			</table>

			<div class="swv-actions-bar">
				<button type="submit" class="button button-primary" id="swv-save-gdrive-btn">
					<?php esc_html_e( 'Save Credentials', 'simple-wp-vault' ); ?>
				</button>

				<a
					href="<?php echo esc_url( $auth_url ?: '#' ); ?>"
					class="button button-secondary"
					id="swv-connect-gdrive-btn"
					<?php echo ! $auth_url ? 'aria-disabled="true" hidden' : ''; ?>
				>
					<?php echo $status['connected'] ? esc_html__( 'Reconnect Google Drive', 'simple-wp-vault' ) : esc_html__( 'Connect Google Drive', 'simple-wp-vault' ); ?>
				</a>

				<button
					type="button"
					class="button button-secondary"
					id="swv-test-gdrive-btn"
					<?php echo ! $status['connected'] ? 'disabled' : ''; ?>
				>
					<?php esc_html_e( 'Test Folder Access', 'simple-wp-vault' ); ?>
				</button>

				<button
					type="button"
					class="button swv-button-danger"
					id="swv-disconnect-gdrive-btn"
					<?php echo ! $status['connected'] ? 'hidden' : ''; ?>
				>
					<?php esc_html_e( 'Disconnect', 'simple-wp-vault' ); ?>
				</button>
			</div>
		</form>

		<details class="swv-guide-details">
			<summary class="swv-guide-summary">
				<?php esc_html_e( 'Quick Google Cloud Setup Guide', 'simple-wp-vault' ); ?>
			</summary>
			<div class="swv-guide-body">
				<ol class="swv-guide-steps">
					<li>
						<strong><?php esc_html_e( 'Create a Google Cloud Project:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Open Google Cloud Console and create (or select) a project for your site backups.', 'simple-wp-vault' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Enable the Google Drive API:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Go to APIs & Services → Library, search for "Google Drive API", and click Enable.', 'simple-wp-vault' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Configure OAuth Consent Screen:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Choose External (or Internal for Workspace), add your app name and email, and add yourself as a Test User while in testing mode.', 'simple-wp-vault' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Create OAuth 2.0 Web Client ID:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Go to APIs & Services → Credentials → Create Credentials → OAuth client ID → Web application.', 'simple-wp-vault' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Paste the Authorized Redirect URI:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Copy the Redirect URI above and paste it into Authorized redirect URIs, then click Create.', 'simple-wp-vault' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Save Credentials & Connect:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Copy your Client ID, Client Secret, and target Google Drive Folder ID into the form above, save, click Connect Google Drive, and click Test Folder Access.', 'simple-wp-vault' ); ?>
					</li>
				</ol>
			</div>
		</details>
		<?php
	}

	/**
	 * Render the Restore tab with one-click restore UI and manual migration guide.
	 *
	 * @return void
	 */
	private function render_restore_tab() {
		global $wpdb;

		$all_backups      = SWV_Backup_Engine::list_backups();
		$complete_backups = array_values(
			array_filter(
				$all_backups,
				static function ( $item ) {
					return isset( $item['status'] ) && 'complete' === $item['status'];
				}
			)
		);
		$current_urls   = SWV_Restore_Engine::get_current_urls();
		$current_url    = $current_urls['site_url'];
		$current_prefix = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_';
		$restore_locked = file_exists( SWV_Restore_Engine::get_lock_path() );
		?>
		<div class="swv-panel-header">
			<h2><?php esc_html_e( 'One-Click Restore', 'simple-wp-vault' ); ?></h2>
			<span class="swv-tz-badge">
				<?php
				printf(
					/* translators: %s: current site URL */
					esc_html__( 'Current Site: %s', 'simple-wp-vault' ),
					esc_html( $current_url )
				);
				?>
			</span>
		</div>

		<div class="swv-callout swv-callout--danger">
			<strong><?php esc_html_e( 'Safety Warning:', 'simple-wp-vault' ); ?></strong>
			<?php esc_html_e( 'Restoring a backup will overwrite your current database tables and wp-content/ files. This plugin protects wp-content/swv-backups/ and its own plugin folder while running, so your backup archives remain safe.', 'simple-wp-vault' ); ?>
		</div>

		<?php if ( $restore_locked ) : ?>
			<div class="swv-callout swv-callout--warn">
				<strong><?php esc_html_e( 'Active Restore Lock Detected:', 'simple-wp-vault' ); ?></strong>
				<?php esc_html_e( 'A restore lock file exists. If no restore is actively running, click Cancel Restore below to clear the lock.', 'simple-wp-vault' ); ?>
				<button type="button" class="button button-small swv-button-danger" id="swv-clear-restore-lock-btn">
					<?php esc_html_e( 'Cancel Restore', 'simple-wp-vault' ); ?>
				</button>
			</div>
		<?php endif; ?>

		<?php if ( empty( $complete_backups ) ) : ?>
			<div class="swv-placeholder">
				<p><?php esc_html_e( 'No completed local backups are available to restore yet. Create a backup in the Backups tab first.', 'simple-wp-vault' ); ?></p>
			</div>
		<?php else : ?>
			<form id="swv-restore-form" class="swv-form" novalidate>
				<table class="form-table swv-form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="swv-restore-backup-select"><?php esc_html_e( 'Select Backup Set', 'simple-wp-vault' ); ?></label>
							</th>
							<td>
								<select id="swv-restore-backup-select" name="backup_id" class="swv-select-wide">
									<?php foreach ( $complete_backups as $backup ) : ?>
										<?php
										$old_url     = isset( $backup['site_url'] ) ? rtrim( (string) $backup['site_url'], '/' ) : '';
										$old_prefix  = isset( $backup['table_prefix'] ) ? (string) $backup['table_prefix'] : '';
										$url_diff    = ( '' !== $old_url && $old_url !== $current_url );
										$prefix_diff = ( '' !== $old_prefix && $old_prefix !== $current_prefix );
										$label       = sprintf(
											'%1$s — %2$s (%3$s)%4$s',
											$backup['date_formatted'],
											$backup['backup_id'],
											SWV_Backup_Engine::format_bytes( $backup['total_size'] ),
											$url_diff ? ' [' . __( 'URL Replace', 'simple-wp-vault' ) . ']' : ''
										);
										?>
										<option
											value="<?php echo esc_attr( $backup['backup_id'] ); ?>"
											data-old-url="<?php echo esc_attr( $old_url ); ?>"
											data-new-url="<?php echo esc_attr( $current_url ); ?>"
											data-url-replace="<?php echo $url_diff ? '1' : '0'; ?>"
											data-old-prefix="<?php echo esc_attr( $old_prefix ); ?>"
											data-new-prefix="<?php echo esc_attr( $current_prefix ); ?>"
											data-prefix-mismatch="<?php echo $prefix_diff ? '1' : '0'; ?>"
										>
											<?php echo esc_html( $label ); ?>
										</option>
									<?php endforeach; ?>
								</select>

								<div id="swv-restore-preview" class="swv-restore-preview">
									<div>
										<span class="swv-env-label"><?php esc_html_e( 'Original Backup URL', 'simple-wp-vault' ); ?></span>
										<code id="swv-preview-old-url" class="swv-code-path">—</code>
									</div>
									<div>
										<span class="swv-env-label"><?php esc_html_e( 'Target Site URL', 'simple-wp-vault' ); ?></span>
										<code id="swv-preview-new-url" class="swv-code-path"><?php echo esc_html( $current_url ); ?></code>
									</div>
									<div class="swv-restore-preview-badge">
										<span id="swv-preview-url-badge" class="swv-status-badge is-ok">—</span>
										<span id="swv-preview-prefix-badge" class="swv-status-badge is-warn" hidden></span>
									</div>
								</div>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php esc_html_e( 'Confirmation', 'simple-wp-vault' ); ?></th>
							<td>
								<label for="swv-restore-confirm">
									<input type="checkbox" id="swv-restore-confirm" name="confirm" value="1">
									<?php esc_html_e( 'I understand this will overwrite my current database and wp-content files', 'simple-wp-vault' ); ?>
								</label>
							</td>
						</tr>
					</tbody>
				</table>

				<div class="swv-actions-bar">
					<button type="submit" class="button button-primary button-hero" id="swv-start-restore-btn" disabled>
						<?php esc_html_e( 'Start One-Click Restore', 'simple-wp-vault' ); ?>
					</button>
				</div>
			</form>
		<?php endif; ?>

		<section id="swv-restore-progress-panel" class="swv-progress-panel" aria-live="polite" hidden>
			<div class="swv-progress-header">
				<strong id="swv-restore-phase"><?php esc_html_e( 'Validating backup...', 'simple-wp-vault' ); ?></strong>
				<span id="swv-restore-percent" class="swv-progress-percent">0%</span>
			</div>
			<div class="swv-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="swv-restore-track">
				<div id="swv-restore-fill" class="swv-progress-fill" style="width: 0%;"></div>
			</div>
			<div class="swv-progress-footer">
				<span id="swv-restore-message" class="swv-progress-message"><?php esc_html_e( 'Initializing restore...', 'simple-wp-vault' ); ?></span>
				<button type="button" class="button swv-button-danger" id="swv-cancel-restore-btn">
					<?php esc_html_e( 'Cancel', 'simple-wp-vault' ); ?>
				</button>
			</div>
		</section>

		<section id="swv-restore-complete-card" class="swv-callout swv-callout--success" hidden>
			<strong><?php esc_html_e( 'Restore Completed!', 'simple-wp-vault' ); ?></strong>
			<p>
				<?php esc_html_e( 'Please log in again using the administrator credentials from the restored database. Afterward, visit Settings → Permalinks and click Save Changes if any URLs or custom post types need their rewrite rules refreshed.', 'simple-wp-vault' ); ?>
			</p>
		</section>

		<details class="swv-guide-details">
			<summary class="swv-guide-summary">
				<?php esc_html_e( 'Manual Restore / Large Site Migration Guide (Option B)', 'simple-wp-vault' ); ?>
			</summary>
			<div class="swv-guide-body">
				<p><?php esc_html_e( 'For very large sites or fresh server migrations where browser-based restore may hit hosting limits, follow these manual steps:', 'simple-wp-vault' ); ?></p>
				<ol class="swv-guide-steps">
					<li>
						<strong><?php esc_html_e( 'Upload & Extract wp-content Archives:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Upload all wp-content-part-N.zip files via FTP/SFTP or Hosting File Manager into the WordPress root directory (beside wp-config.php) and extract each part in numeric order. Each zip preserves wp-content/... relative paths.', 'simple-wp-vault' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Import Database Archive:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Import database.sql.gz (or database.sql) via phpMyAdmin, or run WP-CLI:', 'simple-wp-vault' ); ?>
						<code class="swv-code-path">gunzip -c database.sql.gz | wp db import -</code>
					</li>
					<li>
						<strong><?php esc_html_e( 'Verify Table Prefix:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Check that $table_prefix in wp-config.php matches the table_prefix comment at the top of database.sql.gz.', 'simple-wp-vault' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Search-and-Replace URLs (if migrating domains):', 'simple-wp-vault' ); ?></strong>
						<code class="swv-code-path">wp search-replace 'https://oldsite.com' 'https://newsite.com' --all-tables</code>
					</li>
					<li>
						<strong><?php esc_html_e( 'Flush Permalinks:', 'simple-wp-vault' ); ?></strong>
						<?php esc_html_e( 'Log in to WP Admin and save Settings → Permalinks once.', 'simple-wp-vault' ); ?>
					</li>
				</ol>
			</div>
		</details>
		<?php
	}

	/**
	 * Render a placeholder panel for tabs implemented in upcoming phases.
	 *
	 * @param string $label       Tab heading.
	 * @param string $description Placeholder copy.
	 * @return void
	 */
	private function render_placeholder_tab( $label, $description ) {
		?>
		<div class="swv-panel-header">
			<h2><?php echo esc_html( $label ); ?></h2>
			<span class="swv-phase-tag"><?php esc_html_e( 'Upcoming Phase', 'simple-wp-vault' ); ?></span>
		</div>
		<div class="swv-placeholder">
			<p><?php echo esc_html( $description ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the Schedule & Local Retention tab.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private function render_schedule_tab( array $settings ) {
		$next_runs  = SWV_Scheduler::get_next_runs( $settings );
		$keep_count = (int) $settings['local_keep_count'];
		$is_preset  = in_array( $keep_count, array( 3, 5, 10 ), true );
		$preset_val = $is_preset ? (string) $keep_count : 'custom';
		$tz_label   = isset( $next_runs['timezone'] ) ? $next_runs['timezone'] : 'UTC';
		?>
		<div class="swv-panel-header">
			<h2><?php esc_html_e( 'Schedule & Local Retention', 'simple-wp-vault' ); ?></h2>
			<span class="swv-tz-badge">
				<?php
				printf(
					/* translators: %s: WordPress site timezone */
					esc_html__( 'Site Timezone: %s', 'simple-wp-vault' ),
					esc_html( $tz_label )
				);
				?>
			</span>
		</div>

		<section class="swv-status-box" aria-label="<?php esc_attr_e( 'Next Scheduled Runs', 'simple-wp-vault' ); ?>">
			<h3 class="swv-status-box-title"><?php esc_html_e( 'Next Scheduled Runs', 'simple-wp-vault' ); ?></h3>
			<div class="swv-status-grid">
				<div class="swv-status-card">
					<span class="swv-env-label"><?php esc_html_e( 'Automated Backup', 'simple-wp-vault' ); ?></span>
					<strong id="swv-next-backup" class="swv-status-value"><?php echo esc_html( $next_runs['backup']['formatted'] ); ?></strong>
				</div>
				<div class="swv-status-card">
					<span class="swv-env-label"><?php esc_html_e( 'Google Drive Upload', 'simple-wp-vault' ); ?></span>
					<strong id="swv-next-gdrive" class="swv-status-value"><?php echo esc_html( $next_runs['gdrive_upload']['formatted'] ); ?></strong>
				</div>
				<div class="swv-status-card">
					<span class="swv-env-label"><?php esc_html_e( 'Local Retention Cleanup', 'simple-wp-vault' ); ?></span>
					<strong id="swv-next-cleanup" class="swv-status-value"><?php echo esc_html( $next_runs['retention_cleanup']['formatted'] ); ?></strong>
				</div>
			</div>
		</section>

		<form id="swv-schedule-form" class="swv-form" novalidate>
			<table class="form-table swv-form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row">
							<label for="swv-backup-frequency"><?php esc_html_e( 'Backup Frequency', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<select id="swv-backup-frequency" name="backup_frequency">
								<option value="manual" <?php selected( $settings['backup_frequency'], 'manual' ); ?>><?php esc_html_e( 'Manual only (disabled)', 'simple-wp-vault' ); ?></option>
								<option value="daily" <?php selected( $settings['backup_frequency'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'simple-wp-vault' ); ?></option>
								<option value="weekly" <?php selected( $settings['backup_frequency'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'simple-wp-vault' ); ?></option>
								<option value="monthly" <?php selected( $settings['backup_frequency'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'simple-wp-vault' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Automated backup execution will be activated once the backup engine is added in Phase 3.', 'simple-wp-vault' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="swv-backup-time"><?php esc_html_e( 'Backup Start Time', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<input
								type="time"
								id="swv-backup-time"
								name="backup_time"
								value="<?php echo esc_attr( $settings['backup_time'] ); ?>"
							>
							<p class="description">
								<?php
								printf(
									/* translators: %s: WordPress site timezone */
									esc_html__( '24-hour format (HH:MM) in your WordPress site timezone (%s).', 'simple-wp-vault' ),
									esc_html( $tz_label )
								);
								?>
							</p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Local Retention', 'simple-wp-vault' ); ?></th>
						<td>
							<label for="swv-local-retention-enabled">
								<input
									type="checkbox"
									id="swv-local-retention-enabled"
									name="local_retention_enabled"
									value="1"
									<?php checked( $settings['local_retention_enabled'] ); ?>
								>
								<?php esc_html_e( 'Automatically delete oldest completed local backup sets exceeding the limit below', 'simple-wp-vault' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Local-only: backups uploaded to Google Drive are NEVER auto-deleted by Simple WP Vault.', 'simple-wp-vault' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="swv-keep-preset"><?php esc_html_e( 'Keep Last N Backups', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<div class="swv-inline-controls">
								<select id="swv-keep-preset">
									<option value="3" <?php selected( $preset_val, '3' ); ?>><?php esc_html_e( '3 backups', 'simple-wp-vault' ); ?></option>
									<option value="5" <?php selected( $preset_val, '5' ); ?>><?php esc_html_e( '5 backups', 'simple-wp-vault' ); ?></option>
									<option value="10" <?php selected( $preset_val, '10' ); ?>><?php esc_html_e( '10 backups', 'simple-wp-vault' ); ?></option>
									<option value="custom" <?php selected( $preset_val, 'custom' ); ?>><?php esc_html_e( 'Custom', 'simple-wp-vault' ); ?></option>
								</select>
								<input
									type="number"
									id="swv-local-keep-count"
									name="local_keep_count"
									class="small-text"
									min="1"
									max="100"
									step="1"
									value="<?php echo esc_attr( (string) $keep_count ); ?>"
									<?php echo $is_preset ? 'hidden' : ''; ?>
									aria-label="<?php esc_attr_e( 'Custom number of local backups to keep', 'simple-wp-vault' ); ?>"
								>
							</div>
							<p class="description"><?php esc_html_e( 'Allowed range: 1 to 100 complete local backup sets.', 'simple-wp-vault' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Google Drive Upload Schedule', 'simple-wp-vault' ); ?></th>
						<td>
							<div class="swv-field-stack">
								<label for="swv-gdrive-schedule-enabled">
									<input
										type="checkbox"
										id="swv-gdrive-schedule-enabled"
										name="gdrive_schedule_enabled"
										value="1"
										<?php checked( $settings['gdrive_schedule_enabled'] ); ?>
									>
									<?php esc_html_e( 'Enable scheduled uploads to Google Drive', 'simple-wp-vault' ); ?>
								</label>

								<div class="swv-inline-controls">
									<label for="swv-gdrive-upload-frequency" class="screen-reader-text"><?php esc_html_e( 'Google Drive Upload Frequency', 'simple-wp-vault' ); ?></label>
									<select id="swv-gdrive-upload-frequency" name="gdrive_upload_frequency">
										<option value="after_backup" <?php selected( $settings['gdrive_upload_frequency'], 'after_backup' ); ?>><?php esc_html_e( 'Immediately after each backup', 'simple-wp-vault' ); ?></option>
										<option value="daily" <?php selected( $settings['gdrive_upload_frequency'], 'daily' ); ?>><?php esc_html_e( 'Daily at specific time', 'simple-wp-vault' ); ?></option>
										<option value="weekly" <?php selected( $settings['gdrive_upload_frequency'], 'weekly' ); ?>><?php esc_html_e( 'Weekly at specific time', 'simple-wp-vault' ); ?></option>
									</select>

									<label for="swv-gdrive-upload-time" class="screen-reader-text"><?php esc_html_e( 'Google Drive Upload Time', 'simple-wp-vault' ); ?></label>
									<input
										type="time"
										id="swv-gdrive-upload-time"
										name="gdrive_upload_time"
										value="<?php echo esc_attr( $settings['gdrive_upload_time'] ); ?>"
										<?php echo ( 'after_backup' === $settings['gdrive_upload_frequency'] ) ? 'disabled' : ''; ?>
									>
								</div>
							</div>
							<p class="description"><?php esc_html_e( 'Placeholder cron event is scheduled now and logs triggers until Google Drive OAuth is added in Phase 5.', 'simple-wp-vault' ); ?></p>
						</td>
					</tr>
				</tbody>
			</table>

			<div class="swv-actions-bar">
				<button type="submit" class="button button-primary" id="swv-save-schedule-btn">
					<?php esc_html_e( 'Save Schedule', 'simple-wp-vault' ); ?>
				</button>
				<button type="button" class="button button-secondary" id="swv-run-retention-btn">
					<?php esc_html_e( 'Run Local Cleanup Now', 'simple-wp-vault' ); ?>
				</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Render the Settings tab.
	 *
	 * @param array<string, mixed> $settings Current plugin settings.
	 * @return void
	 */
	private function render_settings_tab( array $settings ) {
		?>
		<div class="swv-panel-header">
			<h2><?php esc_html_e( 'Backup Settings', 'simple-wp-vault' ); ?></h2>
		</div>

		<div class="swv-callout">
			<strong><?php esc_html_e( 'Remote Safety Guarantee:', 'simple-wp-vault' ); ?></strong>
			<?php esc_html_e( 'Local retention rules only remove old backup archives stored on this server. Google Drive backups are NEVER deleted automatically by Simple WP Vault.', 'simple-wp-vault' ); ?>
		</div>

		<form id="swv-settings-form" class="swv-form" novalidate>
			<table class="form-table swv-form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row">
							<label for="swv-chunk-size-mb"><?php esc_html_e( 'Archive Chunk Size (MB)', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<input
								type="number"
								id="swv-chunk-size-mb"
								name="chunk_size_mb"
								class="small-text"
								min="10"
								max="100"
								step="1"
								value="<?php echo esc_attr( (string) $settings['chunk_size_mb'] ); ?>"
							>
							<span class="swv-unit"><?php esc_html_e( 'MB', 'simple-wp-vault' ); ?></span>
							<p class="description"><?php esc_html_e( 'Archives larger than this size are split into sequential parts for shared hosting compatibility (default: 50 MB, allowed: 10–100 MB).', 'simple-wp-vault' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row">
							<label for="swv-custom-exclusions"><?php esc_html_e( 'Custom wp-content/ Exclusions', 'simple-wp-vault' ); ?></label>
						</th>
						<td>
							<textarea
								id="swv-custom-exclusions"
								name="custom_exclusions"
								class="large-text code swv-textarea"
								rows="6"
								placeholder="cache/&#10;upgrade/&#10;wflogs/"
							><?php echo esc_textarea( (string) $settings['custom_exclusions'] ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'Enter one relative path per line inside wp-content/ (for example: cache/, upgrade/, wflogs/).', 'simple-wp-vault' ); ?>
								<br>
								<?php esc_html_e( 'Always force-excluded:', 'simple-wp-vault' ); ?>
								<code class="swv-code-path"><?php echo esc_html( SWV_BACKUP_DIR_NAME . '/' ); ?></code>
							</p>
						</td>
					</tr>
				</tbody>
			</table>

			<div class="swv-actions-bar">
				<button type="submit" class="button button-primary" id="swv-save-settings-btn">
					<?php esc_html_e( 'Save Settings', 'simple-wp-vault' ); ?>
				</button>
			</div>
		</form>
		<?php
	}

	/**
	 * Render the Logs tab.
	 *
	 * @return void
	 */
	private function render_logs_tab() {
		$lines    = SWV_Logger::get_recent_logs( 100 );
		$count    = count( $lines );
		$log_path = SWV_Logger::get_log_file();
		?>
		<div class="swv-panel-header">
			<h2><?php esc_html_e( 'Activity Logs', 'simple-wp-vault' ); ?></h2>
			<span id="swv-log-count" class="swv-phase-tag">
				<?php
				printf(
					/* translators: %d: number of log entries */
					esc_html( _n( '%d entry', '%d entries', $count, 'simple-wp-vault' ) ),
					(int) $count
				);
				?>
			</span>
		</div>

		<div class="swv-logs-toolbar">
			<div class="swv-inline-controls">
				<button type="button" class="button button-secondary" id="swv-refresh-logs-btn">
					<?php esc_html_e( 'Refresh Logs', 'simple-wp-vault' ); ?>
				</button>
				<button type="button" class="button swv-button-danger" id="swv-clear-logs-btn">
					<?php esc_html_e( 'Clear Logs', 'simple-wp-vault' ); ?>
				</button>
			</div>
			<code class="swv-code-path"><?php echo esc_html( $log_path ); ?></code>
		</div>

		<pre id="swv-log-viewer" class="swv-log-viewer" tabindex="0"><?php
			if ( empty( $lines ) ) {
				echo esc_html__( 'No log entries recorded yet.', 'simple-wp-vault' );
			} else {
				echo esc_html( implode( "\n", $lines ) );
			}
		?></pre>
		<?php
	}

	/**
	 * Render the quick environment check banner on the dashboard.
	 *
	 * @param array<string, mixed> $status Environment check array from SWV_Storage.
	 * @return void
	 */
	private function render_environment_banner( $status ) {
		$php_ok       = ! empty( $status['php_version']['ok'] );
		$php_version  = isset( $status['php_version']['value'] ) ? $status['php_version']['value'] : PHP_VERSION;
		$zip_ok       = ! empty( $status['zip_archive']['available'] );
		$gz_ok        = ! empty( $status['gzopen']['available'] );
		$curl_ok      = ! empty( $status['curl']['available'] );
		$dir_writable = ! empty( $status['backup_dir']['writable'] );
		$dir_path     = isset( $status['backup_dir']['path'] ) ? $status['backup_dir']['path'] : '';
		$is_fallback  = ! empty( $status['backup_dir']['is_fallback'] );
		$is_protected = ! empty( $status['backup_dir']['protected'] );
		?>
		<section class="swv-env-banner" aria-label="<?php esc_attr_e( 'Environment Check', 'simple-wp-vault' ); ?>">
			<div class="swv-env-banner-header">
				<h2 class="swv-env-title"><?php esc_html_e( 'Environment Check', 'simple-wp-vault' ); ?></h2>
				<span class="swv-env-subtitle"><?php esc_html_e( 'Quick server readiness summary (Single-Site • AJAX-only • Zero REST API routes)', 'simple-wp-vault' ); ?></span>
			</div>

			<div class="swv-env-grid">
				<div class="swv-env-item">
					<span class="swv-env-label"><?php esc_html_e( 'PHP Version', 'simple-wp-vault' ); ?></span>
					<span class="swv-status-badge <?php echo $php_ok ? 'is-ok' : 'is-error'; ?>">
						<?php echo esc_html( $php_version ); ?>
					</span>
				</div>

				<div class="swv-env-item">
					<span class="swv-env-label"><?php esc_html_e( 'ZipArchive', 'simple-wp-vault' ); ?></span>
					<span class="swv-status-badge <?php echo $zip_ok ? 'is-ok' : 'is-warn'; ?>">
						<?php
						echo $zip_ok
							? esc_html__( 'Available', 'simple-wp-vault' )
							: esc_html__( 'Missing (PclZip fallback)', 'simple-wp-vault' );
						?>
					</span>
				</div>

				<div class="swv-env-item">
					<span class="swv-env-label"><?php esc_html_e( 'gzopen (zlib)', 'simple-wp-vault' ); ?></span>
					<span class="swv-status-badge <?php echo $gz_ok ? 'is-ok' : 'is-error'; ?>">
						<?php
						echo $gz_ok
							? esc_html__( 'Available', 'simple-wp-vault' )
							: esc_html__( 'Missing', 'simple-wp-vault' );
						?>
					</span>
				</div>

				<div class="swv-env-item">
					<span class="swv-env-label"><?php esc_html_e( 'cURL', 'simple-wp-vault' ); ?></span>
					<span class="swv-status-badge <?php echo $curl_ok ? 'is-ok' : 'is-error'; ?>">
						<?php
						echo $curl_ok
							? esc_html__( 'Available', 'simple-wp-vault' )
							: esc_html__( 'Missing', 'simple-wp-vault' );
						?>
					</span>
				</div>

				<div class="swv-env-item swv-env-item--wide">
					<span class="swv-env-label"><?php esc_html_e( 'Backup Directory', 'simple-wp-vault' ); ?></span>
					<div class="swv-env-dir-meta">
						<span class="swv-status-badge <?php echo $dir_writable ? 'is-ok' : 'is-error'; ?>">
							<?php
							echo $dir_writable
								? esc_html__( 'Writable', 'simple-wp-vault' )
								: esc_html__( 'Not Writable', 'simple-wp-vault' );
							?>
						</span>
						<?php if ( $is_protected ) : ?>
							<span class="swv-status-badge is-ok"><?php esc_html_e( 'Protected', 'simple-wp-vault' ); ?></span>
						<?php else : ?>
							<span class="swv-status-badge is-warn"><?php esc_html_e( 'Protection Pending', 'simple-wp-vault' ); ?></span>
						<?php endif; ?>
						<?php if ( $is_fallback ) : ?>
							<span class="swv-status-badge is-warn"><?php esc_html_e( 'Uploads Fallback', 'simple-wp-vault' ); ?></span>
						<?php endif; ?>
						<code class="swv-code-path"><?php echo esc_html( $dir_path ); ?></code>
					</div>
				</div>
			</div>
		</section>
		<?php
	}
}
