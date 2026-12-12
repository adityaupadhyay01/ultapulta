# Changelog

## Unreleased — License

- **License changed from MIT to "All rights reserved"** (`LICENSE`, `composer.json` `"license": "proprietary"`). No permission to copy, use, redistribute or use for AI training without written permission. Third-party components keep their own licenses.
- New 36-second highlights video (`demo-video/ultapulta-highlights.mp4`) next to the 81-second walkthrough.
- `showcase/`: a code-free README with screenshots for a public showcase repository.

## Unreleased — Rebrand to ULTAPULTA

- The product is now called **ULTAPULTA** ("Your files. Your versions. Your kind of chaos."). Navigation wordmark, page titles (`<page> · ULTAPULTA`), footer, meta description, theme colour, error-page tab title and `APP_NAME` default changed.
- New mark (a "U" followed by an upside-down "U"): `public/favicon.ico`, `public/assets/img/favicon.svg`, `apple-touch-icon.png`, `icon-512.png`; wordmark for the README in `docs/brand/`.
- README introduction rewritten; it no longer says CI has run on PHP 7.1/7.2 (it is configured but has not run).
- **Unchanged on purpose:** routes, database and table names (`project_workspace`), migrations, namespaces, environment keys (including `VC_TEST_*`), deploy paths (`/var/www/project-workspace`), the release folder name and the Composer package name. Historical reports in `docs/reports/` keep the old name.
- Screenshots and the demo video were recaptured with the new name.

## Unreleased — Engineering hardening (see `docs/reports/ENGINEERING_AUDIT.md`)

### Operator-visible changes
- **`GET /health`**: `200 {"status":"ok"}` or `503 {"status":"fail"}` (database + writable storage).
- **Maintenance mode**: `php bin/maintenance.php on|off|status`; every request gets 503 with `Retry-After: 300` while on. New `MAINTENANCE_FILE`.
- **`bin/verify-storage.php`**: read-only consistency check of payloads (missing, size, SHA-256, outside storage, orphans); `--quick`, `--json`, `--delete-orphans`.
- **`deploy/backup.sh`**: storage is archived before the database dump (no missing payloads after a restore); `.env` is parsed, not executed; the DB password no longer appears on the command line. `APP_DIR`, `BACKUP_DIR`, `RETENTION_DAYS` can be overridden.
- **ZIP export limits** for folders and checkpoints: `MAX_ZIP_BYTES` (1 GB), `MAX_ZIP_FILES` (10 000).
- **File browser paging**: `FILES_PER_PAGE` (200). Measured with 5000 files in one folder: 12.6 MB / 0.505 s before, 516 KB / 0.12 s after.
- `deploy/apache-vhost.conf` compresses CSS/JS (`mod_deflate`); HTML deliberately not.
- `X-Forwarded-Proto` is only trusted from `TRUSTED_PROXIES`.

### Changed
- **CSRF failure is now 419 Page Expired** (was 403), for pages and JSON. Sent with a full status line because Apache/mod_php turns a bare 419 into 500.
- **Rate limits answer AJAX with 429** + `Retry-After`; form posts keep redirect + message.
- **Error page** keeps "Khel khatam / Khel khatam hua. / Error aa gaya." and adds one line naming the status (403, 404, 410, 413, 419, 429, 500, 503) and a "Wapas jao" link.
- `ProjectController` uses `Access::requireProject` (AJAX callers now get JSON for its 403/404 too).

### Fixed
- Search silently stopped at 200 results; the page now says "First 200 items" and asks for a longer search term when there are more.
- `/health` and maintenance responses started a PHP session (a cookie and a session file for every monitor poll); the session now starts only after those checks.
- Merging on the conflict page converted CRLF files to LF; the current version's line endings are now kept. Merged text must be valid UTF-8.
- Conflict resolution locked the conflict row before the file row (opposite order to uploads/purge); possible deadlock removed.
- Diff line numbers had 2.8:1 contrast; now 5.7:1.

### Tests
- `tests/run_tests.php`: 43 cases (6 new). PHPUnit: 39 tests (`EngineeringHardeningTest`). `tests/e2e_features_test.php`: 25 checks (5 new, incl. two sessions resolving one conflict in parallel).
- Assertions changed on purpose: CSRF status 403 → 419 in three suites (approved behaviour change). The HTTP-suite outsider check now fetches a fresh token first: it previously got 403 from a **stale CSRF token**, not from the access check, so it was not testing authorization. The `isHttps` unit test now checks trusted and untrusted proxies instead of trusting the header unconditionally.

## Unreleased — Edit conflict page

