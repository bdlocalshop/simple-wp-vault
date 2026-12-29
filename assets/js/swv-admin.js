/**
 * Simple WP Vault - Admin JavaScript (Vanilla JS, zero jQuery dependency).
 * Communicates strictly via admin-ajax.php (no custom REST API endpoints).
 */
(function () {
	'use strict';

	const config = window.swvAdminData || null;
	const i18n = (config && config.i18n) ? config.i18n : {};

	/**
	 * Send an authenticated POST request to admin-ajax.php.
	 *
	 * @param {string} action WordPress AJAX action name (must start with swv_).
	 * @param {Object} [params={}] Optional key-value payload.
	 * @returns {Promise<Object>} Parsed JSON response.
	 */
	function ajaxRequest(action, params) {
		if (!config || !config.ajaxUrl || !config.nonce) {
			return Promise.reject(new Error('Simple WP Vault configuration is missing.'));
		}

		const formData = new FormData();
		formData.append('action', action);
		formData.append('nonce', config.nonce);

		if (params && typeof params === 'object') {
			Object.keys(params).forEach(function (key) {
				formData.append(key, params[key]);
			});
		}

		return fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: formData,
		}).then(function (response) {
			return response.json();
		});
	}

	/**
	 * Display an inline toast notice inside the active panel.
	 *
	 * @param {string} message Notice text.
	 * @param {'success'|'error'|'warning'} [type='success'] Visual style.
	 * @returns {void}
	 */
	function showToast(message, type) {
		const toast = document.getElementById('swv-toast');
		if (!toast) {
			return;
		}

		const variant = type || 'success';
		toast.textContent = message;
		toast.className = 'swv-toast is-' + variant;
		toast.hidden = false;
	}

	/**
	 * Toggle button disabled state and label while an AJAX request runs.
	 *
	 * @param {HTMLButtonElement|null} button Target button element.
	 * @param {boolean} isBusy True while loading.
	 * @param {string} [busyText] Temporary label while busy.
	 * @returns {void}
	 */
	function setButtonBusy(button, isBusy, busyText) {
		if (!button) {
			return;
		}

		if (isBusy) {
			button.dataset.swvOriginalText = button.textContent || '';
			button.disabled = true;
			if (busyText) {
				button.textContent = busyText;
			}
		} else {
			button.disabled = false;
			if (button.dataset.swvOriginalText) {
				button.textContent = button.dataset.swvOriginalText;
			}
		}
	}

	/**
	 * Update Next Scheduled Runs status cards in the Schedule tab.
	 *
	 * @param {Object} nextRuns Next run payload returned by swv_save_settings.
	 * @returns {void}
	 */
	function updateNextRunsUI(nextRuns) {
		if (!nextRuns) {
			return;
		}

		const backupEl = document.getElementById('swv-next-backup');
		const gdriveEl = document.getElementById('swv-next-gdrive');
		const cleanupEl = document.getElementById('swv-next-cleanup');

		if (backupEl && nextRuns.backup && nextRuns.backup.formatted) {
			backupEl.textContent = nextRuns.backup.formatted;
		}
		if (gdriveEl && nextRuns.gdrive_upload && nextRuns.gdrive_upload.formatted) {
			gdriveEl.textContent = nextRuns.gdrive_upload.formatted;
		}
		if (cleanupEl && nextRuns.retention_cleanup && nextRuns.retention_cleanup.formatted) {
			cleanupEl.textContent = nextRuns.retention_cleanup.formatted;
		}
	}

	/**
	 * Update the log viewer and line counter safely using textContent.
	 *
	 * @param {Array<string>} lines Log lines.
	 * @returns {void}
	 */
	function renderLogs(lines) {
		const viewer = document.getElementById('swv-log-viewer');
		const countEl = document.getElementById('swv-log-count');
		const list = Array.isArray(lines) ? lines : [];

		if (viewer) {
			viewer.textContent = list.length > 0
				? list.join('\n')
				: (i18n.noLogs || 'No log entries recorded yet.');
			viewer.scrollTop = viewer.scrollHeight;
		}

		if (countEl) {
			const suffix = list.length === 1
				? (i18n.entrySingular || 'entry')
				: (i18n.entriesSuffix || 'entries');
			countEl.textContent = list.length + ' ' + suffix;
		}
	}

	/**
	 * Convert phase slug to a readable label.
	 *
	 * @param {string} phase Current backup phase.
	 * @returns {string}
	 */
	function getPhaseLabel(phase) {
		switch (phase) {
			case 'init':
				return 'Initializing backup...';
			case 'export_db':
				return 'Exporting database...';
			case 'scan_files':
				return 'Scanning wp-content/...';
			case 'zip_files':
				return 'Archiving wp-content/...';
			case 'finalize':
				return 'Finalizing backup...';
			case 'complete':
				return 'Backup complete!';
			default:
				return 'Running backup...';
		}
	}

	/**
	 * Update progress bar UI safely.
	 *
	 * @param {number} percent Completion percentage (0-100).
	 * @param {string} phase   Current phase slug.
	 * @param {string} message Detailed status message.
	 * @returns {void}
	 */
	function updateProgressUI(percent, phase, message) {
		const track = document.getElementById('swv-progress-track');
		const fill = document.getElementById('swv-progress-fill');
		const pctEl = document.getElementById('swv-progress-percent');
		const phaseEl = document.getElementById('swv-progress-phase');
		const msgEl = document.getElementById('swv-progress-message');

		const safePct = Math.max(0, Math.min(100, parseInt(percent, 10) || 0));

		if (track) {
			track.setAttribute('aria-valuenow', String(safePct));
		}
		if (fill) {
			fill.style.width = safePct + '%';
		}
		if (pctEl) {
			pctEl.textContent = safePct + '%';
		}
		if (phaseEl) {
			phaseEl.textContent = getPhaseLabel(phase);
		}
		if (msgEl && message) {
			msgEl.textContent = message;
		}
	}

	/**
	 * Rebuild the Backup History table body using safe DOM APIs (zero innerHTML injection).
	 *
	 * @param {Array<Object>} backups List returned by swv_list_backups.
	 * @returns {void}
	 */
	function renderBackupsTable(backups) {
		const tbody = document.getElementById('swv-backups-tbody');
		const countEl = document.getElementById('swv-backup-count');
		const list = Array.isArray(backups) ? backups : [];

		if (countEl) {
			const suffix = list.length === 1
				? (i18n.backupCountSingular || 'backup')
				: (i18n.backupCountPlural || 'backups');
			countEl.textContent = list.length + ' ' + suffix;
		}

		if (!tbody) {
			return;
		}

		tbody.textContent = '';

		if (list.length === 0) {
			const row = document.createElement('tr');
			row.className = 'swv-empty-row';
			const cell = document.createElement('td');
			cell.colSpan = 7;
			cell.textContent = i18n.noBackups || 'No local backups found yet.';
			row.appendChild(cell);
			tbody.appendChild(row);
			return;
		}

		list.forEach(function (backup) {
			const row = document.createElement('tr');
			row.dataset.backupId = backup.backup_id || '';

			const dateTd = document.createElement('td');
			dateTd.textContent = backup.date_formatted || '';
			row.appendChild(dateTd);

			const idTd = document.createElement('td');
			const code = document.createElement('code');
			code.className = 'swv-code-path';
			code.textContent = backup.backup_id || '';
			idTd.appendChild(code);
			row.appendChild(idTd);

			const sizeTd = document.createElement('td');
			sizeTd.textContent = backup.total_size_formatted || '0 B';
			row.appendChild(sizeTd);

			const statusTd = document.createElement('td');
			const badge = document.createElement('span');
			const status = backup.status || 'incomplete';
			badge.className = 'swv-status-badge ' + (status === 'complete' ? 'is-ok' : (status === 'in_progress' ? 'is-warn' : 'is-error'));
			badge.textContent = status === 'complete'
				? (i18n.statusComplete || 'Complete')
				: (status === 'in_progress' ? (i18n.statusInProgress || 'In Progress') : (i18n.statusIncomplete || 'Incomplete'));
			statusTd.appendChild(badge);
			row.appendChild(statusTd);

			const gdTd = document.createElement('td');
			const gdBadge = document.createElement('span');
			const gdStatus = backup.gdrive_status || 'pending';
			gdBadge.className = 'swv-status-badge ' + (gdStatus === 'uploaded' ? 'is-ok' : (gdStatus === 'uploading' ? 'is-warn' : (gdStatus === 'failed' ? 'is-error' : 'is-muted')));
			gdBadge.textContent = gdStatus === 'uploaded'
				? (i18n.gdriveUploaded || 'Uploaded')
				: (gdStatus === 'uploading' ? (i18n.gdriveUploading || 'Uploading') : (gdStatus === 'failed' ? (i18n.gdriveFailed || 'Failed') : (i18n.gdrivePending || 'Not Uploaded')));
			gdTd.appendChild(gdBadge);
			row.appendChild(gdTd);

			const filesTd = document.createElement('td');
			const linksWrap = document.createElement('div');
			linksWrap.className = 'swv-download-links';
			let hasLinks = false;

			if (backup.db_file && backup.db_download_url) {
				const dbLink = document.createElement('a');
				dbLink.href = backup.db_download_url;
				dbLink.className = 'swv-download-chip';
				dbLink.textContent = backup.db_file + ' (' + (backup.db_size_formatted || '0 B') + ')';
				linksWrap.appendChild(dbLink);
				hasLinks = true;
			}

			if (Array.isArray(backup.content_parts)) {
				backup.content_parts.forEach(function (part) {
					if (!part.file || !part.download_url) {
						return;
					}
					const partLink = document.createElement('a');
					partLink.href = part.download_url;
					partLink.className = 'swv-download-chip';
					partLink.textContent = part.file + ' (' + (part.size_formatted || '0 B') + ')';
					linksWrap.appendChild(partLink);
					hasLinks = true;
				});
			}

			if (!hasLinks) {
				const emptySpan = document.createElement('span');
				emptySpan.className = 'swv-muted';
				emptySpan.textContent = '—';
				linksWrap.appendChild(emptySpan);
			}

			filesTd.appendChild(linksWrap);
			row.appendChild(filesTd);

			const actionsTd = document.createElement('td');
			const actionsWrap = document.createElement('div');
			actionsWrap.className = 'swv-row-actions';

			if (status === 'complete') {
				const upBtn = document.createElement('button');
				upBtn.type = 'button';
				upBtn.className = 'button button-small button-secondary swv-upload-drive-btn';
				upBtn.dataset.backupId = backup.backup_id || '';
				upBtn.textContent = i18n.uploadToDrive || 'Upload to Drive';
				if (!i18n.gdriveConnected) {
					upBtn.disabled = true;
					upBtn.title = i18n.connectFirst || 'Connect Google Drive first';
				}
				actionsWrap.appendChild(upBtn);
			}

			const delBtn = document.createElement('button');
			delBtn.type = 'button';
			delBtn.className = 'button button-small swv-button-danger swv-delete-backup-btn';
			delBtn.dataset.backupId = backup.backup_id || '';
			delBtn.textContent = i18n.deleteLabel || 'Delete';
			actionsWrap.appendChild(delBtn);

			actionsTd.appendChild(actionsWrap);
			row.appendChild(actionsTd);

			tbody.appendChild(row);
		});
	}

	/**
	 * Fetch and re-render the Backup History table.
	 *
	 * @returns {Promise<void>}
	 */
	function refreshBackupsList() {
		return ajaxRequest('swv_list_backups')
			.then(function (result) {
				if (result && result.success && result.data) {
					renderBackupsTable(result.data.backups);
				}
			})
			.catch(function () {
				// Leave existing table intact if refresh fails transiently.
			});
	}

	/**
	 * Wire up controls and polling loop on the Backups tab.
	 *
	 * @returns {void}
	 */
	function initBackupsTab() {
		const startBtn = document.getElementById('swv-start-backup-btn');
		const cancelBtn = document.getElementById('swv-cancel-backup-btn');
		const panel = document.getElementById('swv-progress-panel');
		const tbody = document.getElementById('swv-backups-tbody');

		if (!startBtn || !panel) {
			return;
		}

		let activeBackupId = '';
		let cancelRequested = false;

		function finishRun(hideDelay) {
			activeBackupId = '';
			setButtonBusy(startBtn, false);
			if (cancelBtn) {
				setButtonBusy(cancelBtn, false);
			}
			if (hideDelay > 0) {
				window.setTimeout(function () {
					if (!activeBackupId) {
						panel.hidden = true;
					}
				}, hideDelay);
			} else {
				panel.hidden = true;
			}
		}

		function pollStep() {
			if (!activeBackupId || cancelRequested) {
				return;
			}

			ajaxRequest('swv_step_backup', { backup_id: activeBackupId })
				.then(function (result) {
					if (cancelRequested) {
						return;
					}

					if (!result || !result.success || !result.data) {
						const errMsg = (result && result.data && result.data.message)
							? result.data.message
							: (i18n.requestFailed || 'Backup step failed.');
						showToast(errMsg, 'error');
						finishRun(0);
						refreshBackupsList();
						return;
					}

					const data = result.data;
					updateProgressUI(data.progress_percent, data.phase, data.message);

					if (data.done) {
						showToast(data.message || 'Backup complete!', 'success');
						refreshBackupsList();
						finishRun(1800);
						return;
					}

					window.setTimeout(pollStep, 150);
				})
				.catch(function () {
					if (cancelRequested) {
						return;
					}
					showToast(i18n.requestFailed || 'Network error while running backup step.', 'error');
					finishRun(0);
					refreshBackupsList();
				});
		}

		startBtn.addEventListener('click', function () {
			if (activeBackupId) {
				return;
			}

			cancelRequested = false;
			panel.hidden = false;
			updateProgressUI(2, 'init', i18n.startingBackup || 'Starting backup...');
			setButtonBusy(startBtn, true, i18n.startingBackup || 'Starting backup...');

			ajaxRequest('swv_start_backup')
				.then(function (result) {
					if (!result || !result.success || !result.data || !result.data.backup_id) {
						const errMsg = (result && result.data && result.data.message)
							? result.data.message
							: (i18n.requestFailed || 'Could not start backup.');
						showToast(errMsg, 'error');
						finishRun(0);
						return;
					}

					activeBackupId = result.data.backup_id;
					updateProgressUI(result.data.progress_percent, result.data.phase, result.data.message);
					pollStep();
				})
				.catch(function () {
					showToast(i18n.requestFailed || 'Request failed.', 'error');
					finishRun(0);
				});
		});

		if (cancelBtn) {
			cancelBtn.addEventListener('click', function () {
				if (!activeBackupId) {
					return;
				}
				if (!window.confirm(i18n.confirmCancelBackup || 'Cancel the active backup?')) {
					return;
				}

				const targetId = activeBackupId;
				cancelRequested = true;
				setButtonBusy(cancelBtn, true, i18n.cancellingBackup || 'Cancelling...');

				ajaxRequest('swv_cancel_backup', { backup_id: targetId })
					.then(function (result) {
						const msg = (result && result.data && result.data.message)
							? result.data.message
							: 'Backup cancelled.';
						showToast(msg, (result && result.success) ? 'warning' : 'error');
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Could not cancel backup.', 'error');
					})
					.finally(function () {
						finishRun(0);
						refreshBackupsList();
					});
			});
		}

		if (tbody) {
			const gdPanel = document.getElementById('swv-gdrive-progress-panel');
			const gdTrack = document.getElementById('swv-gdrive-progress-track');
			const gdFill = document.getElementById('swv-gdrive-progress-fill');
			const gdPct = document.getElementById('swv-gdrive-progress-percent');
			const gdMsg = document.getElementById('swv-gdrive-progress-message');
			const gdPhase = document.getElementById('swv-gdrive-progress-phase');
			let uploadingId = '';

			function updateDriveProgress(pct, file, message) {
				const safe = Math.max(0, Math.min(100, parseInt(pct, 10) || 0));
				if (gdTrack) {
					gdTrack.setAttribute('aria-valuenow', String(safe));
				}
				if (gdFill) {
					gdFill.style.width = safe + '%';
				}
				if (gdPct) {
					gdPct.textContent = safe + '%';
				}
				if (gdPhase) {
					gdPhase.textContent = file
						? ('Uploading to Google Drive: ' + file)
						: 'Google Drive Upload';
				}
				if (gdMsg && message) {
					gdMsg.textContent = message;
				}
			}

			function pollDriveUpload(backupId, btn) {
				ajaxRequest('swv_step_gdrive_upload', { backup_id: backupId })
					.then(function (result) {
						if (!result || !result.success || !result.data) {
							const msg = (result && result.data && result.data.message)
								? result.data.message
								: (i18n.requestFailed || 'Upload failed.');
							showToast(msg, 'error');
							uploadingId = '';
							setButtonBusy(btn, false);
							if (gdPanel) {
								gdPanel.hidden = true;
							}
							refreshBackupsList();
							return;
						}

						const data = result.data;
						updateDriveProgress(data.progress_percent, data.current_file, data.message);

						if (data.done) {
							showToast(data.message || 'Uploaded to Google Drive!', 'success');
							uploadingId = '';
							setButtonBusy(btn, false);
							refreshBackupsList();
							window.setTimeout(function () {
								if (!uploadingId && gdPanel) {
									gdPanel.hidden = true;
								}
							}, 2000);
							return;
						}

						window.setTimeout(function () {
							pollDriveUpload(backupId, btn);
						}, 150);
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Network error during upload.', 'error');
						uploadingId = '';
						setButtonBusy(btn, false);
						if (gdPanel) {
							gdPanel.hidden = true;
						}
						refreshBackupsList();
					});
			}

			tbody.addEventListener('click', function (event) {
				const uploadBtn = event.target.closest('.swv-upload-drive-btn');
				if (uploadBtn) {
					if (uploadingId) {
						return;
					}
					const bId = uploadBtn.dataset.backupId || '';
					if (!bId) {
						return;
					}

					uploadingId = bId;
					setButtonBusy(uploadBtn, true, '...');
					if (gdPanel) {
						gdPanel.hidden = false;
					}
					updateDriveProgress(1, '', i18n.startingUpload || 'Starting Drive upload...');

					ajaxRequest('swv_start_gdrive_upload', { backup_id: bId })
						.then(function (result) {
							if (!result || !result.success || !result.data) {
								const msg = (result && result.data && result.data.message)
									? result.data.message
									: (i18n.requestFailed || 'Could not start Drive upload.');
								showToast(msg, 'error');
								uploadingId = '';
								setButtonBusy(uploadBtn, false);
								if (gdPanel) {
									gdPanel.hidden = true;
								}
								return;
							}
							updateDriveProgress(result.data.progress_percent, result.data.current_file, result.data.message);
							pollDriveUpload(bId, uploadBtn);
						})
						.catch(function () {
							showToast(i18n.requestFailed || 'Request failed.', 'error');
							uploadingId = '';
							setButtonBusy(uploadBtn, false);
							if (gdPanel) {
								gdPanel.hidden = true;
							}
						});
					return;
				}

				const btn = event.target.closest('.swv-delete-backup-btn');
				if (!btn) {
					return;
				}

				const backupId = btn.dataset.backupId || '';
				if (!backupId) {
					return;
				}

				if (!window.confirm(i18n.confirmDeleteBackup || 'Delete this backup set?')) {
					return;
				}

				setButtonBusy(btn, true, '...');

				ajaxRequest('swv_delete_backup', { backup_id: backupId })
					.then(function (result) {
						if (result && result.success && result.data) {
							showToast(result.data.message || 'Backup deleted.', 'success');
							refreshBackupsList();
						} else {
							const errMsg = (result && result.data && result.data.message)
								? result.data.message
								: (i18n.requestFailed || 'Could not delete backup.');
							showToast(errMsg, 'error');
							setButtonBusy(btn, false);
						}
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Request failed.', 'error');
						setButtonBusy(btn, false);
					});
			});
		}
	}

	/**
	 * Wire up controls on the Google Drive tab.
	 *
	 * @returns {void}
	 */
	function initGDriveTab() {
		const form = document.getElementById('swv-gdrive-form');
		if (!form) {
			return;
		}

		const copyBtn = document.getElementById('swv-copy-redirect-btn');
		const redirectInput = document.getElementById('swv-gdrive-redirect-uri');
		const saveBtn = document.getElementById('swv-save-gdrive-btn');
		const connectBtn = document.getElementById('swv-connect-gdrive-btn');
		const testBtn = document.getElementById('swv-test-gdrive-btn');
		const disconnectBtn = document.getElementById('swv-disconnect-gdrive-btn');
		const statusBadge = document.getElementById('swv-gdrive-status-badge');
		const secretInput = document.getElementById('swv-gdrive-client-secret');
		const folderInput = document.getElementById('swv-gdrive-folder-id');

		if (copyBtn && redirectInput) {
			copyBtn.addEventListener('click', function () {
				const value = redirectInput.value;
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(value)
						.then(function () {
							showToast(i18n.copied || 'Redirect URI copied!', 'success');
						})
						.catch(function () {
							redirectInput.select();
							showToast(i18n.copyFailed || 'Copy manually.', 'warning');
						});
				} else {
					redirectInput.select();
					try {
						document.execCommand('copy');
						showToast(i18n.copied || 'Redirect URI copied!', 'success');
					} catch (e) {
						showToast(i18n.copyFailed || 'Copy manually.', 'warning');
					}
				}
			});
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();

			const payload = {
				gdrive_client_id: form.elements.gdrive_client_id.value,
				gdrive_client_secret: secretInput.value,
				gdrive_folder_id: folderInput.value,
			};

			setButtonBusy(saveBtn, true, i18n.saving || 'Saving...');

			ajaxRequest('swv_save_gdrive_settings', payload)
				.then(function (result) {
					if (result && result.success && result.data) {
						secretInput.value = '';
						if (result.data.status) {
							if (result.data.status.folder_id !== undefined) {
								folderInput.value = result.data.status.folder_id;
							}
							if (result.data.status.has_secret) {
								secretInput.placeholder = '••••••••••••';
							}
						}
						if (connectBtn && result.data.auth_url) {
							connectBtn.href = result.data.auth_url;
							connectBtn.hidden = false;
							connectBtn.removeAttribute('aria-disabled');
						}
						showToast(result.data.message || 'Credentials saved.', 'success');
					} else {
						const msg = (result && result.data && result.data.message)
							? result.data.message
							: (i18n.requestFailed || 'Could not save credentials.');
						showToast(msg, 'error');
					}
				})
				.catch(function () {
					showToast(i18n.requestFailed || 'Request failed.', 'error');
				})
				.finally(function () {
					setButtonBusy(saveBtn, false);
				});
		});

		if (testBtn) {
			testBtn.addEventListener('click', function () {
				setButtonBusy(testBtn, true, i18n.testingConnection || 'Testing...');

				ajaxRequest('swv_gdrive_test_connection', { gdrive_folder_id: folderInput.value })
					.then(function (result) {
						if (result && result.success && result.data) {
							if (statusBadge && result.data.email) {
								statusBadge.className = 'swv-status-badge is-ok';
								statusBadge.textContent = 'Connected as ' + result.data.email;
							}
							showToast(result.data.message || 'Folder access verified!', 'success');
						} else {
							const msg = (result && result.data && result.data.message)
								? result.data.message
								: (i18n.requestFailed || 'Folder test failed.');
							showToast(msg, 'error');
						}
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Request failed.', 'error');
					})
					.finally(function () {
						setButtonBusy(testBtn, false);
					});
			});
		}

		if (disconnectBtn) {
			disconnectBtn.addEventListener('click', function () {
				if (!window.confirm(i18n.confirmDisconnect || 'Disconnect Google Drive?')) {
					return;
				}

				setButtonBusy(disconnectBtn, true, i18n.disconnecting || 'Disconnecting...');

				ajaxRequest('swv_gdrive_disconnect')
					.then(function (result) {
						if (result && result.success && result.data) {
							if (statusBadge) {
								statusBadge.className = 'swv-status-badge is-warn';
								statusBadge.textContent = 'Not Connected';
							}
							if (testBtn) {
								testBtn.disabled = true;
							}
							disconnectBtn.hidden = true;
							i18n.gdriveConnected = false;
							showToast(result.data.message || 'Disconnected.', 'warning');
						} else {
							const msg = (result && result.data && result.data.message)
								? result.data.message
								: (i18n.requestFailed || 'Could not disconnect.');
							showToast(msg, 'error');
						}
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Request failed.', 'error');
					})
					.finally(function () {
						setButtonBusy(disconnectBtn, false);
					});
			});
		}
	}

	/**
	 * Convert restore phase slug to a readable label.
	 *
	 * @param {string} phase Current restore phase.
	 * @returns {string}
	 */
	function getRestorePhaseLabel(phase) {
		switch (phase) {
			case 'init':
				return 'Validating backup...';
			case 'extract_files':
				return 'Extracting wp-content files...';
			case 'import_db':
				return 'Importing database...';
			case 'replace_urls':
				return 'Updating site URLs (serialization-safe)...';
			case 'finalize':
				return 'Finalizing restore...';
			case 'complete':
				return 'Restore complete!';
			default:
				return 'Restoring backup...';
		}
	}

	/**
	 * Update restore progress bar UI safely.
	 *
	 * @param {number} percent Percentage (0-100).
	 * @param {string} phase   Restore phase slug.
	 * @param {string} message Detailed status message.
	 * @returns {void}
	 */
	function updateRestoreProgressUI(percent, phase, message) {
		const track = document.getElementById('swv-restore-track');
		const fill = document.getElementById('swv-restore-fill');
		const pctEl = document.getElementById('swv-restore-percent');
		const phaseEl = document.getElementById('swv-restore-phase');
		const msgEl = document.getElementById('swv-restore-message');

		const safePct = Math.max(0, Math.min(100, parseInt(percent, 10) || 0));

		if (track) {
			track.setAttribute('aria-valuenow', String(safePct));
		}
		if (fill) {
			fill.style.width = safePct + '%';
		}
		if (pctEl) {
			pctEl.textContent = safePct + '%';
		}
		if (phaseEl) {
			phaseEl.textContent = getRestorePhaseLabel(phase);
		}
		if (msgEl && message) {
			msgEl.textContent = message;
		}
	}

	/**
	 * Wire up controls and polling loop on the Restore tab.
	 *
	 * @returns {void}
	 */
	function initRestoreTab() {
		const clearLockBtn = document.getElementById('swv-clear-restore-lock-btn');
		if (clearLockBtn) {
			clearLockBtn.addEventListener('click', function () {
				setButtonBusy(clearLockBtn, true, i18n.cancellingRestore || 'Cancelling...');
				ajaxRequest('swv_cancel_restore')
					.then(function (result) {
						showToast((result && result.data && result.data.message) ? result.data.message : 'Lock cleared.', 'warning');
						const parent = clearLockBtn.closest('.swv-callout');
						if (parent) {
							parent.remove();
						}
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Request failed.', 'error');
						setButtonBusy(clearLockBtn, false);
					});
			});
		}

		const form = document.getElementById('swv-restore-form');
		const select = document.getElementById('swv-restore-backup-select');
		const confirmBox = document.getElementById('swv-restore-confirm');
		const startBtn = document.getElementById('swv-start-restore-btn');
		const cancelBtn = document.getElementById('swv-cancel-restore-btn');
		const panel = document.getElementById('swv-restore-progress-panel');
		const completeCard = document.getElementById('swv-restore-complete-card');

		if (!form || !select || !confirmBox || !startBtn || !panel) {
			return;
		}

		function updatePreview() {
			const opt = select.options[select.selectedIndex];
			if (!opt) {
				return;
			}

			const oldUrlEl = document.getElementById('swv-preview-old-url');
			const newUrlEl = document.getElementById('swv-preview-new-url');
			const urlBadge = document.getElementById('swv-preview-url-badge');
			const prefixBadge = document.getElementById('swv-preview-prefix-badge');

			const oldUrl = opt.dataset.oldUrl || '—';
			const newUrl = opt.dataset.newUrl || '';
			const needsReplace = opt.dataset.urlReplace === '1';
			const prefixMismatch = opt.dataset.prefixMismatch === '1';
			const oldPrefix = opt.dataset.oldPrefix || '';
			const newPrefix = opt.dataset.newPrefix || '';

			if (oldUrlEl) {
				oldUrlEl.textContent = oldUrl;
			}
			if (newUrlEl && newUrl) {
				newUrlEl.textContent = newUrl;
			}
			if (urlBadge) {
				urlBadge.className = 'swv-status-badge ' + (needsReplace ? 'is-warn' : 'is-ok');
				urlBadge.textContent = needsReplace
					? (i18n.urlReplaceYes || 'URL replacement will run automatically')
					: (i18n.urlReplaceNo || 'Same site URL (no URL replacement needed)');
			}
			if (prefixBadge) {
				if (prefixMismatch) {
					prefixBadge.hidden = false;
					prefixBadge.textContent = 'Prefix mismatch: ' + oldPrefix + ' → ' + newPrefix;
				} else {
					prefixBadge.hidden = true;
				}
			}
		}

		function syncStartButton() {
			startBtn.disabled = !confirmBox.checked || !select.value;
		}

		select.addEventListener('change', updatePreview);
		confirmBox.addEventListener('change', syncStartButton);
		updatePreview();
		syncStartButton();

		let restoring = false;
		let cancelRequested = false;

		function finishRestore(showCompleteCard) {
			restoring = false;
			setButtonBusy(startBtn, false);
			syncStartButton();
			if (cancelBtn) {
				setButtonBusy(cancelBtn, false);
			}
			if (showCompleteCard && completeCard) {
				completeCard.hidden = false;
			}
		}

		function pollRestoreStep() {
			if (!restoring || cancelRequested) {
				return;
			}

			ajaxRequest('swv_step_restore')
				.then(function (result) {
					if (cancelRequested) {
						return;
					}

					if (!result || !result.success || !result.data) {
						const errMsg = (result && result.data && result.data.message)
							? result.data.message
							: (i18n.requestFailed || 'Restore step failed.');
						showToast(errMsg, 'error');
						panel.hidden = true;
						finishRestore(false);
						return;
					}

					const data = result.data;
					updateRestoreProgressUI(data.progress_percent, data.phase, data.message);

					if (data.done) {
						showToast(data.message || 'Restore complete!', 'success');
						finishRestore(true);
						return;
					}

					window.setTimeout(pollRestoreStep, 150);
				})
				.catch(function () {
					if (cancelRequested) {
						return;
					}
					showToast(i18n.requestFailed || 'Network error during restore.', 'error');
					panel.hidden = true;
					finishRestore(false);
				});
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (restoring) {
				return;
			}

			if (!confirmBox.checked) {
				showToast(i18n.restoreConfirmNeeded || 'Please confirm before restoring.', 'warning');
				return;
			}

			cancelRequested = false;
			restoring = true;
			if (completeCard) {
				completeCard.hidden = true;
			}
			panel.hidden = false;
			updateRestoreProgressUI(2, 'init', i18n.startingRestore || 'Validating backup...');
			setButtonBusy(startBtn, true, i18n.startingRestore || 'Validating...');

			ajaxRequest('swv_start_restore', {
				backup_id: select.value,
				confirm: confirmBox.checked ? '1' : '0',
			})
				.then(function (result) {
					if (!result || !result.success || !result.data) {
						const errMsg = (result && result.data && result.data.message)
							? result.data.message
							: (i18n.requestFailed || 'Could not start restore.');
						showToast(errMsg, 'error');
						panel.hidden = true;
						finishRestore(false);
						return;
					}

					updateRestoreProgressUI(result.data.progress_percent, result.data.phase, result.data.message);
					pollRestoreStep();
				})
				.catch(function () {
					showToast(i18n.requestFailed || 'Request failed.', 'error');
					panel.hidden = true;
					finishRestore(false);
				});
		});

		if (cancelBtn) {
			cancelBtn.addEventListener('click', function () {
				if (!restoring) {
					return;
				}
				if (!window.confirm(i18n.confirmCancelRestore || 'Cancel the active restore job?')) {
					return;
				}

				cancelRequested = true;
				setButtonBusy(cancelBtn, true, i18n.cancellingRestore || 'Cancelling...');

				ajaxRequest('swv_cancel_restore')
					.then(function (result) {
						const msg = (result && result.data && result.data.message)
							? result.data.message
							: 'Restore cancelled.';
						showToast(msg, 'warning');
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Could not cancel restore.', 'error');
					})
					.finally(function () {
						panel.hidden = true;
						finishRestore(false);
					});
			});
		}
	}

	/**
	 * Wire up controls on the Schedule tab.
	 *
	 * @returns {void}
	 */
	function initScheduleTab() {
		const form = document.getElementById('swv-schedule-form');
		if (!form) {
			return;
		}

		const presetSelect = document.getElementById('swv-keep-preset');
		const keepInput = document.getElementById('swv-local-keep-count');
		const gdriveFreq = document.getElementById('swv-gdrive-upload-frequency');
		const gdriveTime = document.getElementById('swv-gdrive-upload-time');
		const saveBtn = document.getElementById('swv-save-schedule-btn');
		const cleanupBtn = document.getElementById('swv-run-retention-btn');

		if (presetSelect && keepInput) {
			presetSelect.addEventListener('change', function () {
				if (presetSelect.value === 'custom') {
					keepInput.hidden = false;
					keepInput.focus();
				} else {
					keepInput.value = presetSelect.value;
					keepInput.hidden = true;
				}
			});
		}

		if (gdriveFreq && gdriveTime) {
			gdriveFreq.addEventListener('change', function () {
				gdriveTime.disabled = gdriveFreq.value === 'after_backup';
			});
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();

			const payload = {
				backup_frequency: form.elements.backup_frequency.value,
				backup_time: form.elements.backup_time.value,
				local_retention_enabled: form.elements.local_retention_enabled.checked ? '1' : '0',
				local_keep_count: form.elements.local_keep_count.value,
				gdrive_schedule_enabled: form.elements.gdrive_schedule_enabled.checked ? '1' : '0',
				gdrive_upload_frequency: form.elements.gdrive_upload_frequency.value,
				gdrive_upload_time: form.elements.gdrive_upload_time.value,
			};

			setButtonBusy(saveBtn, true, i18n.saving || 'Saving...');

			ajaxRequest('swv_save_settings', payload)
				.then(function (result) {
					if (result && result.success && result.data) {
						if (result.data.settings && keepInput) {
							keepInput.value = String(result.data.settings.local_keep_count);
						}
						updateNextRunsUI(result.data.next_runs);
						showToast(result.data.message || 'Settings saved.', 'success');
					} else {
						const msg = (result && result.data && result.data.message)
							? result.data.message
							: (i18n.requestFailed || 'Could not save schedule settings.');
						showToast(msg, 'error');
					}
				})
				.catch(function () {
					showToast(i18n.requestFailed || 'Request failed.', 'error');
				})
				.finally(function () {
					setButtonBusy(saveBtn, false);
				});
		});

		if (cleanupBtn) {
			cleanupBtn.addEventListener('click', function () {
				setButtonBusy(cleanupBtn, true, i18n.runningCleanup || 'Running cleanup...');

				ajaxRequest('swv_run_retention')
					.then(function (result) {
						if (result && result.success && result.data) {
							const hasErrors = result.data.summary
								&& Array.isArray(result.data.summary.errors)
								&& result.data.summary.errors.length > 0;
							showToast(result.data.message || 'Cleanup completed.', hasErrors ? 'warning' : 'success');
						} else {
							const msg = (result && result.data && result.data.message)
								? result.data.message
								: (i18n.requestFailed || 'Cleanup could not run.');
							showToast(msg, 'warning');
						}
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Request failed.', 'error');
					})
					.finally(function () {
						setButtonBusy(cleanupBtn, false);
					});
			});
		}
	}

	/**
	 * Wire up controls on the Settings tab.
	 *
	 * @returns {void}
	 */
	function initSettingsTab() {
		const form = document.getElementById('swv-settings-form');
		if (!form) {
			return;
		}

		const saveBtn = document.getElementById('swv-save-settings-btn');
		const chunkInput = form.elements.chunk_size_mb;
		const exclusionsInput = form.elements.custom_exclusions;

		form.addEventListener('submit', function (event) {
			event.preventDefault();

			const payload = {
				chunk_size_mb: chunkInput.value,
				custom_exclusions: exclusionsInput.value,
			};

			setButtonBusy(saveBtn, true, i18n.saving || 'Saving...');

			ajaxRequest('swv_save_settings', payload)
				.then(function (result) {
					if (result && result.success && result.data) {
						if (result.data.settings) {
							chunkInput.value = String(result.data.settings.chunk_size_mb);
							exclusionsInput.value = result.data.settings.custom_exclusions;
						}
						showToast(result.data.message || 'Settings saved.', 'success');
					} else {
						const msg = (result && result.data && result.data.message)
							? result.data.message
							: (i18n.requestFailed || 'Could not save settings.');
						showToast(msg, 'error');
					}
				})
				.catch(function () {
					showToast(i18n.requestFailed || 'Request failed.', 'error');
				})
				.finally(function () {
					setButtonBusy(saveBtn, false);
				});
		});
	}

	/**
	 * Wire up controls on the Logs tab.
	 *
	 * @returns {void}
	 */
	function initLogsTab() {
		const refreshBtn = document.getElementById('swv-refresh-logs-btn');
		const clearBtn = document.getElementById('swv-clear-logs-btn');

		if (refreshBtn) {
			refreshBtn.addEventListener('click', function () {
				setButtonBusy(refreshBtn, true, i18n.loadingLogs || 'Loading...');

				ajaxRequest('swv_get_logs', { limit: 100 })
					.then(function (result) {
						if (result && result.success && result.data) {
							renderLogs(result.data.lines);
							showToast(result.data.message || 'Logs refreshed.', 'success');
						} else {
							const msg = (result && result.data && result.data.message)
								? result.data.message
								: (i18n.requestFailed || 'Could not load logs.');
							showToast(msg, 'error');
						}
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Request failed.', 'error');
					})
					.finally(function () {
						setButtonBusy(refreshBtn, false);
					});
			});
		}

		if (clearBtn) {
			clearBtn.addEventListener('click', function () {
				if (!window.confirm(i18n.confirmClearLogs || 'Clear all activity log entries?')) {
					return;
				}

				setButtonBusy(clearBtn, true, i18n.loadingLogs || 'Loading...');

				ajaxRequest('swv_clear_logs')
					.then(function (result) {
						if (result && result.success && result.data) {
							renderLogs([]);
							showToast(result.data.message || 'Logs cleared.', 'success');
						} else {
							const msg = (result && result.data && result.data.message)
								? result.data.message
								: (i18n.requestFailed || 'Could not clear logs.');
							showToast(msg, 'error');
						}
					})
					.catch(function () {
						showToast(i18n.requestFailed || 'Request failed.', 'error');
					})
					.finally(function () {
						setButtonBusy(clearBtn, false);
					});
			});
		}
	}

	/**
	 * Initialize the admin interface.
	 *
	 * @returns {void}
	 */
	function init() {
		const app = document.getElementById('swv-admin-app');
		if (!app || !config) {
			return;
		}

		initBackupsTab();
		initGDriveTab();
		initRestoreTab();
		initScheduleTab();
		initSettingsTab();
		initLogsTab();

		app.setAttribute('data-swv-ready', 'true');
	}

	// Expose minimal namespace for upcoming phases.
	window.swvVault = {
		version: config ? config.version : '',
		request: ajaxRequest,
		showToast: showToast,
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
