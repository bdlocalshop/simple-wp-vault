# Product Requirements Document (PRD): Simple WP Vault

**Version:** 1.0\
**Status:** Approved for Development\
**Target Environment:** WordPress 6.0+ | PHP 7.4+ (Tested on PHP 8.x via XAMPP) | Single-Site\
**Isolation Mandate:** Total isolation from third-party plugins and custom REST APIs (`admin-ajax.php` + Vanilla JS only; zero custom REST API routes).

---

## 1. Product Overview

### 1.1 Vision

**Simple WP Vault** is a lightweight, public-ready WordPress plugin designed to create reliable, full backups of any single-site WordPress installation without relying on external SaaS relays or conflicting with existing site APIs.

### 1.2 Goals & Objectives

* Enable any WordPress administrator to back up their **database** and **`wp-content/`** directory on demand or on an automated schedule.
* Guarantee compatibility with shared hosting limits by producing separate, compressed archives split into **50 MB chunks**.
* Provide a built-in **one-click restore** with automatic domain/URL change detection and serialization-safe search-and-replace.
* Support automated, scheduled uploads to **Google Drive** using the administrator's own OAuth 2.0 credentials and a dedicated Folder ID.
* Keep local disk usage under control with configurable retention policies while ensuring Google Drive backups are **never auto-deleted**.

### 1.3 Non-Goals (Out of Scope for v1.0)

* WordPress Multisite support.
* Backing up WordPress core files (`wp-admin/`, `wp-includes/`, root core PHP files) or `wp-config.php`.
* Registering any custom WordPress REST API (`/wp-json/...`) endpoints.
* Central OAuth relay server (users bring their own Google Cloud credentials).
* Automated deletion or retention enforcement on Google Drive.
* Browser-based upload of multi-gigabyte archives for new-site migration (manual FTP/File Manager + phpMyAdmin/WP-CLI upload is the documented fallback for massive sites).

---

## 2. Plugin Identity & Isolation Standards