### Added
- **Resolve conflict page** (`/projects/{id}/conflicts/{conflictId}`). When a replacement is based on an older version than the current one, the upload is kept as a pending conflict instead of being rejected. The uploader sees who saved what, a line diff for text files, and can keep their version, save their own, keep both (as `name (conflicted copy, User).ext`) or combine both with an automatic three-way merge; overlapping changes are marked with `<<<<<<<`/`>>>>>>>` and must be edited before saving.
- `App\Services\TextMerge` (dependency-free line diff and diff3-style merge), `App\Services\ConflictResolution`, `App\Models\FileConflict`, `ConflictController`, `templates/files/conflict.php`.
- Migration `006_file_conflicts.sql`.
- Banners on the file list and file page while a user has unresolved conflicts; activity entries for conflicts and their resolution.

### Changed
- A stale replacement (`expected_version_id` older than the current version) now leads to the conflict page (HTTP 302, or JSON 409 for AJAX) instead of an error and a discarded upload. Uploading bytes identical to the newer version is not a conflict.
- The same-file-type check for replacements now runs before the conflict check.
- Purging a file from Trash also removes uploads still waiting in its conflicts.
- UI: plain blue-and-white stylesheet; emoji icons, typographic quotes and dashes, avatars and coloured badges removed.

- **One error page for every error** (403, 404, 410, 500): a plain white page with "Khel khatam", "Khel khatam hua." and "Error aa gaya.", without the site layout. Status codes are unchanged; AJAX requests still get JSON. The 500 page no longer shows a reference id (it remains in the log).

### Fixed
- The PHP built-in test server must be started with `-t public` to serve CSS/JS; CI and `docs/TESTING.md` were missing it.
- `HEAD` requests returned 404 for every page (uptime monitors use HEAD); they are now answered like `GET`.
- An error during page rendering could print part of the page before the error page; buffered output is now discarded first.

### Tests
- `tests/run_tests.php`: 37 cases (3 new). PHPUnit: 31 tests (`ConflictResolutionTest`). `tests/e2e_features_test.php`: 20 checks (3 new). One existing assertion was updated because a stale replace now creates a conflict instead of throwing; the new assertions check that no version is created and the current content is untouched.

## 1.0.0-dev — Uploads, invitations, Trash, notes and checkpoints (2026-11-14)

Same stack (PHP 7.1-compatible, MySQL/MariaDB, jQuery 3, Bootstrap 4, Apache 2.4). No new Composer dependencies.

### Operator-visible changes
- **Migrations 003–005**: `rate_limits.subject`; version notes, restore provenance and Trash columns; `project_checkpoints` and `checkpoint_files`. Run `php database/migrate.php`.
- **Timestamps are now stored in UTC** (PHP and the MySQL session). Rows written earlier in local time display shifted by the server's UTC offset. New `APP_DISPLAY_TIMEZONE`.
- **Login throttling counts failures only**, per account (`RATE_LIMIT_LOGIN_ATTEMPTS`, default 5) and per IP (`RATE_LIMIT_LOGIN_IP_ATTEMPTS`, default 20). New `TRUSTED_PROXIES`.
- **Delete now means "move to Trash"**; nothing is purged automatically unless `TRASH_RETENTION_DAYS` is set.
- **Replacing a file requires the same file type** (aliases such as jpg/jpeg allowed); renaming is unchanged.
- `public/.htaccess` no longer contains `php_flag` (works with PHP-FPM) and denies backup/config fragments. CSP and other headers are sent by PHP on every page.
- New settings: `MAX_UPLOAD_FILES`, `ALLOW_EXTENSIONLESS_UPLOADS`. New `deploy/php-production.ini`, `bin/build-release.php`, `.gitattributes`, GitHub Actions workflow.
- Technical reports moved to `docs/reports/`; new `docs/` guides; README rewritten. Personal machine paths removed from tests and reports.

### Added
- Multi-file and folder upload (relative paths preserved), batched AJAX uploads with progress, per-file results, client-side size/type checks, double-submit protection; works without JavaScript as a plain form.
- Identical re-uploads create no new version.
- Files without an extension and dotfiles (`Makefile`, `.gitignore`); `.htaccess`/`.user.ini`/`web.config` refused.
- Version notes ("What changed?") on upload, replace and restore; restore provenance ("Restored from v1"); history shows notes, provenance and "uploaded as".
- Trash: list, restore (folders as a unit, "(restored)" on conflicts, relocation if the original folder is gone), owner-only permanent deletion with explicit confirmation.
- Project checkpoints: create (editor), inspect against current state, download as ZIP (viewer), restore with automatic safety checkpoint and optional "move added files to Trash", delete (owner).
- Invitations for people without an account: guest invitation page, pre-filled registration, return to the invitation after sign-up; "New link" regenerates a token and invalidates the old one; expired invitations shown with a re-issue option.
- Readable activity feed with links, notes, filters and paging; storage breakdown (current / older versions / Trash); folder ZIP export including empty folders.
- Shared project header/navigation partial, role descriptions, accessible labels, focus styles, small-screen layout, reduced-motion support, versioned asset URLs.

