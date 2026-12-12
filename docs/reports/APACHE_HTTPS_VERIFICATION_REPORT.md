# Apache 2.4 & HTTPS/TLS Verification Report

**Test Date:** 2026-11-11  
**Web Server:** Apache/2.4.58 (Win64) OpenSSL/3.1.3 `mod_php` PHP/8.2.12  
**Database:** Isolated MariaDB `10.4.32` (`127.0.0.1:3307`)  
**HTTP VirtualHost:** `http://127.0.0.1:8880`  
**HTTPS VirtualHost:** `https://127.0.0.1:8443` (RSA-2048 self-signed certificate with SAN `127.0.0.1, localhost`)

---

## 1. Apache 2.4 Verification Results

| Check | Status | Observed Result |
|---|---|---|
| Apache config syntax (`httpd.exe -t`) | **PASS** | `Syntax OK` |
| Apache startup & `mod_php` execution (`GET /login`) | **PASS** | `200 OK`, Sign In page rendered |
| `DocumentRoot` mapped to `public/` + `mod_rewrite` (`public/.htaccess`) | **PASS** | Clean URL routes (`/projects`, `/files`, `/collaborators`, `/activity`) resolve cleanly |
| Static assets serving (`/assets/css/app.css`, `/assets/js/app.js`) | **PASS** | `200 OK` with expected CSS/JS contents |
| Directory listing disabled (`Options -Indexes` on `/assets/`, `/assets/css/`) | **PASS** | `403 Forbidden` (`AH01276` logged) |
| Dotfiles blocked (`/.htaccess` via `<FilesMatch "^\.">`) | **PASS** | `403 Forbidden` (`AH01630` logged) |
| `.env` inaccessible (`GET /.env`) | **PASS** | `403 Forbidden`, zero secrets leaked |
| Storage inaccessible (`GET /storage/files`) & `storage/.htaccess` (`Require all denied`, `php_flag engine off`) | **PASS** | `404` on `/storage/files`; `403 Forbidden` on `/_test_direct_storage/files/.gitkeep` |
| Security headers (`X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`) | **PASS** | Present on Apache responses |
| Unmatched route handling (`GET /nonexistent-test-page`) | **PASS** | `404 Not Found` via PHP Router |

---

## 2. HTTPS / TLS Verification Results

| Check | Status | Observed Result |
|---|---|---|
| Strict TLS validation with trusted CA (`CURLOPT_CAINFO`) | **PASS** | Handshake & request succeed (`200 OK`) |
| Strict TLS rejection without trusted CA (`CURLOPT_SSL_VERIFYPEER=true`) | **PASS** | cURL rejects untrusted/self-signed cert (`status = 0`, TLS error reported) |
| HTTP → HTTPS redirect (`GET http://127.0.0.1:8880/login`) | **PASS** | `301 Moved Permanently` → `Location: https://127.0.0.1:8443/login` |
| No auth/session cookies leaked over plain HTTP | **PASS** | `0` `Set-Cookie` headers on `http://127.0.0.1:8880` redirect |
| HSTS header (`Strict-Transport-Security`) | **PASS** | `max-age=31536000; includeSubDomains` present on HTTPS responses |
| `Set-Cookie` security attributes under HTTPS | **PASS** | `PHPSESSID=...; ...; secure; HttpOnly; SameSite=Lax` observed |
| Session ID regeneration on login/register over HTTPS | **PASS** | `PHPSESSID` changes between pre-auth and post-auth responses |
| Full E2E suite over Apache HTTPS (`tests/e2e_http_test.php`) | **PASS** | 17/17 E2E tests passed over `https://127.0.0.1:8443` |

---

## 3. Test Commands Executed

```powershell
httpd.exe -f "<scratch>/apache_test/conf/httpd.conf" -t
php -d extension=zip tests/apache_https_verify.php
php -d extension=zip tests/e2e_http_test.php   # with VC_TEST_APP_URL=https://127.0.0.1:8443
```

---

## 4. Remaining Limitations

1. Local Apache verification used a self-signed RSA-2048 certificate (`server.crt`); production must use a publicly trusted CA certificate (e.g., Let's Encrypt / Certbot).
2. Apache error log noted `php_pdo_sqlite.dll` absent in XAMPP `ext/` (unrelated to production MySQL operation).
