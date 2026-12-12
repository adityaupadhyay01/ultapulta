# PHP 7.1 / 7.2 Historical Compatibility Report

**Target Historical Runtimes:** PHP 7.1, PHP 7.2 (2017–2018 constraint)  
**Host Execution Runtime:** PHP `8.2.12`  
**Live PHP 7.1 / 7.2 Execution Status:** **BLOCKED** (Docker and PHP 7.1/7.2 binaries are not installed on the host)  
**Static Compatibility & Token Analysis Status:** **PASS**

---

## 1. Compatibility Assessment Matrix

| Check | Status | Details |
|---|---|---|
| Static Token & AST Scan (`app/`, `public/`, `config/`, `bin/`, `database/`, `templates/`, `tests/`) | **PASS** | 0 occurrences of PHP 7.3+ (`array_key_first`, `array_key_last`, `is_countable`, trailing commas in calls), PHP 7.4+ (`fn()`, `??=`, typed properties), or PHP 8.0+ (`str_contains`, `str_starts_with`, `match`, `?->`, named args, union types) constructs. |
| Session `SameSite` Compatibility ([`Session.php`](../../app/Core/Session.php)) | **PASS (Static)** | Uses `if (PHP_VERSION_ID >= 70300)` array syntax on PHP 7.3+/8.x, and falls back to `session_set_cookie_params($lifetime, '/; samesite=Lax', '', $secure, true)` for PHP 7.1/7.2. |
| `: void` Return Types in Tests ([`CSRFTest.php`](../../tests/Unit/CSRFTest.php), [`PlatformIntegrationTest.php`](../../tests/Feature/PlatformIntegrationTest.php)) | **PASS (Static)** | `: void` return type declarations were introduced in PHP 7.1 and are valid on PHP 7.1, 7.2, and 8.2. |
| `vlucas/phpdotenv` (`v2.6.9`) | **PASS (Static)** | Supports `php >=5.4`; compatible with PHP 7.1, 7.2, and 8.2. |
| `phpunit/phpunit` | **CONDITIONAL** | [`composer.json`](../../composer.json) uses `"^7.5 || ^9.6"`. Note that `composer.lock` generated on PHP 8.2 locks `phpunit/phpunit 9.6.38` (which requires `php >=7.3`). On PHP 7.1/7.2, `composer update phpunit/phpunit --with-all-dependencies` (or running `php tests/run_tests.php`) is required. |
| Required Extensions (`pdo`, `pdo_mysql`, `mbstring`, `json`, `zip`, `fileinfo`, `openssl`) | **PASS (Static)** | Standard extensions available in PHP 7.1 and 7.2; `ext-zip` must be enabled in `php.ini`. |
| Live PHP 7.1 / 7.2 Test Execution | **BLOCKED** | Docker Engine and PHP 7.1 / 7.2 binaries unavailable on this Windows host. |

---

## 2. Security Notice on Historical Runtimes

> [!WARNING]
> **PHP 7.1 (EOL Dec 2019) and PHP 7.2 (EOL Nov 2020) are end-of-life.** They must **never** be exposed to public internet traffic. Use them strictly inside isolated local/CI containers for historical verification, and deploy production workloads on a currently supported PHP runtime (e.g., PHP 8.2 or 8.3).

---

## 3. Reproducible Verification Commands (Docker)

Run these commands on any machine with Docker installed to execute the live PHP 7.1 and 7.2 verification suites without modifying the host PHP installation:

```bash
# 1. Verify syntax lint and standalone test suite on PHP 7.1
docker run --rm -v "$(pwd):/app" -w /app php:7.1-cli bash -c "
  apt-get update && apt-get install -y libzip-dev && docker-php-ext-install pdo_mysql zip &&
  find app public config bin database templates tests -name '*.php' -exec php -l {} + &&
  php tests/run_tests.php
"

# 2. Verify syntax lint and standalone test suite on PHP 7.2
docker run --rm -v "$(pwd):/app" -w /app php:7.2-cli bash -c "
  apt-get update && apt-get install -y libzip-dev && docker-php-ext-install pdo_mysql zip &&
  find app public config bin database templates tests -name '*.php' -exec php -l {} + &&
  php tests/run_tests.php
"
```
