# Engineering Excellence Audit — Phase 1

Date: 2026-11-14. Scope: the whole application (`app/`, `templates/`, `public/`, `database/`, `deploy/`, `bin/`, `tests/`, `docs/`).
Stack is unchanged by this audit; **no application code was modified** in Phase 1.

Checkpoint before any Phase 2+ change: a full copy of the project (127 files, `vendor/` excluded) in the session scratchpad (`snapshot_pre_excellence`). The folder is not a git repository, so this copy is the only rollback point.

## How findings were verified

Every finding below is backed by one of:

- **Code**: file and line read during the audit.
- **Experiment**: something actually run against a fresh database `pw_audit` (migrations 001–006, MariaDB 10.4.32) and a PHP 8.2 built-in server.
- **Plausible**: reasoned from code but **not reproduced**. These are labelled as such.

Experiments run:

| Experiment | Result |
|---|---|
| 5000 files in one folder (seeded via SQL), `GET /projects/1/files`, median of 3 | **200, 0.505 s, 12 605 KB HTML** (~2.5 KB per row) |
| Same project: search, activity, settings, Trash, checkpoints | 0.06–0.12 s, 5–517 KB |
| `EXPLAIN` of the folder listing query | `idx_project_folder` is a candidate; full scan chosen because all rows match (correct, not a defect) |
| `TextMerge::merge3` with CRLF input on all three sides | Output contains **no CRLF** |
| Merge worst cases (8000 all-different lines; 600 interleaved edits) | 0.003 s / 0.068 s, peak 13 MB (fine) |
| 7 wrong passwords for one account | Failures 1–5 logged, then `security.login_rate_limited`; every response is **302**, never 429 |
| POST without CSRF token | **403** |
| Unknown URL | 404 (single "Khel khatam" page) |

## Findings

Severity: **High** = data loss/exposure or outage likely in normal use; **Medium** = real risk under realistic conditions; **Low** = hardening/quality.

### Data integrity and reliability

| # | Sev | Finding | Evidence | Impact | Proposed fix |
|---|---|---|---|---|---|
| D1 | Medium | **Backup window can lose payloads.** `deploy/backup.sh` dumps the DB, then tars storage separately. A file purged from Trash between the two steps is in the dump but not in the tar. | Code: `backup.sh` steps 1 and 2; Trash purge is available to owners at any time (`TrashController@purge`). | Restoring that backup gives a version row whose payload is missing → download fails. | Tar storage **first**, then dump. Payloads are write-once, so a tar taken before the dump always contains every payload the dump references; extra payloads are harmless orphans. Add a `restore-check` step (see D3). |
| D2 | Medium | **Merged text silently loses CRLF line endings.** | Experiment above; code `ConflictResolution::validateMergedText` and `TextMerge::lines` normalise to LF. | A Windows `.bat`/`.csv` merged on the conflict page changes every line ending; diffs show the whole file changed. | Detect the line ending of the current version ("theirs") and re-apply it when saving the merge. Add tests (CRLF, mixed, no trailing newline). |
| D3 | Medium | **No storage verification/reconciliation tool.** Nothing checks that every `file_versions.storage_path` exists and matches its SHA-256, or lists orphan payloads. | `bin/` has only `build-release.php`, `purge-deleted.php`. | Disk or restore damage is only found when a user downloads the file. | `bin/verify-storage.php`: read-only report (missing, size/hash mismatch, orphans), exit code ≠ 0 on problems; `--delete-orphans` only with explicit flag. |
| D4 | Low (plausible) | **Possible lock-order deadlock.** Conflict resolution locks `file_conflicts` row → `files` row; purge/upload lock `files` first. | Code: `ConflictResolution::resolve` lines 54–58 vs `File::purgeFromTrash`. Not reproduced. | MySQL would abort one transaction (deadlock 1213) → user sees the error page; no corruption. | Lock the file row first in `resolve`, then the conflict. Add a parallel test on Apache. |
| D5 | Low | Merged text is stored without the content checks uploads get (e.g. valid UTF-8). | Code: `validateMergedText` checks only emptiness, markers, size. | A merge could store invalid UTF-8 in a text file. Downloads are sandboxed, so no security impact. | Reject non-UTF-8 merged text. |

