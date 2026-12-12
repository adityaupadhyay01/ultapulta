# Integration Test & Verification Report

**Project:** Project Workspace (Lightweight 2017–2018 Project Collaboration Platform)  
**Test Date:** 2026-11-11  
**Test Environment:** Isolated disposable MariaDB 10.4.32 (port `3307`), PHP 8.2.12 built-in HTTP server (`127.0.0.1:8899` via `tests/http_router.php`), isolated temporary storage directory, and in-memory SQLite PDO test harness.

---

## 1. Environment Details

| Component | Detected / Test Runtime | Notes |
|---|---|---|
| **PHP Runtime** | PHP `8.2.12` (CLI / built-in server, `C:\xampp\php\php.exe`) | PHP 7.1/7.2 binary is not installed on the host; codebase maintains PHP 7.1+ syntax compatibility. |
| **PHP Extensions (default `php.ini`)** | `PDO`, `pdo_mysql`, `pdo_sqlite`, `fileinfo`, `curl`, `mbstring`, `openssl`, `json`, `session` | `zip` (`php_zip.dll`) exists in `C:\xampp\php\ext` but is disabled in default `C:\xampp\php\php.ini`. Integration tests loaded it explicitly with `-d extension=zip`. |
| **Database Server (Test)** | `10.4.32-MariaDB` (`C:\xampp\mysql\bin\mysqld.exe`) | Initialized in an isolated disposable data directory on `127.0.0.1:3307` with `database/schema.sql` imported cleanly (8 tables). Host `MySQL80` (port `3306`) was untouched. |
| **Composer / PHPUnit** | Not installed on host (`vendor/` absent) | Application uses fallback PSR-4 autoloader (`app/Core/Autoload.php`). Standalone unit/integration runner (`tests/run_tests.php`) and live HTTP E2E runner (`tests/e2e_http_test.php`) were executed instead of `./vendor/bin/phpunit`. |
| **Apache 2.4 (`httpd.exe`)** | Installed at `C:\xampp\apache\bin\httpd.exe` (not running) | `public/.htaccess` and `storage/.htaccess` were not executed under live Apache `mod_rewrite`. |

### Missing Dependency / Setup Instructions
To enable `ext-zip` permanently in XAMPP PHP and install Composer/PHPUnit:
1. Edit `C:\xampp\php\php.ini` and uncomment `;extension=zip` → `extension=zip`.
2. Install Composer (`https://getcomposer.org`) and run `composer install` in the project root to enable `./vendor/bin/phpunit`.

---

## 2. Tests Executed

| Suite | Command | Scope | Result |
|---|---|---|---|
| **PHP Syntax Lint** | `php -l` across all `.php` files | All 45 PHP files | **PASS** (0 syntax errors) |
| **Unit & Model Integration Suite** | `php -d extension=zip tests/run_tests.php` | 9 unit tests + 9 SQLite PDO & filesystem integration tests | **18 PASS, 0 FAIL, 0 SKIP** |
| **Live HTTP + MariaDB E2E Suite** | `php -d extension=zip tests/e2e_http_test.php` (against `http://127.0.0.1:8899` + MariaDB `127.0.0.1:3307`) | 17 end-to-end HTTP, multipart upload, ZIP, RBAC, security, and purge tests | **17 PASS, 0 FAIL** |
| **PHPUnit CLI Runner** | `./vendor/bin/phpunit` | `tests/Unit/*` and `tests/Feature/*` | **BLOCKED** (Composer/`vendor/` not installed) |
| **Apache 2.4 `.htaccess` Live Test** | Apache HTTP server | `public/.htaccess` & `storage/.htaccess` rule execution | **NOT RUN** (Tested via PHP built-in server + `tests/http_router.php`) |

---

## 3. Passed Tests

### Phase 2 — Authentication Integration
- **PASS**: Protected routes (`/projects`) redirect unauthenticated requests (`302` → `/login`).
- **PASS**: CSRF validation rejects state-changing POST submissions lacking `_csrf_token` (`403`).
- **PASS**: User registration creates user record in MySQL, sets `HttpOnly` and `SameSite=Lax` session cookie, and redirects to `/projects`.
- **PASS**: Duplicate email registration is rejected cleanly without creating duplicate DB rows.
- **PASS**: Logout invalidates the session; subsequent access to `/projects` redirects to `/login`.
- **PASS**: Login rejects incorrect credentials and regenerates `PHPSESSID` upon valid authentication.
- **PASS**: Login rate limiter throttles requests after 5 failed attempts (`RateLimiter::check` blocks even valid credentials during cooldown).

