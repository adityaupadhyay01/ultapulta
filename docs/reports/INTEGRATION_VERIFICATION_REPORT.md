# Integration Verification Report

**Project:** Project Workspace (Lightweight 2017–2018 Project Collaboration Platform)  
**Date:** 2026-11-11  
**Host Runtime:** PHP `8.2.12`, Apache `2.4.58` (Win64, OpenSSL `3.1.3`), MariaDB `10.4.32`, Composer `2.11.2`, PHPUnit `9.6.38`

---

## 1. Environment Versions

| Component | Version / Path | Status |
|---|---|---|
| PHP | `8.2.12` (`C:\xampp\php\php.exe`) | Active |
| Extensions | `PDO`, `pdo_mysql`, `pdo_sqlite`, `fileinfo`, `curl`, `mbstring`, `openssl`, `json`, `session`, `zip` (`-d extension=zip` / isolated `php.ini`) | Verified |
| Composer | `2.11.2` (`composer.phar`) | Verified (`vendor/` & `composer.lock` generated) |
| PHPUnit | `9.6.38` (`vendor/phpunit/phpunit/phpunit`) | Executed |
| Database (Test) | `10.4.32-MariaDB` (isolated port `3307`) | Executed |
| Web Server (Test) | `Apache/2.4.58` + `mod_php` + `mod_ssl` + `mod_rewrite` + `mod_headers` | Executed |

---

## 2. Commands Executed & Results

| Check | Command | Status | Summary |
|---|---|---|---|
| PHP Syntax Lint | `php -l` on all non-vendor `.php` files | **PASS** | 0 syntax errors |
| Standalone Unit + SQLite Suite | `php -d extension=zip tests/run_tests.php` | **PASS** | 18 passed, 0 failed, 0 skipped |
| PHPUnit Unit & Feature Suites | `php -d extension=zip vendor\phpunit\phpunit\phpunit --configuration phpunit.xml` | **PASS** | 17 tests, 62 assertions, 0 failures |
| Apache 2.4 + HTTPS + DR Suite | `php -d extension=zip tests/apache_https_verify.php` | **PASS** | 10 passed, 0 failed |
| Live E2E HTTP + MariaDB (over Apache HTTPS) | `php -d extension=zip tests/e2e_http_test.php` (`https://127.0.0.1:8443`) | **PASS** | 17 passed, 0 failed |
| PHP 7.1 / 7.2 Live Execution | Docker / PHP 7.1/7.2 runtime | **BLOCKED** | Docker and PHP 7.1/7.2 binaries not installed (static AST scan passed) |
| External Staging Deployment | Remote host deployment | **BLOCKED** | No staging server or credentials provided |

---

## 3. Bugs Discovered & Fixed

1. **`composer.json` PHPUnit constraint (`^7.0`)**: Blocked by Composer security advisory (`PKSA-z3gr-8qht-p93v`) and incompatible with PHP 8.2. Updated `require-dev` in [`composer.json`](../../composer.json) to `"phpunit/phpunit": "^7.5 || ^9.6"`.
2. **PHPUnit 9.6 compatibility in test classes**: Updated `setUp(): void` / `tearDown(): void` signatures in [`CSRFTest.php`](../../tests/Unit/CSRFTest.php) and [`PlatformIntegrationTest.php`](../../tests/Feature/PlatformIntegrationTest.php) (valid on PHP 7.1+), and replaced `assertNotContains` string assertion with `assertFalse(strpos(...) !== false)` in [`HelperFunctionsTest.php`](../../tests/Unit/HelperFunctionsTest.php).
3. **Test assertion fix in [`PlatformIntegrationTest.php`](../../tests/Feature/PlatformIntegrationTest.php)**: `searchInProject($project, 'spec')` legitimately returned 2 rows (renamed folder `specs` and `specs/spec.md`); updated assertions to verify both count 2 for `'spec'` and count 1 for `'spec.md'`, and added `testConcurrentReplacementAndZipExport()`.
4. **Apache `.env` rule behavior in [`tests/e2e_http_test.php`](../../tests/e2e_http_test.php)**: Apache's `<FilesMatch "^\."> Require all denied` returns `403` (stronger than PHP router's `404`); updated assertion to accept `403` or `404` while ensuring `.env` contents never leak.

---

## 4. Security & Reliability Verification Summary

- **Authentication & Sessions**: Registration, login, logout, duplicate email rejection, CSRF enforcement (`403`), IP rate limiting (`5` attempts), session ID regeneration after login, and `HttpOnly; Secure; SameSite=Lax` cookie attributes verified over live Apache HTTPS: **PASS**.
- **RBAC & Invitations**: `Owner`, `Editor`, `Viewer`, and `Outsider` isolation verified on direct HTTP endpoints; hashed invitation tokens (`SHA-256`), single-use, expiration (`410`), revocation (`410`), email binding, and immediate access removal verified: **PASS**.
- **File Safety & Versioning**: Nested folders, multipart upload, preview HTML escaping, exact-byte download, `rename`, recursive `delete`, search, ZIP archive extraction (`ZipArchive`), `v1 -> v2 -> restore(v1) -> v3` immutable provenance, SHA-256 verification, and optimistic concurrency conflict rejection verified: **PASS**.
- **Backup & Disaster Recovery**: `mysqldump` + storage directory backup, full DB drop + storage wipe, and restoration verified over live Apache HTTPS: **PASS**.

---

## 5. Remaining Limitations & Next Steps

1. Run PHP 7.1 and 7.2 Docker verification in CI/Docker host (see [`PHP_COMPATIBILITY_REPORT.md`](../../PHP_COMPATIBILITY_REPORT.md)).
2. Enable `extension=zip` in production/host `php.ini`.
3. Provision target Linux/Apache production or staging server using artifacts in `deploy/` (see [`DEPLOYMENT_REPORT.md`](../../DEPLOYMENT_REPORT.md)).