### Security

| # | Sev | Finding | Evidence | Impact | Proposed fix |
|---|---|---|---|---|---|
| S1 | Medium | **ZIP export has no size or count limit** and any viewer can trigger it. | Code: `FileDelivery` (ZipArchive, temp file) and `FileController::downloadZip` — no limit. | One request can copy the whole project to a temp file and keep a PHP worker busy; repeated requests can fill the disk. | `MAX_ZIP_BYTES` / `MAX_ZIP_FILES` settings (sensible defaults), checked before building; clear message when exceeded. |
| S2 | Low | **Backup script exposes the DB password** in the process list (`-p"${DB_PASS}"`) and executes `.env` as shell (`source`). | Code: `backup.sh` lines 24, 32. | Other local users can read the password via `ps`; a `.env` value with `$()` would execute. | Write a temporary `--defaults-extra-file` (mode 600); parse only the needed `DB_*` keys. |
| S3 | Low | `X-Forwarded-Proto: https` is trusted from any client. | Code: `Session::isHttps` line 35. | Only effect: Secure flag on the cookie for that client (it can only break the sender's own session). | Trust it only when `REMOTE_ADDR` is in `TRUSTED_PROXIES`, as `X-Forwarded-For` already is. |
| S4 | Low | Registration tells whether an email has an account. | Code: `AuthController` line 165. | Account enumeration (throttled by register rate limit). | **Product decision** (see below). |
| S5 | Low | Failed-login log lines contain the submitted email. | Experiment: `security.login_failed` context. | Personal data in logs; acceptable for security logs but should be documented. | Document in `SECURITY.md` and log retention. No code change unless you want hashing. |

Verified as **good** (no change): CSRF on every POST, `session_regenerate_id(true)` on login, CSP without inline scripts, SRI on CDN assets, downloads with `Content-Disposition: attachment` and `CSP: sandbox`, `nosniff`, per-account and per-IP throttling counting failures only, digit-only route IDs, tokens redacted in logs, password minimum 8.

### Performance

| # | Sev | Finding | Evidence | Impact | Proposed fix |
|---|---|---|---|---|---|
| P1 | Medium | **Folder listing is unbounded.** | Experiment: 5000 files → 12.6 MB, 0.5 s server time; browser has to build 5000 rows with 2–3 forms each. | Large folders become slow or unusable, especially on phones. | Page the listing (e.g. 200 items per page, folders first, `?page=`), keep search as is. Measure again. |
| P2 | Low | No response compression configured. | `deploy/apache-vhost.conf`, `.htaccess`: no `mod_deflate`. | HTML/CSS/JS sent uncompressed. | Add `mod_deflate` for text types in the vhost (deployment config only). |

### Architecture and code quality

| # | Sev | Finding | Evidence | Fix |
|---|---|---|---|---|
| A1 | Low | `ProjectController` repeats find/role/403 blocks 5 times instead of `Access::requireProject`, and those copies do not return JSON for AJAX callers. | Code: lines 103–116, 153–166, 189–202, 241–254, 277–290. | Replace with `Access::requireProject($id, 'viewer'|'owner')`; behaviour kept identical (tests already cover the matrix). |
| A2 | Low | Very large files: `FileController.php` 1077 lines, `File.php` 1020 lines. | `wc -l`. | No rewrite. Only extract when touching code for another fix. |

### UX, errors and accessibility

| # | Sev | Finding | Evidence | Fix |
|---|---|---|---|---|
| U1 | Medium | **Every error looks the same.** 403, 404, 410, 500 all show only "Khel khatam / Khel khatam hua. / Error aa gaya." with no way back. This is exactly what you asked for earlier, and it conflicts with the new brief (status-aware pages). | `templates/errors/page.php`, `View::render`. | **Product decision** (see below). |
| U2 | Low | Statuses: rate limit answers 302 + flash (not 429); CSRF failure 403 (not 419); no 503 maintenance mode. | Experiments above. | **Product decision** (see below). |
| U3 | Low | Diff line numbers `#999` on white: contrast 2.8:1 (WCAG AA needs 4.5:1). | `app.css` line 647. | Use `#666` (5.7:1), still grey. |

### Tests, deployment, documentation

| # | Sev | Finding | Evidence |
|---|---|---|---|
| T1 | Medium | CI workflow has **never run**; PHP 7.1/7.2 and MySQL 5.7 compatibility is static analysis only. | `.github/workflows/ci.yml`; no run history (not a git repo). |
| T2 | Low | Missing tests: duplicate/parallel conflict resolution, CRLF/Unicode merge, large folder listing, ZIP limits, backup ordering. | `tests/` |
| R1 | Medium | Never deployed to a real server; no health endpoint (`/login` is used), no maintenance mode, no storage verification. | `docs/DEPLOYMENT.md` says so itself. |
| R2 | Low | Docs are good and honest; they need updating for whatever Phase 2–7 change. | `docs/` |

## Initial scores (before any change)

| Area | Score | Main reason |
|---|---|---|
| Architecture | 7.5 | Clear layers and services; duplicated access code, static models, two 1000-line files. |
| Security | 8.0 | Strong basics verified; ZIP export unbounded, backup secrets handling. |
| Reliability | 7.0 | Transactions and locks are careful; backup window, no verification tool, no health/maintenance. |
| Data integrity | 8.0 | Immutable hashed versions, DB-level uniqueness, conflict page; CRLF rewrite, backup gap. |
| Performance | 6.5 | Fine at normal sizes; 12.6 MB page at 5000 files; unbounded ZIP. |
| Code quality | 7.5 | Consistent, documented; large controllers. |
| UX | 7.0 | Clear flows; error page gives no reason or way back. |
| Testing | 7.0 | 37 + 31 + 48 checks pass locally; CI never run, gaps above. |
| Documentation | 8.0 | Complete and honest. |
| Deployment readiness | 6.0 | Never deployed, CI not run, backup ordering. |

A genuine 9.5 in deployment readiness and testing **cannot be reached on this machine**: it needs CI on GitHub (you push) and at least one deployment on a real Linux server. Those stay "not verified" in the final report.

## Implementation plan (smallest safe changes, in order)

1. **Phase 2 Security**: S1 ZIP limits, S2 backup secrets, S3 proxy header, A1 `Access` in `ProjectController`. Tests for each.
2. **Phase 3 Integrity**: D1 backup order + restore check, D2 keep line endings, D3 `bin/verify-storage.php`, D4 lock order, D5 UTF-8 check. Tests incl. a parallel resolve test on Apache.
3. **Phase 4 Performance**: P1 paging with before/after measurement (same 5000-file seed), P2 compression in the vhost.
4. **Phase 5 UX**: U1/U2 as decided below, U3 contrast.
5. **Phase 6 Tests**: run all suites; add the tests listed in T2. Nothing removed or weakened.
6. **Phase 7–8 Deployment and docs**: health endpoint (`GET /health`, DB + storage check, no details), maintenance mode if chosen, docs and checklist.
7. **Phase 9**: full re-run (lint, compat scan, all suites on PHP server and Apache, migrations fresh/upgrade, browser check), final scores.

## Decisions needed from you

1. **Error pages (U1).** Your earlier instruction: only "Khel khatam / Khel khatam hua. / Error aa gaya.", nothing else. The new brief: status-aware pages. Options:
   - **A (recommended):** Keep those three lines exactly, add one small line under them per status (e.g. "Page nahi mila (404)") and a "Wapas jao" link.
   - B: Keep the page exactly as it is (only the HTTP status codes differ).
   - C: Different text per status, dropping "Khel khatam".
2. **Rate limit and CSRF statuses (U2).** Recommended: keep login rate limiting as redirect + message for normal forms (better UX), return **429** for AJAX/JSON; CSRF failure becomes **419** with a "page expired, reload" message. Alternative: leave both as they are.
3. **Maintenance mode (503).** Recommended: add a file-flag (`storage/maintenance.flag`) checked by `index.php`, returning 503 with the error page. Alternative: skip it.
4. **Registration enumeration (S4).** Recommended: keep the current message (you have no email sending, so a neutral "check your email" flow is not possible). Alternative: generic "could not create account" message.
5. **Folder paging size (P1).** Recommended 200 items per page.

---

# Phases 2–9 — what was done (2026-11-14)

Decisions taken (approved): error page option A, CSRF 419, AJAX rate limits 429 (forms keep redirect + message), 503 maintenance mode via a flag file, registration message unchanged, 200 items per page.

## Changes by finding

| # | Status | Change | Evidence |
|---|---|---|---|
| S1 | Fixed | `FileDelivery::assertZipWithinLimits` before building folder and checkpoint ZIPs; `MAX_ZIP_BYTES`/`MAX_ZIP_FILES` | Unit tests (both limits) |
| S2 | Fixed | `backup.sh` parses `.env` (a `$(...)` value is not executed), password via temporary option file | Ran against MariaDB with a hostile `.env` line: backup OK, injected command not run, dump + archive valid |
| S3 | Fixed | `Session::isHttps` trusts `X-Forwarded-Proto` only from `TRUSTED_PROXIES` | Unit test: no proxies / untrusted / trusted |
| S4 | Kept | Registration message (decision 4) | — |
| S5 | Documented | `SECURITY.md` known gaps | — |
| D1 | Fixed | Backup order: storage archive, then dump | Script run; reasoning in script header |
| D2 | Fixed | `TextMerge::lineEnding`/`withLineEnding`; merge keeps the current version's endings | New test **fails on the old code** and passes on the new |
| D3 | Added | `bin/verify-storage.php` | Demo DB: 17 refs OK, exit 0; seeded DB: 5000 missing, exit 1; after all live suites: OK |
| D4 | Fixed | Resolve locks file row, then conflict row | Two sessions resolving one conflict in parallel on threaded Apache: one version added, no 500, 0 deadlocks in the log |
| D5 | Fixed | Merged text must be UTF-8 without NUL | Unit test |
| P1 | Fixed | Paging (`FILES_PER_PAGE`, `File::countInFolder`, `findInProject($limit, $offset)`) | 5000-file folder: **12 605 KB / 0.505 s → 516 KB / 0.12 s** (median of 3, PHP built-in server); live test 205 items over 2 pages |
| P2 | Fixed | `mod_deflate` for CSS/JS only | Apache: `app.css` served with `Content-Encoding: gzip`; HTML not compressed |
| A1 | Fixed | `ProjectController` uses `Access::requireProject` | HTTP suite authorization checks |
| U1 | Fixed | Status line + "Wapas jao" under the unchanged three lines | Unit tests for 6 statuses; browser check of a 404 |
| U2 | Fixed | 419 / AJAX 429 + `Retry-After` / 503 + `Retry-After` / `GET /health` | Live checks on PHP server and Apache |
| U3 | Fixed | `.diff-num` `#999` → `#666` (5.7:1) | CSS |
| New | Fixed | **Apache turned a bare 419 into 500** (found while testing): `setHttpStatus()` sends `HTTP/1.1 419 Page Expired` | Probe on Apache: bare code → 500, full status line → 419 |
| New | Fixed | **A test was passing for the wrong reason**: the outsider update/delete check got 403 from a stale CSRF token, not from authorization. It now fetches a fresh token first and still gets 403 | `e2e_http_test.php` |

## Tests executed (final run)

| Suite | PHP built-in server | Apache 2.4 (threaded, mod_php 8.2) |
|---|---|---|
| Lint, all PHP files | 76 files, 0 errors | — |
| PHP 7.3+ syntax scan (static) | 76 files, 0 findings | — |
| `tests/run_tests.php` | 42 passed, 0 failed, 0 skipped | — |
| PHPUnit | 38 tests, 141 assertions, OK | — |
| `e2e_features_test.php` | 25 / 25 | 25 / 25 |
| `e2e_http_test.php` | 17 / 17 | 17 / 17 |
| `e2e_p0_regression.php` | 11 / 11 | 11 / 11 (8 parallel same-name uploads → 1 version) |
| Migrations | fresh install of two new DBs | — |
| `bin/verify-storage.php` after suites | OK | — |
| Release ZIP | 112 entries; no `.env`, payloads, logs or maintenance flag; new `bin/` tools included | — |

Not executable here: the GitHub Actions workflow (needs a push), PHP 7.1/7.2 at runtime, MySQL 5.7/8.0, Linux deployment, real TLS, load testing with many concurrent users.

## Final scores

| Area | Before | After | Why not higher |
|---|---|---|---|
| Architecture | 7.5 | 8.0 | Static models; `FileController` (≈1100 lines) and `File` (≈1050 lines) remain large |
| Security | 8.0 | 8.5 | No storage quotas, no password reset/email verification, no "sign out everywhere" |
| Reliability | 7.0 | 8.5 | Never run on a real server; single-server design (local sessions and storage) |
| Data integrity | 8.0 | 9.0 | Restore drill only local; no scheduled `verify-storage` yet |
| Performance | 6.5 | 8.0 | Measured on one machine only; no multi-user load test; each row still ≈2.5 KB of HTML |
| Code quality | 7.5 | 7.5 | Large files unchanged (deliberately, smallest-safe-change rule) |
| UX | 7.0 | 7.5 | Error page is minimal by your choice; no accessibility audit with a screen reader |
| Testing | 7.0 | 8.0 | CI never run; PHP 7.1/7.2 and MySQL 5.7 only checked statically |
| Documentation | 8.0 | 8.5 | — |
| Deployment readiness | 6.0 | 7.0 | Never deployed; CI never run |

**9.5 was not reached and is not claimed.** The remaining gap is mostly things that need an environment this machine does not have: a CI run, a Linux deployment with TLS, and runtime tests on old PHP/MySQL.

## Remaining known issues

1. CI workflow never executed (you push; then check the Actions tab).
2. No storage quotas or upload rate limit: invite-only deployments only.
3. No password reset / email delivery.
4. Single-server design: sessions and storage are local files.
5. `FileController.php` and `File.php` are large; split only when touching them for another reason.
6. Registration reveals whether an email exists (accepted, rate-limited).

## Release checklist

- [ ] Push and confirm the GitHub Actions run is green on every matrix entry (PHP 7.1/7.2/8.2/8.3, MySQL 5.7, MariaDB 10.6).
- [ ] On the server: PHP 8.2+, `pdo_mysql`, `mbstring`, `fileinfo`, `zip`; `deploy/php-production.ini` installed.
- [ ] `.env` from `deploy/.env.production.example`, mode 600; `APP_DEBUG=false`; `SESSION_SECURE=true`; `TRUSTED_PROXIES` set only if behind a proxy.
- [ ] `php bin/maintenance.php on` → backup → deploy → `php database/migrate.php` → `php bin/maintenance.php off`.
- [ ] `curl -f https://<host>/health` returns `{"status":"ok"}`; add it to the uptime monitor.
- [ ] Cron: `deploy/backup.sh` (02:00), `bin/purge-deleted.php` (03:00), `bin/verify-storage.php --quick` (weekly, alert on exit code 1).
- [ ] Do one restore drill on the server: restore dump + archive into a scratch DB/path, run `bin/verify-storage.php`.
- [ ] `a2enmod rewrite ssl headers deflate`; `apache2ctl configtest`.

## Follow-up fixes (after the full test run)

| Bug | Fix | Evidence |
|---|---|---|
| Search stopped at 200 results without saying so (5000-file test: 1000 matches, 200 shown, header "200 items") | Search asks for 201 rows; above 200 the page shows "First 200 items" and a notice | Live check: 204 matches → 200 rows + notice; 4 matches → no notice |
| `/health` and maintenance responses started a session (cookie + session file per monitor poll) | `Session::start` moved from the constructor to `run()`, after the maintenance and health checks | Live checks on PHP server and Apache: no `Set-Cookie` on `/health` or in maintenance; `/login` still sets it |

After these fixes: lint 0 errors; `run_tests.php` 43/43; PHPUnit 39/39; live suites 25/25, 17/17, 11/11 on both the PHP built-in server and Apache; `verify-storage` OK.
