# Implementation Report — 1.0.0-dev

**Date:** 2026-11-14
**Scope:** Phases 1–8 of the upgrade brief, building on the 0.9 P0 fixes (see `CHANGELOG.md`).
**Constraint honoured:** no technology change — PHP (7.1-compatible code), MySQL/MariaDB, HTML/CSS, jQuery 3.3.1, Bootstrap 4.1.3, Apache 2.4, Composer. No new Composer dependencies.

## Verification environment

| Component | Version |
|---|---|
| PHP (CLI, Apache module) | 8.2.12 (XAMPP, Windows) |
| Web servers | Apache 2.4.58 (threaded mpm_winnt, `DocumentRoot` = project `public/`), PHP built-in server |
| Database | MariaDB 10.4.32 (disposable instance, port 3317) |
| Browser | Chrome (headless, for screenshots) and the in-app browser (JavaScript checks) |

## Final results (last run, after all changes)

| Check | Result |
|---|---|
| `php -l` on all project PHP files | **69 files, 0 errors** |
| PHP 7.3+ syntax/function scan (token-based; validated against a probe file) | **0 findings** |
| `tests/run_tests.php` | **34 passed, 0 failed** |
| PHPUnit 9.6 | **28 tests, 93 assertions, OK** |
| `database/migrate.php` fresh install / upgrade 002→005 / re-run | **pass / pass / no-op** |
| `tests/e2e_features_test.php` on Apache + MariaDB | **17/17** |
| `tests/e2e_http_test.php` (original suite) on Apache + MariaDB | **17/17** |
| `tests/e2e_p0_regression.php` on threaded Apache (8 truly parallel uploads) | **11/11** |
| Application log after the runs | **0 error/critical entries** |

## Status by item

Legend — **Tested**: implemented and verified by an executed test or check. **Partly tested**: implemented, some aspects not exercised. **Not implemented**. **Blocked**: could not be done in this environment.

### Phase 1 — Hygiene and security

| Item | Status | Evidence |
|---|---|---|
| Remove personal machine paths from tests | Tested | `e2e_http_test.php`, `apache_https_verify.php` now use env vars / temp dir; repo grep for user/AI-tool paths is clean |
| Portable temp-dir configuration | Tested | Suites ran with default and overridden paths |
| `.env` excluded from Git and release ZIPs | Tested | `.gitignore`, `.gitattributes export-ignore`, `bin/build-release.php` refused a planted `config/.env.local` and builds without `.env` |
| `.env.example` placeholders | Tested | Reviewed; new settings added with safe defaults |
| `.phpunit.result.cache`, `vendor/` ignored | Tested | `.gitignore`; PHPUnit no longer writes the cache (`cacheResult="false"`); stale cache deleted |
| Reports consolidated into `docs/` | Done | `docs/reports/` + index; `file:///d:/…` links rewritten |
| Login rate-limit bypass | Tested | Unit + live test: logging into another account no longer resets the victim's counter; per-account + per-IP failure limits |
| `.htaccess` fixed and protected dirs verified | Tested | Apache: `/login` 200 (no `php_flag` 500), `/.htaccess` 403, `/.env` 403, `.bak`/`.sql` 403, `storage/` and project root unreachable, no directory listing, headers present once |
| UTC timestamps | Tested | Bootstrap, PDO session, CLI scripts, display conversion; all suites pass with UTC |
| Download name after rename | Tested | Live test: `renamed.txt`, historical `renamed-v1.txt` |
| Review earlier security fixes for regressions | Tested | Original 17-check E2E (CSRF, RBAC, IDOR, traversal, disguised PHP, purge) passes |

### Phase 2 — Upload experience