| Attribute | Value |
| :--- | :--- |
| **Plugin Name** | Simple WP Vault |
| **Plugin Slug / Folder** | `simple-wp-vault` |
| **Text Domain** | `simple-wp-vault` |
| **PHP Namespace** | `SimpleWPVault\` |
| **Function / Hook Prefix** | `swv_` |
| **Constant Prefix** | `SWV_` |
| **Database Option Prefix** | `swv_` (e.g., `swv_settings`, `swv_backup_history`, `swv_gdrive_tokens`) |
| **Admin Communication** | `wp-admin/admin-ajax.php` + Vanilla JavaScript |
| **REST API Usage** | **None (0 custom routes registered)** |

---

## 3. Target Users & Environment

* **Primary User:** WordPress Site Administrators (`manage_options` capability) managing single-site installations on shared hosting, VPS, or local development stacks (XAMPP).
* **Development Environment:** XAMPP (Apache, MySQL/MariaDB, PHP 8.x with `php_zip`, `php_zlib`, and `php_curl` enabled).
* **Public Distribution Requirement:** Must follow WordPress.org coding, security, and internationalization standards so it works safely on any standard WordPress site.

---

## 4. Functional Requirements

### 4.1 Backup Engine (Database + `wp-content`)

* **FR-1.1 Separate Archive Format:** Every backup job must generate two distinct components stored in a timestamped backup set:
  * Database export: `swv-db-{site-slug}-{YYYY-MM-DD-HHmmss}-{hash}.sql.gz`
  * Filesystem export: `swv-content-{site-slug}-{YYYY-MM-DD-HHmmss}-{hash}.zip`
* **FR-1.2 50 MB Chunk Splitting:** Any archive exceeding **50 MB** (`52,428,800` bytes) must be split into sequential 50 MB chunk parts (e.g., `.zip.part001`, `.zip.part002` or `.sql.gz.part001`) so shared hosts can process, download, and upload files reliably within PHP limits.
* **FR-1.3 Execution Chunking (Timeout Prevention):** Both database dumping (row-batched via `$wpdb`) and file archiving (file-batched via `ZipArchive` with `PclZip` fallback) must execute in small, resumable steps driven by AJAX polling (manual runs) or scheduled WP-Cron batches (automated runs).
* **FR-1.4 Built-In Exclusions:** The plugin must automatically exclude:
  * Its own backup storage directory (`wp-content/swv-backups/`).
  * Common cache/temp directories (`wp-content/cache/`, `wp-content/upgrade/`, `wp-content/debug.log`).
  * Optional admin-defined custom exclusion patterns (relative to `wp-content/`).
* **FR-1.5 Backup Manifest:** Each backup set must include a lightweight `manifest.json` recording:
  * Plugin version, WordPress version, PHP version
  * Original `site_url` and `home_url`
  * Original database `$table_prefix`
  * Exact list of archive files, chunk counts, byte sizes, and SHA-256 checksums
* **FR-1.6 Manual "Run Backup Now":** Admin panel must provide a one-click trigger with a live progress bar showing current stage (Database Export → File Archiving → Chunking → Complete).

### 4.2 Automated Scheduling (WP-Cron)

* **FR-2.1 Backup Schedule:** Admin can choose schedule frequency from the panel:
  * Manual only (disabled)
  * Daily (with configurable time of day, e.g., `02:00`)
  * Weekly (with configurable day of week and time)
  * Bi-weekly / Monthly
* **FR-2.2 Google Drive Upload Schedule:** Admin can set a separate schedule/time for uploading completed backups to Google Drive (e.g., immediately after backup completes, or daily at a specific time).
* **FR-2.3 Local Testing Support:** Because WP-Cron only fires on site traffic (especially on XAMPP), the admin panel must display the next scheduled run time and provide a **"Run Now"** button for both backup and Drive upload queues.

### 4.3 Local Retention & Periodic Cleanup

* **FR-3.1 Configurable Retention Limit:** Admin can configure how many local backup sets to keep (presets: `3`, `5`, `10`, or a custom integer `>= 1`).
* **FR-3.2 Periodic Cleanup:** After each successful backup (and via a daily WP-Cron sweep), the plugin deletes the oldest **local** backup sets exceeding the retention limit, removing all associated `.sql.gz`, `.zip`, `.partXXX` chunks, and `manifest.json` files.
* **FR-3.3 Scope Isolation:** Retention cleanup applies **strictly to local server storage**. Remote backups stored on Google Drive are **never** auto-deleted by the plugin.

### 4.4 Google Drive Integration (Bring-Your-Own Credentials)

* **FR-4.1 OAuth 2.0 Settings:** Admin panel provides fields for:
  * Google Cloud **Client ID**
  * Google Cloud **Client Secret**
  * **Google Drive Folder ID** (target folder where all backup files are uploaded)
  * Display of the exact **Authorized Redirect URI** for easy copy-paste into Google Cloud Console.
* **FR-4.2 OAuth Connect / Disconnect Flow:**
  * Admin clicks **Connect Google Drive**, completes Google OAuth consent, and tokens (`access_token`, `refresh_token`) are saved securely in `swv_gdrive_tokens`.
  * Automatic token refresh when the access token expires.
* **FR-4.3 Chunked Resumable Upload:** Backups (including 50 MB split parts) are uploaded using the Google Drive API v3 **resumable upload protocol** via cURL so uploads survive temporary timeouts and stay within PHP memory limits.

### 4.5 One-Click Restore (Built-In)

* **FR-5.1 Same-Site & Backup List Restore:** Admin can view all available local backup sets and click **Restore** on any set (with a confirmation modal warning that current data will be overwritten).
* **FR-5.2 Chunk Reassembly & Integrity Check:** If a backup set contains 50 MB split parts, the restore engine verifies checksums from `manifest.json` and reassembles/streams them cleanly.
* **FR-5.3 Automatic Domain/URL Detection & Serialization-Safe Search-and-Replace:**
  * Before finishing database restoration, the engine compares `site_url` / `home_url` from `manifest.json` against the current site's URL.
  * If they differ, it automatically runs a **serialization-safe search-and-replace** across all restored tables (properly handling serialized PHP arrays/objects and recalculating string lengths).
* **FR-5.4 Post-Restore Cleanup:** Flushes WordPress rewrite rules (permalinks) and clears plugin temp files after completion.

### 4.6 Manual Upload Fallback (New Site / Massive Sites)

* The admin panel must include a concise **Manual Migration / Restore Guide** tab documenting:
  1. Extracting `wp-content.zip` (or reassembled chunks) into `wp-content/` via FTP/SFTP or File Manager.
  2. Importing `database.sql.gz` via phpMyAdmin or WP-CLI (`wp db import`).
  3. Running `wp search-replace` if migrating to a new domain.

---

## 5. Admin Panel UI Structure

Top-level menu item: **WP Vault** (`dashicons-database-export`), accessible only to `manage_options`:

1. **Dashboard / Backups:** Run Backup Now button, live progress bar, list of local backup sets (date, DB size, `wp-content` size, chunk count, Drive upload status), Download, Restore, and Delete actions.
2. **Schedule & Retention:** Backup frequency/time, Google Drive upload schedule/time, local retention count (`3`, `5`, `10`, custom), custom exclusion paths.
3. **Google Drive:** Client ID, Client Secret, Folder ID, Redirect URI (copy button), Connect/Disconnect status, "Upload Latest Now" test button.
4. **Restore / Help:** One-click restore instructions, Manual Upload fallback guide for massive sites, and lightweight debug/activity log viewer.

---

## 6. Security Requirements

* **Storage Protection:** Backup directory `wp-content/swv-backups/` must be auto-created with:
  * `.htaccess` (`Deny from all` / `Require all denied`)
  * `web.config` (for IIS)
  * Empty `index.php` (`<?php // Silence is golden.`)
  * Random hash suffix in every backup filename.