### Phase 3 — Project Management
- **PASS**: Project creation, dashboard listing, project workspace opening, and settings update (`POST /projects/{id}/update`).
- **PASS**: Unauthorized user (Outsider) receives `403` on project browse, settings, update, and delete endpoints.
- **PASS**: Soft-deleting a project hides it from active listings and returns `404` on direct access; restoring it recovers active access.

### Phase 4 — File Management
- **PASS**: Nested folder creation (`docs/specs`), multipart HTTP file upload, folder browsing, text preview, and exact byte-for-byte download with `X-Content-Type-Options: nosniff` and `Content-Disposition: attachment`.
- **PASS**: File rename (`spec.txt` → `readme.md`), recursive folder rename (`docs` → `documentation`, cascading `folder_path` to descendants), project file search (`?q=readme`), full project ZIP export (`ZipArchive` verified extracted bytes at `documentation/specs/readme.md`), individual file delete, and recursive folder + nested file delete.

### Phase 5 — File Versioning
- **PASS**: File replacement creates `v2` while preserving `v1` in `file_versions`; SHA-256 checksums, `file_size`, `mime_type`, and version metadata verified in DB and `/history`.
- **PASS**: Earlier version `v1` download and current `v2` download return exact original payloads.
- **PASS**: Optimistic concurrency check inside transaction rejects stale replacement (`expected_version_id = v1_id` when current is `v2_id`) and missing `expected_version_id`.
- **PASS**: Failed/empty upload does not corrupt or overwrite active `v2`.
- **PASS**: Restoring `v1` creates immutable `v3` pointing to a verified copy of `v1` bytes without destroying `v1` or `v2`.

### Phase 6 — Collaboration & RBAC
- **PASS**: Registered independent `Owner`, `Editor`, `Viewer`, and `Outsider` accounts.
- **PASS**: Email invitation stores only `SHA-256(token)` in `invitations.token`, rejects duplicate pending invitations, rejects email-mismatched acceptance, enforces single-use acceptance, rejects revoked invitations (`410 Gone`), and rejects expired invitations (`410 Gone`).
- **PASS**: Direct HTTP RBAC enforcement:
  - `Viewer`: `200` on browse/download/activity; `403` on `create-folder`, `rename`, `delete`, `restore`, `settings`, `invite`, and `project/delete`.
  - `Editor`: `302` success on file/folder mutations; `403` on owner-only routes (`settings`, `update`, `delete`, `invite`).
  - Removal of `Editor` by `Owner` immediately revokes access (`403` on next request).

### Phase 7 — Security Testing
- **PASS**: XSS payloads in project names and file contents are HTML-escaped (`&lt;script&gt;...`).
- **PASS**: SQL injection payloads in search (`?q=' OR '1'='1`) and URL IDs (`/projects/1' OR '1'='1/files`) do not trigger SQL errors or bypass authorization.
- **PASS**: Cross-project IDOR returns `404` when requesting another project's `fileId`.
- **PASS**: Disguised PHP upload (`evil.png` with `<?php ... ?>` payload) and dangerous `.phtml` extension are rejected.
- **PASS**: Legitimate `.php` source code uploads are stored outside public web root with 32-char hex filenames, escaped on preview, and streamed as `attachment` on download.
- **PASS**: Direct HTTP requests to `/.env` and `/storage/files` return `404` (router confinement).
- **PASS**: `bin/purge-deleted.php` permanently removes expired (`>30` days) soft-deleted project DB rows and disk payloads.

---

## 4. Failed Tests

- **0 Failed** in the final run of `tests/run_tests.php` (18/18 passed) and `tests/e2e_http_test.php` (17/17 passed).  
  *(Three defects discovered during initial test execution were fixed and re-tested to pass; see Sections 6 & 7.)*

---

## 5. Blocked & Not Run Tests

| Test | Classification | Reason |
|---|---|---|
| PHPUnit execution (`./vendor/bin/phpunit` on `tests/Unit/*` & `tests/Feature/*`) | **BLOCKED** | Composer and `vendor/` dependencies are not installed in the host environment. Equivalent test assertions were executed directly via `tests/run_tests.php` and `tests/e2e_http_test.php`. |
| Live Apache 2.4 `.htaccess` / `mod_rewrite` / `storage/.htaccess` enforcement | **NOT RUN** | Apache `httpd.exe` was not started; HTTP tests ran via PHP built-in web server with `tests/http_router.php`. |
| Production HTTPS `Secure` cookie transmission over TLS | **NOT RUN** | Local test server ran over plain HTTP (`127.0.0.1:8899`); HTTPS detection logic was unit-tested via `Session::isHttps()` with simulated server variables. |