| Item | Status | Evidence |
|---|---|---|
| Validation (client + server) | Tested | Browser: 5 MB file flagged against 4 MB limit before upload; server rejects as before |
| Visible progress | Tested | Browser: progress bar reached 100% during a real upload |
| Double-submit prevention | Tested | Browser: two submits → 1 request; server: identical content → no version |
| Clear success / error states | Tested | Per-file results; errors no longer auto-dismiss |
| Required file input handling | Tested | Input is focusable (not `display:none`); no `required` trap |
| Failed upload handling | Partly tested | JSON 401/403/413/422 paths tested over HTTP; a real network drop mid-upload was not simulated |
| Safe replacement | Tested | Stale `expected_version_id` and type change refused |
| Oversize feedback | Tested | Client-side flag; server message for bodies over `post_max_size` |

### Phase 3 — Invitations

| Item | Status | Evidence |
|---|---|---|
| Invite unregistered emails | Tested | Live test end-to-end |
| Invitation preserved through registration | Tested | Register redirects back to `/invitations/<token>`; email pre-filled |
| Linked to the right account / email ownership | Tested | Other signed-in account cannot accept; token + matching email required |
| Token hashing, expiry, revocation, single use | Tested | Unit + live tests; regenerate invalidates the old link |
| **Bug found and fixed**: accept/decline buttons posted the stored hash | Tested | Live test follows the page's real form action |

### Phase 4 — Files and projects

| Item | Status | Evidence |
|---|---|---|
| Multiple file upload | Tested | Form POST (no JS) and AJAX |
| Folder upload with nested paths | Tested | AJAX with `paths[]`; folders created; `.htaccess` in a folder refused |
| File / folder deletion → Trash | Tested | Unit + live |
| Trash restore (incl. conflicts, missing parent) | Tested | Unit tests for "(restored)" names and "restore the folder first"; live restore keeps file id and version |
| Permanent deletion only when explicitly requested | Tested | Owner only, explicit `confirm=delete`; editor 403; unconfirmed request does nothing; payloads removed |
| Storage indicators | Tested | Settings breakdown (current / older versions / Trash) |
| Activity visibility | Tested | Readable sentences, notes, filters, paging; escaping unit-tested |

### Phase 5 — Differentiation

| Item | Status | Evidence |
|---|---|---|
| Version notes | Tested | Stored per version, normalized, shown in history, preview and activity |
| Checkpoints: create, browse, inspect, download | Tested | Unit + live; viewer can inspect and download ZIP |
| Checkpoint restore (safe) | Tested | New versions only, Trash recovery, move-back, optional trashing of added files, automatic safety checkpoint; mutation check confirmed the test detects a broken restore |
| No branches/merges/commits | Respected | — |

### Phase 6 — Tests and CI

| Item | Status | Evidence |
|---|---|---|
| Existing tests preserved | Tested | All original tests still run and pass; none removed or weakened |
| Regression tests for new features | Tested | 9 new runner cases, 6 PHPUnit tests, 17 live checks |
| Authorization for every new operation | Tested | Live matrix: outsider/viewer/editor on 12 routes |
| GitHub Actions workflow | **Partly tested** | Written (`.github/workflows/ci.yml`); **not executed** — needs the repository on GitHub. YAML not machine-validated (PyYAML not installed) |
| PHP 7.1/7.2 live execution | **Blocked** | No PHP 7.x runtime or Docker locally; covered by the CI `legacy-php` job and a token-level static scan (0 findings) |
| MySQL 5.7 | **Blocked locally** | Tested on MariaDB 10.4 only; CI job targets MySQL 5.7 and MariaDB 10.6 |

### Phase 7 — Documentation

| Item | Status |
|---|---|
| README rewritten (14 requested sections, honest framing) | Done |
| `docs/ARCHITECTURE.md`, `DATABASE.md`, `SECURITY.md`, `TESTING.md`, `DEPLOYMENT.md`, `ROADMAP.md` | Done |
| Screenshots (9, demo data) | Done — `docs/screenshots/` |
| Footer "© 2018" removed (implied history that did not exist) | Done |

### Phase 8 — Code quality