* **Access Control:** Every `admin-ajax.php` action must verify:
  1. `current_user_can( 'manage_options' )`
  2. Valid WordPress nonce (`check_ajax_referer( 'swv_admin_nonce', 'nonce' )`)
* **Input/Output Hygiene:** Sanitize all settings on save (`sanitize_text_field`, `absint`, etc.) and escape all admin output (`esc_html`, `esc_attr`, `esc_url`).
* **SQL Safety:** Use `$wpdb` properly when exporting/importing; validate table names before queries.
* **No Secrets in Logs:** Never write `Client Secret`, `access_token`, or `refresh_token` to log files.

---

## 7. Technical Constraints & Compatibility

* **Minimum PHP:** 7.4 (fully compatible with PHP 8.0, 8.1, 8.2, 8.3).
* **Required Extensions:** `mysqli` (via WordPress `$wpdb`), `zlib` (for `.sql.gz`), `curl` (for Google Drive API).
* **Zip Extension:** `ZipArchive` preferred; fallback to WordPress bundled `PclZip` if unavailable.
* **Database Table Prefix:** Detect `$wpdb->prefix` dynamically; never hardcode `wp_`.
* **File Operations:** Use PHP streams (`fopen`/`fread`/`fwrite`) for 50 MB chunking and reassembly so the plugin never loads an entire archive into RAM.

---

## 8. Acceptance Criteria (MVP Done Definition)

1. Plugin activates cleanly on a fresh WordPress 6.0+ install in XAMPP with zero PHP warnings/notices and zero custom REST API routes registered.
2. Clicking **Run Backup Now** produces separate `database.sql.gz` and `wp-content.zip` files plus `manifest.json` inside the protected `wp-content/swv-backups/` folder.
3. Archives larger than 50 MB are automatically split into sequential 50 MB parts.
4. Retention cleanup keeps only the configured number (`3`, `5`, `10`, or custom) of local backups and removes older files completely.
5. Google Drive connects using admin-entered Client ID, Client Secret, and Folder ID, uploads backup files/chunks cleanly, and never auto-deletes remote files.
6. One-click restore restores database + `wp-content/`, detects any domain/URL change, runs serialization-safe search-and-replace, and leaves the site fully functional.