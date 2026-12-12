# Testing

## Suites

| Suite | File | What it covers | Runs on |
|---|---|---|---|
| Standalone unit + SQLite | `tests/run_tests.php` | Helpers, sessions, CSRF, router, models, versioning service, Trash, checkpoints, invitations, login throttling, logging, upload limits, edit conflicts / text merge, line endings and UTF-8 on merge, duplicate resolves, ZIP limits, folder paging, the search limit and the error page (43 cases) | PHP 7.1+ with `pdo_sqlite`; no Composer needed |
| PHPUnit | `tests/Unit`, `tests/Feature` | Same areas in PHPUnit form (39 tests) | PHP 7.3+, `composer install` |
| Feature E2E | `tests/e2e_features_test.php` | Real HTTP: headers, throttle bypass, multi-file/folder upload (form + AJAX), JSON errors, identical-content skip, notes, safe replace, download names, invitation for unregistered users (including the page's accept form), Trash, checkpoints, activity, storage, edit conflicts (conflict page, merge, JSON 409), authorization matrix for every new route, `/health` and maintenance 503 (without starting a session), search cut-off notice, CSRF 419, AJAX 429, folder paging, two sessions resolving one conflict in parallel (25 checks) | Test server + MySQL/MariaDB |
| Original E2E | `tests/e2e_http_test.php` | Auth, projects, files, versioning, collaboration, RBAC, security probes, purge (17 checks) | Test server + MySQL/MariaDB |
| P0 regression | `tests/e2e_p0_regression.php` | Oversized POST message, effective limit, missing folders, **parallel** same-name uploads/folders, orphan payloads, logging (11 checks) | Test server (multi-threaded for real concurrency) + MySQL/MariaDB |
| Apache/TLS/backup | `tests/apache_https_verify.php` | Apache + HTTPS + backup/restore drill | Needs a configured Apache/TLS instance (see script header) |

## Running the fast suites

```bash
php tests/run_tests.php
vendor/bin/phpunit
```

On PHP 7.1/7.2, use only `php tests/run_tests.php` (PHPUnit 9 requires PHP 7.3+).

## Running the live suites

The live suites **truncate tables**. Always use a disposable database.

```bash
# 1. Disposable database
DB_NAME=pw_test php database/migrate.php

# 2. Test server (VC_TEST_MODE makes tests/http_router.php override DB and storage settings)
export VC_TEST_MODE=1 VC_TEST_APP_URL=http://127.0.0.1:8899
export VC_TEST_DB_HOST=127.0.0.1 VC_TEST_DB_PORT=3306 VC_TEST_DB_NAME=pw_test VC_TEST_DB_USER=root VC_TEST_DB_PASS=...
export VC_TEST_STORAGE_PATH=/tmp/vc_storage LOG_PATH=/tmp/vc_logs/app.log VC_TEST_LOG_PATH=/tmp/vc_logs/app.log
PHP_CLI_SERVER_WORKERS=8 php -d extension=zip -d upload_max_filesize=4M -d post_max_size=6M \
    -S 127.0.0.1:8899 -t public tests/http_router.php &

# 3. Suites (same environment variables)
php tests/e2e_features_test.php
php tests/e2e_http_test.php
php tests/e2e_p0_regression.php
```

Notes:

- `PHP_CLI_SERVER_WORKERS` (PHP 7.4+, Linux/macOS) lets the built-in server handle requests in parallel. On Windows the built-in server is single-threaded, so the parallel-upload test passes trivially there; use Apache (threaded) to exercise the race for real.
- The P0 script expects `upload_max_filesize=4M` and `post_max_size=6M` on the server (it checks the effective limit and sends a 7 MB body).
- ZIP tests need `ext-zip` in the **server's** PHP and in the PHP running `e2e_http_test.php` (XAMPP ships with it disabled in `php.ini`; use `php -d extension=zip`).
- The maintenance check creates and removes `storage/maintenance.flag` in the checkout the server runs from (override with `VC_TEST_MAINTENANCE_FILE`). Do not run the live suites against a server whose flag you need.

## Continuous integration

`.github/workflows/ci.yml`:

| Job | Matrix | Steps |
|---|---|---|
| `legacy-php` | PHP 7.1, 7.2 | lint, `run_tests.php` |
| `modern-php` | PHP 8.2, 8.3 | `composer install`, lint, `run_tests.php`, PHPUnit, release-ZIP secret check |
| `integration` | MySQL 5.7, MariaDB 10.6 | migrations (twice), 8-worker test server, all three live suites, logs uploaded on failure |

## Adding tests

- Every new route needs an authorization check in `tests/e2e_features_test.php` (outsider, viewer, editor as applicable).
- Data-changing features need a model/service test in `tests/run_tests.php` **and** a PHPUnit test.
- When adding a migration, update `tests/TestDatabase.php` (SQLite mirror).
- Do not delete or weaken a failing test to make CI pass; fix the cause or document why the behavior changed.
