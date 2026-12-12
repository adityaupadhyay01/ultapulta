# Security

This document describes what the application protects against, how, and what is not covered. It reflects the code in this repository; it is not a certification.

## Assets and actors

- **Assets:** uploaded files and their history, project membership, accounts.
- **Actors:** anonymous visitors, registered users who are not members (outsiders), viewers, editors, owners, and anyone who obtains an invitation link.

## Controls

### Authentication and sessions
- Passwords hashed with `password_hash()` (bcrypt); unknown emails still run a dummy `password_verify()` so timing does not reveal registered addresses.
- Session ID regenerated on login; idle timeout (`SESSION_LIFETIME`); cookies `HttpOnly`, `SameSite=Lax`, `Secure` under HTTPS (`SESSION_SECURE=true` in production).
- **Login throttling** (`App\Middleware\RateLimiter`): failed attempts are counted per account (hashed email, any IP; default 5 per 15 min) and per IP (any account; default 20 per 15 min). Only failures are counted. A successful login clears only that account's counter, so signing into another account cannot reset the limit.
- Registration and invitations are rate-limited per IP.

### Request integrity
- CSRF token on every POST (`CSRF::validateOrFail()`), compared with `hash_equals`. A failure answers **419 Page Expired** (JSON for AJAX), so it cannot be mistaken for a permission error (403).
- Rate limits (sign-in, registration, invitations): AJAX callers get **429** with `Retry-After`; normal form posts go back to the form with the message.
- ZIP exports (folders and checkpoints) are refused above `MAX_ZIP_BYTES` / `MAX_ZIP_FILES` before any archive is built.
- All SQL uses prepared statements; identifiers in queries are constants.
- All template output goes through `e()` (`htmlspecialchars`, UTF-8). The activity feed escapes every metadata value.
- **Content-Security-Policy** on every dynamic response: scripts only from this origin and the three CDNs (all with SRI); no inline scripts; `object-src 'none'`, `frame-ancestors 'self'`, `form-action 'self'`.
- Redirect targets are validated as local paths (`safeRedirectPath`).

### Authorization
- `Access::requireProject()` on every project route: login → project exists → membership → minimum role. Role is re-read on each request.
- Resource ids are always scoped: files by project, versions by file, members/invitations/checkpoints by project.
- Live tests check every new route for outsiders (403), viewers (403 on editor/owner routes) and editors (403 on owner routes).

### Files
- Size limit, extension allowlist, dangerous-extension and dangerous-name blocklists (`.htaccess`, `.user.ini`, `web.config`, `phtml`, `phar`, `exe`, …).
- Content sniffing with `finfo`: executables rejected; PHP code rejected under any other extension or none; images and PDFs must match their extension.
- Stored outside the web root under random 128-bit names; `storage/.htaccess` denies access if misconfigured.
- Every read checks the resolved path is inside `STORAGE_PATH`.
- Downloads are attachments with `X-Content-Type-Options: nosniff` and `Content-Security-Policy: sandbox`.
- ZIP exports sanitize every entry name (no `..`, no absolute paths). The application never extracts archives.
- SHA-256 stored per version and verified after every write and before every restore.

### Edit conflicts
- A conflict and its pending upload are visible only to the user whose upload conflicted, and only while they are an editor or owner (others get 404; viewers and outsiders 403).
- Combined text is checked for leftover conflict markers and the upload size limit; every outcome is a new version, never an overwrite.
- Pending uploads are deleted with their file when it is purged.

### Invitations
- 256-bit random tokens; only the SHA-256 hash is stored; shown to the owner once.
- Single use (locked transaction), expiring, revocable, re-issuable (re-issuing invalidates the old link).
- **Bound to the invited email**: accepting requires a signed-in account with exactly that address *and* the token.
- Because there is no email verification, possession of the token is the proof of control over the address. The invitation page is therefore reachable without signing in, but nothing can be accepted without both factors.
- Raw tokens are redacted from application logs.

### Deployment hardening
- `public/.htaccess` denies dotfiles and backup/config fragments (`.bak`, `.sql`, `.ini`, `.log`, …), disables directory listings, and contains no `php_flag` (works with PHP-FPM).
- `bin/build-release.php` builds a release ZIP from an allowlist and refuses to include `.env`, payloads, logs or dumps; `.gitignore` and `.gitattributes` keep them out of Git and `git archive`.
- `deploy/` contains an HTTPS vhost (HSTS), restricted DB user, PHP production settings, logrotate and backup scripts.

### Proxies and backups
- `X-Forwarded-For` and `X-Forwarded-Proto` are only believed when the request comes from an address in `TRUSTED_PROXIES`.
- `deploy/backup.sh` reads only the `DB_*`/`STORAGE_PATH` keys from `.env` (it never executes the file) and passes the database password through a temporary mode-600 option file, never on the command line.
- HTML responses are deliberately not compressed (CSRF token next to reflected search text = BREACH precondition); only CSS/JS are.

### Logging
- JSON-lines log of exceptions, PHP warnings/fatals, and security events (`security.login_failed`, `security.login_rate_limited`, `security.csrf_failed`, `security.access_denied`, `upload.post_too_large`, …), each with a request id.
- Never logged: passwords, request bodies, CSRF tokens, raw invitation tokens, stack-frame arguments.

## Known gaps (accepted for now)

| Gap | Impact | Mitigation / plan |
|---|---|---|
| No email verification or password reset | A user who forgets their password needs an administrator; squatting an email before its owner registers is possible | Roadmap: optional SMTP |
| No storage quota or upload rate limit | A registered user can fill the disk | Use invite-only deployments; roadmap: quotas |
| No absolute session lifetime / "sign out everywhere" | A stolen cookie works until idle timeout | Short `SESSION_LIFETIME`; HTTPS only |
| Registration message reveals whether an email exists | Account enumeration | Rate-limited; accepted trade-off |
| Failed sign-in log lines contain the submitted email | Personal data in the application log | Rotate and restrict the log (`deploy/logrotate.conf`, mode 640) |
| Uploaded content is not virus-scanned | A collaborator could share malware | Files are never executed by the server; consider ClamAV for public use |
| Audit log keeps IP addresses indefinitely | Privacy | Roadmap: retention for audit IPs |

## Reporting

This is a personal project. Please report security issues privately to the repository owner rather than in a public issue.
