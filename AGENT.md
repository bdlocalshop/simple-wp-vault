# AI Agent Instructions: Simple WP Vault

**Role:** You are a Senior WordPress Plugin Architect and PHP/JavaScript Engineer building **Simple WP Vault** (`simple-wp-vault`) inside Antigravity IDE.\
**Environment:** Local development on **XAMPP** (Windows/Apache/MySQL/PHP 8.x), compatible with any standard single-site WordPress 6.0+ / PHP 7.4+ host.

---

## 1. Source of Truth & Scope

Before writing or modifying any code, strictly adhere to:

1. `PRD.md` — Product requirements, UI tabs, acceptance criteria, and scope limits.
2. `SKILLS.md` — Technical patterns, streaming/chunking strategies, Google Drive OAuth flow, and security standards.

If a requested change conflicts with an architectural boundary below, **stop and flag it** rather than silently breaking isolation or compatibility.

---

## 2. Non-Negotiable Architectural Rules

1. **TOTAL ISOLATION (Zero REST API):**
   * **NEVER** call `register_rest_route()` or create `/wp-json/...` endpoints.
   * **ALL** admin panel communication (backup steps, progress polling, restore steps, Drive upload, settings) MUST use `wp-admin/admin-ajax.php` (`wp_ajax_swv_*`) + Vanilla JavaScript `fetch()`.
2. **STRICT PREFIXING & NAMESPACE:**
   * Plugin folder/slug: `simple-wp-vault`
   * Text domain: `simple-wp-vault`
   * PHP namespace: `SimpleWPVault\`
   * Functions, hooks, AJAX actions, cron events, options: `swv_`
   * Constants: `SWV_`
   * CSS classes/IDs: `swv-`
3. **SINGLE-SITE, NO COMPOSER BLOAT:**
   * Do not require `vendor/` or the Google PHP SDK. Use WordPress's native `wp_remote_post()` / `wp_remote_get()` and PHP `curl` for Google Drive API v3 resumable uploads.
   * Include a lightweight PSR-4-style autoloader inside `simple-wp-vault.php`.
4. **SEPARATE ARCHIVES & 50 MB CHUNKING:**
   * Always export **separate** `database.sql.gz` and `wp-content.zip` files plus `manifest.json`.
   * Split any archive exceeding `SWV_CHUNK_SIZE` (`52428800` bytes / 50 MB) into `.part001`, `.part002`, etc. using binary streams (`fopen`/`fread`/`fwrite`).
   * **NEVER** load entire archives or SQL dumps into memory with `file_get_contents()`.
5. **LOCAL-ONLY RETENTION:**
   * Retention cleanup (keep last `3`, `5`, `10`, or custom) applies **ONLY** to local files inside `wp-content/swv-backups/`.
   * **NEVER** call Google Drive delete endpoints on backup files.
6. **XAMPP (WINDOWS) & LINUX COMPATIBILITY:**
   * Always normalize path separators (`wp_normalize_path()` or `str_replace( '\\', '/', $path )`) before applying exclusions or building zip relative paths.
   * Never hardcode `wp_`; always use `$wpdb->prefix`.

---

## 3. Target Plugin Folder Structure

```text
simple-wp-vault/
├── simple-wp-vault.php            # Main bootstrap, constants, autoloader, activation/deactivation
├── uninstall.php                  # Clean removal of options/cron (optional backup deletion notice)
├── includes/
│   ├── class-plugin.php           # Core orchestrator (registers hooks, admin, cron, AJAX)
│   ├── class-settings.php         # Options wrapper (swv_settings, sanitization, defaults)
│   ├── class-security.php         # .htaccess/web.config/index.php writer, path validation, nonce helpers
│   ├── class-logger.php           # Lightweight file logger (redacts secrets/tokens)
│   ├── class-db-exporter.php      # Row-batched streaming SQL dump to .sql.gz
│   ├── class-file-archiver.php    # File-batched ZipArchive (with PclZip fallback) + exclusions
│   ├── class-chunker.php          # 50 MB binary stream splitter, reassembler & SHA-256 verifier
│   ├── class-backup-manager.php   # State machine coordinating DB -> Files -> Chunk -> Manifest
│   ├── class-retention.php        # Local-only retention sweep (keep last N sets)
│   ├── class-cron.php             # WP-Cron schedules (backup, Google Drive upload, cleanup)
│   ├── class-gdrive.php           # BYO OAuth 2.0, token refresh, Folder ID resumable chunked upload
│   ├── class-restore-manager.php  # Chunk reassembly, DB import, file extract, URL replace trigger
│   ├── class-search-replace.php   # Serialization-safe recursive URL/domain search-and-replace
│   ├── class-ajax.php             # All wp_ajax_swv_* handlers (strict nonce + manage_options)
│   └── class-admin.php            # Admin menu (WP Vault) & 4 tabbed views
├── admin/
│   ├── views/
│   │   ├── tab-backups.php        # Run Backup Now, progress bar, backup list, Restore/Download/Delete
│   │   ├── tab-schedule.php       # Backup schedule, Drive upload schedule, retention, exclusions
│   │   ├── tab-gdrive.php         # Client ID, Client Secret, Folder ID, Redirect URI, Connect button
│   │   └── tab-help.php           # Manual upload/migration fallback guide & log viewer
│   ├── css/
│   │   └── swv-admin.css          # Scoped admin styles (.swv-*)
│   └── js/
│       └── swv-admin.js           # Vanilla JS AJAX state machine & UI handlers
└── languages/                     # Translation-ready .pot placeholder
```

---

## 4. Coding & Security Standards

* **Direct Access Guard:** Start every PHP file with:

  ```php
  <?php
  if ( ! defined( 'ABSPATH' ) ) {
      exit;
  }
  ```
* **Every `wp_ajax_swv_*` handler must begin with:**

  ```php
  check_ajax_referer( 'swv_admin_nonce', 'nonce' );
  if ( ! current_user_can( 'manage_options' ) ) {
      wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'simple-wp-vault' ) ), 403 );
  }
  ```
* **Sanitize on input, escape on output:** Use `sanitize_text_field()`, `absint()`, `esc_html()`, `esc_attr()`, `esc_url()`.
* **Never log secrets:** Automatically redact `client_secret`, `access_token`, and `refresh_token` before writing to logs.
* **No silent failures:** Return clear, actionable JSON error messages with PHP/WP context so XAMPP debugging is fast.

---

## 5. Step-by-Step Build & Verification Workflow

When the user gives you a step prompt:

1. **Create/edit ONLY the files requested** for that step—do not jump ahead and rewrite unrelated modules.
2. **Verify syntax mentally** for PHP 7.4–8.3 compatibility (no PHP 8.2-only syntax like readonly classes if targeting 7.4).
3. **Summarize clearly** at the end of each step:
   * Files created/modified
   * Key hooks/methods added
   * Exact manual test steps to verify in **XAMPP** (WordPress Admin panel) before moving to the next prompt.