---

## 6. Bugs Discovered During Testing

1. **MySQL `LIKE ... ESCAPE '\\'` Syntax Error (`app/Models/File.php`)** — *Severity: High*  
   Inside PHP double-quoted SQL strings (`searchInProject`, `rename`, `softDeleteRecursive`), `'\\'` evaluated to a single backslash `\`, causing MySQL/MariaDB to interpret `ESCAPE '\'` as an unterminated string literal (`HTTP 500` on file search and broken recursive folder rename/delete). This bug was masked under SQLite because SQLite does not treat `\` as a string escape character.
2. **Numeric Route Parameter Type-Juggling (`app/Core/Router.php`)** — *Severity: Medium*  
   Route parameters like `{id}` used `[^/]+`, allowing malformed/SQLi-like URL segments (`/projects/1' OR '1'='1/files`) to match and get cast via `(int)` in models to project `1` (`HTTP 200` instead of `404`).
3. **`bin/purge-deleted.php` Ignored Environment Overrides** — *Severity: Low*  
   `bin/purge-deleted.php` read `.env` unconditionally without checking process environment variables (`getenv()`), preventing isolated test execution against non-production databases.
4. **`FileController::rename()` Caught `PDOException` as `RuntimeException`** — *Severity: Low*  
   `PDOException` extends `RuntimeException` in PHP; `catch (\RuntimeException $e)` in `rename()` would flash raw PDO error messages to the UI.

---

## 7. Fixes Implemented

- [`app/Models/File.php`](../../app/Models/File.php): Changed `escapeLike()` and all `LIKE ... ESCAPE` queries (`searchInProject`, `rename`, `softDeleteRecursive`) to use `ESCAPE '!'` (standard SQL, unambiguous across MySQL 5.7, MySQL 8.0, MariaDB, and SQLite).
- [`app/Core/Router.php`](../../app/Core/Router.php): Constrained `{id}` and `{*Id}` route parameters to `[0-9]+` so non-numeric/malformed IDs return `404`.
- [`app/Controllers/FileController.php`](../../app/Controllers/FileController.php): Added explicit `catch (\PDOException $e)` before `catch (\RuntimeException $e)` in `rename()` to avoid leaking DB errors when `APP_DEBUG=false`.
- [`bin/purge-deleted.php`](../../bin/purge-deleted.php): Allowed `getenv()` overrides to take precedence over `.env` values for isolated CLI runs.
- [`tests/http_router.php`](../../tests/http_router.php) & [`tests/e2e_http_test.php`](../../tests/e2e_http_test.php): Added disposable MariaDB + live HTTP integration test harness covering Phases 2–7.

---

## 8. Security Findings

- All tested OWASP baseline controls (CSRF on POST, `password_hash`/`password_verify`, session ID regeneration on login, `HttpOnly` + `SameSite=Lax` cookies, prepared PDO statements, `e()` HTML output escaping, SHA-256 hashed single-use/expiring/revocable/email-bound invitation tokens, `finfo` MIME validation, storage outside web root, path confinement, and RBAC checks on direct endpoints) passed verification in the isolated test environment.
- **Note on `php.ini` / `ext-zip`**: Production Apache/PHP deployments must enable `extension=zip` in `php.ini` for `GET /projects/{id}/download-zip` to operate, and configure Apache `DocumentRoot` strictly to `public/` (with `storage/.htaccess` as defense-in-depth).

---

## 9. Remaining Limitations

1. Host `C:\xampp\php\php.ini` does not enable `extension=zip` by default (required `-d extension=zip` on CLI).
2. Host PHP version is `8.2.12`; runtime behavior on PHP `7.1`/`7.2` specifically was not executed (syntax and APIs remain compatible).
3. Live Apache 2.4 virtual host rewrite and HTTPS TLS cookie transmission were not executed in this local CLI environment.
4. Composer/`vendor/` (`vlucas/phpdotenv` and `phpunit/phpunit`) was not installed; tests and HTTP server ran using the built-in PSR-4 fallback autoloader (`app/Core/Autoload.php`).