- Version creation centralised in `App\Services\FileVersioning` (removed three near-duplicate implementations in `FileController`).
- Authorization centralised in `App\Core\Access` (used by File, Trash, Checkpoint and Collaborator controllers).
- Project navigation duplicated in six templates replaced by one partial.
- Storage and download handling moved to `Storage` / `FileDelivery`.
- Transactions: every multi-step write is transactional; payloads are discarded on rollback; permanent deletions remove payloads only after commit.
- `ProjectController` keeps its inline checks (different semantics for restoring deleted projects); not refactored without need.

## Behaviour changes to be aware of

1. Timestamps are UTC from now on; older local-time rows display shifted by the server offset.
2. Replacing a file with a different type is refused (upload it as a new file instead).
3. Deleting moves to Trash; space is reclaimed only by "Delete permanently" (or `TRASH_RETENTION_DAYS`).
4. The IP login limit is no longer cleared by a successful login; it decays after the window (default 15 min, 20 failures).
5. Viewers no longer see collaborators' email addresses.

## Not implemented (documented in `docs/ROADMAP.md` / `docs/SECURITY.md`)

- Email delivery, email verification, password reset, account settings.
- Storage quotas and upload rate limiting.
- Moving files between folders, bulk actions, text diffs.
- Resumable uploads; folder **drag-and-drop** (folders are selected with the "Choose a folder…" button; dropping files works).
- Health-check endpoint, monitoring, off-site backup automation.
- A `LICENSE` file (composer.json declares MIT; the file was not created without your decision).

## Environment notes

- XAMPP's `php.ini` has `extension=zip` disabled; ZIP features need it enabled for the web server's PHP (the app shows a clear message when it is missing).
- On Windows the PHP built-in server is single-threaded; the parallel-upload test is only meaningful on Apache or on Linux with `PHP_CLI_SERVER_WORKERS`.
- All testing used disposable databases and directories in a scratch area; the project's own `.env`, database and storage were not touched. Nothing was committed or pushed.

## Remaining issues and limitations

| Issue | Severity | Next step |
|---|---|---|
| CI never executed | Medium | Push to GitHub and check the Actions run |
| No live PHP 7.1/7.2 or MySQL 5.7 run | Low–Medium | Covered by CI once pushed |
| No quotas on open registration | Medium (for public use) | Implement quotas before any public deployment |
| No password recovery | Medium | SMTP + reset flow (roadmap) |
| Interrupted-upload behaviour only partly tested | Low | Manual test with network throttling |
| Not deployed; no real users | — | Staging deployment per `docs/DEPLOYMENT.md` |

## Addendum — Edit conflict page (2026-11-14)

| Item | Status | Evidence |
|---|---|---|
| Stale replace keeps the upload and opens a conflict page (form 302, AJAX 409) | Tested | Live HTTP + unit tests |
| Line diff and automatic three-way merge for text files | Tested | 8 merge cases incl. identical changes, insertions at the same spot, empty base; 3000-line fallback in 1.4 MB |
| Keep theirs / save mine / keep both / combine | Tested | Unit tests for all four; browser test of combine (markers refused, then saved as v4) |
| "Another version arrived while deciding" protection | Tested | Unit test: nothing saved, conflict re-pointed |
| Access: only the uploader (editor/owner) | Tested | Live: other editor 404, viewer 403, outsider 403 |
| No orphan payloads (pending uploads purged with their file) | Tested | Unit tests count disk payloads vs versions + open conflicts |
| Plain blue/white UI applied to the new page | Checked in browser | No console errors |

Final runs after this change: lint 0 errors (74 files), PHP 7.3+ scan 0 findings, `run_tests.php` 37/37, PHPUnit 31/31, live suites on MariaDB 20 + 17 + 11, application log 0 errors. Not run: CI, PHP 7.1/7.2, MySQL 5.7, Apache for this change (the built-in PHP server was used).
