# Developer & Agent Skills Specification: Simple WP Vault

**Plugin:** Simple WP Vault (`simple-wp-vault`)\
**Target Stack:** WordPress 6.0+ | PHP 7.4–8.3 | MySQL/MariaDB | Vanilla JavaScript\
**Environment:** XAMPP (Local Dev) → Any Single-Site WordPress Host (Production)

---

## 1. Core WordPress Plugin Engineering Skills

* **WordPress Plugin API & Lifecycle:**
  * Proper plugin header, `ABSPATH` direct-access guard (`if ( ! defined( 'ABSPATH' ) ) exit;`), activation/deactivation hooks (`register_activation_hook`, `register_deactivation_hook`), and `uninstall.php` cleanup.
  * Clean OOP architecture using PHP namespace `SimpleWPVault\` with a simple PSR-4-style autoloader inside `includes/` (no Composer bloat required for runtime).
* **Strict Prefixing & Isolation:**
  * Every global function, hook, AJAX action, cron event, option name, transient, and CSS class must use `swv_` / `SWV_` / `swv-`.
  * **Zero custom REST API routes:** Never call `register_rest_route()`. All admin panel communication must use `wp-admin/admin-ajax.php` (`wp_ajax_swv_*`).
* **WP-Cron Scheduling:**
  * Register custom cron intervals via `cron_schedules` filter (e.g., `swv_daily`, `swv_weekly`, `swv_biweekly`, `swv_monthly`).
  * Schedule and reschedule events cleanly when admin settings change; unschedule on deactivation.
  * Separate cron hooks for **backup execution** (`swv_cron_run_backup`), **Google Drive upload** (`swv_cron_upload_gdrive`), and **local retention cleanup** (`swv_cron_cleanup_local`).

---

## 2. Database Export, Import & Serialization Skills

* **Dynamic `$wpdb` Usage:**
  * Never hardcode `wp_`; always read `$wpdb->prefix` and query `SHOW TABLES LIKE ...` to discover all site tables dynamically.
  * Escape identifiers with backticks and handle `NULL`, binary, and special-character values safely when generating SQL `INSERT` statements.
* **Memory-Safe Streaming SQL Dump (`.sql.gz`):**
  * Process tables in configurable row batches (e.g., 500–1,000 rows per step) and track cursor state in a lightweight state option/file so execution can resume across multiple AJAX/WP-Cron ticks.
  * Stream directly to disk with `gzopen()` / `gzwrite()` / `gzclose()` so large databases never exhaust PHP `memory_limit`.
* **Chunked SQL Import (Restore):**
  * Read `.sql.gz` line-by-line via `gzgets()`, buffering only until a complete SQL statement terminator (`;\n`) is reached before calling `$wpdb->query()`.
  * Temporarily disable foreign key checks (`SET FOREIGN_KEY_CHECKS=0;`) during restore and re-enable afterward.
* **Serialization-Safe Search & Replace:**
  * When `site_url` / `home_url` in `manifest.json` differs from the current WordPress URL, recursively traverse:
    * Plain strings
    * PHP serialized strings (`is_serialized()` → `unserialize()` with `allowed_classes => false` → recursive replace → `serialize()`)
    * Nested arrays and objects
  * Skip primary keys and binary columns; update rows in batches.

---

## 3. Filesystem Archiving & 50 MB Chunking Skills

* **Recursive Directory Scanning with Exclusions:**
  * Use `RecursiveIteratorIterator` / `RecursiveDirectoryIterator` with `SKIP_DOTS` to list files inside `WP_CONTENT_DIR`.
  * Normalize Windows (`\`) and Unix (`/`) directory separators so exclusion rules work identically on **XAMPP (Windows)** and Linux servers.
  * Always exclude `wp-content/swv-backups/`, `wp-content/cache/`, `wp-content/upgrade/`, and `wp-content/debug.log`.
* **Batched Zip Archiving:**
  * Prefer PHP `ZipArchive` (process \~100–250 files per step, closing and reopening or tracking offset to stay under `max_execution_time`).
  * Detect `ZipArchive` availability and fall back gracefully to WordPress's bundled `PclZip` (`wp-admin/includes/class-pclzip.php`) if missing.
* **Binary Stream 50 MB Splitting & Reassembly:**
  * Constant: `SWV_CHUNK_SIZE = 52428800` (50 MB).
  * Split using fixed-size binary stream buffers (`fopen('rb')`, `fread( $handle, 1048576 )`, `fwrite()` to `.part001`, `.part002`, etc.)—never `file_get_contents()`!
  * Verify integrity with `hash_file( 'sha256', $path )` recorded inside `manifest.json`.
  * Reassemble parts sequentially in strict numeric order during one-click restore.

---

## 4. Google Drive API v3 Integration Skills (BYO Credentials)

* **OAuth 2.0 Flow via Native PHP / WordPress HTTP API (`wp_remote_post`):**
  * No heavy Google PHP SDK required—keeping the plugin lightweight and conflict-free.
  * Generate consent URL requesting `https://www.googleapis.com/auth/drive.file` scope with `access_type=offline` and `prompt=consent` to guarantee a `refresh_token`.
  * Exchange authorization code on a dedicated `admin.php?page=swv-gdrive` callback handler verified with a CSRF `state` nonce.
  * Auto-refresh expired `access_token` using `refresh_token` before every upload.
* **Resumable Chunked Upload (cURL):**
  * Initiate a resumable upload session (`POST https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable`) including `"parents": ["{folder_id}"]` in the JSON metadata so every file lands in the admin's configured **Google Drive Folder ID**.
  * Stream file slices (e.g., 5 MB or 10 MB per `PUT` request using `Content-Range: bytes start-end/total`) and handle HTTP `308 Resume Incomplete` cleanly.
  * **Strict Rule:** Never call Google Drive `DELETE` endpoints on existing backups.

---

## 5. Admin UI & Vanilla JavaScript Skills

* **AJAX State Machine (No REST API):**
  * Use `fetch()` with `FormData` targeting `ajaxurl` (`admin-ajax.php`).
  * Send `action`, `nonce`, and step parameters; update a clean CSS progress bar and live status log from JSON responses (`wp_send_json_success` / `wp_send_json_error`).
  * Support pause/abort gracefully and display clear, actionable error messages (e.g., missing PHP extension, invalid Folder ID, disk space warning).
* **WordPress Native Admin Styling:**
  * Use standard WordPress admin CSS classes (`wrap`, `nav-tab-wrapper`, `form-table`, `button-primary`, `notice`) so the UI feels native and requires zero external CSS frameworks.

---

## 6. Security & Hardening Skills

* **Capability & Nonce Checks on Every Entrypoint:**
  * `if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( ... , 403 );`
  * `check_ajax_referer( 'swv_admin_nonce', 'nonce' );`
* **Backup Directory Protection:**
  * Auto-create `wp-content/swv-backups/` containing `.htaccess` (`Deny from all` / `Require all denied`), `web.config`, and `index.php`.
* **Path Traversal Prevention:**
  * Validate every requested backup filename/ID against `basename()` and `realpath()` containment inside `wp-content/swv-backups/` before downloading, restoring, or deleting.
* **Sanitization & Escaping:**
  * Sanitize all inputs (`sanitize_text_field`, `absint`, `esc_url_raw`).
  * Escape all outputs (`esc_html`, `esc_attr`, `esc_url`).
  * Redact `client_secret`, `access_token`, and `refresh_token` from all logs and UI dumps.