### Fixed
- **Invitation accept/decline buttons never worked**: the page posted the stored SHA-256 hash instead of the raw token (pre-existing bug; the E2E suite posted the raw token directly and missed it).
- Login throttle could be reset by signing into another account from the same IP.
- Downloads used the name a version was uploaded under instead of the file's current name; historical downloads are now `<name>-vN.<ext>`.
- Hidden `required` file inputs could silently block form submission; upload-zone click forwarding replaced by a native `<label>`.
- Error flash messages no longer disappear automatically.
- Expired-session POSTs no longer redirect to a POST-only URL after login.
- 403/404 pages show the specific reason.
- `X-Forwarded-For` trust list (`trusted_proxies`) was read but never configurable.
- Original E2E suite left uploaded payloads behind after truncating its tables.

### Tests
- `tests/run_tests.php`: 34 cases (9 new feature tests). PHPUnit: 28 tests (`WorkflowFeaturesTest`).
- New live suite `tests/e2e_features_test.php` (17 checks incl. authorization matrix for every new route).
- All live suites pass on Apache 2.4 (threaded) + MariaDB 10.4 locally; CI workflow added for PHP 7.1/7.2/8.2/8.3, MySQL 5.7 and MariaDB 10.6 (not yet run — requires pushing to GitHub).

## 0.9.0-dev — P0 integrity & operability fixes (2026-11-13)

Implements the P0 items from `PRODUCT_IMPROVEMENT_AUDIT.md` (G1, G2, G3, H1, F1/I5/M3).

### Breaking / operator-visible changes

- **`database/schema.sql` was retired.** Use `php database/migrate.php` for new installs and upgrades.
  Existing databases created from the old schema are adopted automatically (no data changes).
- **New migration `002_unique_live_file_names`** adds a generated column `files.live_name_key`
  and unique key `uk_files_live_name`. It fails cleanly (before any change) if existing data already
  contains two live items with the same name in one folder; the migration header lists the query to find them.
- The pre-baseline script moved to `database/migrations/legacy/pre_baseline_002_audit_remediation.sql`
  (manual use only, for databases older than the audit remediation).
- New environment variables: `LOG_PATH`, `LOG_LEVEL`, `MIGRATE_DB_USER`, `MIGRATE_DB_PASS`.

### Fixed

- **G1 – Migrations.** `database/migrate.php` is now a real runner: honours `DB_NAME`, creates the
  database if needed, tracks applied files in `schema_migrations`, is safe to re-run, splits statements
  so a failure is reported precisely, supports `--status`, and accepts a separate maintenance account.
- **G2 – Duplicate names under concurrency.** Live file/folder names are unique per folder at the database
  level (case-insensitive). Concurrent same-name uploads/folder creations now produce one item and a clear
  "someone else created … at the same moment" message instead of duplicates or HTTP 500.
  Verified on MariaDB 10.4 + Apache 2.4 (threaded): pre-fix code produced duplicate folders and
  30 HTTP 500s in 320 parallel requests; fixed code produced 320 redirects and no duplicates.
- **G3 – Uploads into missing folders.** Upload and folder creation verify (and lock) the destination
  folder inside the transaction; a deleted or invented path is rejected instead of creating invisible files.
- **H1 – Upload limits.** A request larger than `post_max_size` now gets "larger than the maximum upload size"
  instead of "Invalid security token"; PHP upload error codes map to readable messages; the upload dialogs show
  the effective limit (smallest of `MAX_UPLOAD_SIZE`, `upload_max_filesize`, `post_max_size`) and the browser
  rejects oversized files before sending them. Required php.ini settings are documented in the README.
- **F1/I5/M3 – Logging.** New `App\Core\Logger` writes JSON lines to `LOG_PATH`. Unhandled exceptions
  (now caught as `\Throwable`), PHP warnings/fatals, controller failures and security events (failed login,
  CSRF failure, access denied, rate limiting, oversized uploads) are logged with a request id shown on the 500 page.
  Traces never include call arguments; invitation tokens in URLs are redacted. `deploy/logrotate.conf` added.
- Upload/replace/restore failures caused by PHP `Error`s now roll back and remove the stored payload
  (previously only `Exception`s were cleaned up).

### Tests

- `tests/run_tests.php`: 25 cases (7 new). PHPUnit: 22 tests (new `tests/Feature/FileIntegrityTest.php`).
- New live script `tests/e2e_p0_regression.php` (11 cases, includes truly parallel requests via `curl_multi`).
  Parallel checks require a multi-threaded server (e.g. Apache); PHP's built-in server on Windows serves one
  request at a time.
