# Rebranding: Project Workspace → ULTAPULTA (2026-11-14)

This was a rebrand, not a redesign. No routes, tables, migrations, namespaces, environment keys or features changed.

## 1. Audit: where the old name was

| Kind | Where | Decision |
|---|---|---|
| User-facing | `templates/layouts/main.php` (navbar brand, default `<title>`, footer) | **Changed** |
| User-facing | `config/app.php` `name` default; `APP_NAME` in `.env.example`, `deploy/.env.production.example` and the local `.env` | **Changed** (display value only) |
| User-facing | Error page tab title (`templates/errors/page.php`) | **Changed** (tab title + favicon only; the page text stays as previously chosen) |
| User-facing | `docs/screenshots/*.png`, `demo-video/` | **Recaptured** |
| Docs | `README.md`, `docs/ARCHITECTURE.md`, `docs/DEPLOYMENT.md`, `CHANGELOG.md` | **Changed** |
| Comments | `app.css`, `app.js`, `public/.htaccess`, `deploy/php-production.ini`, `deploy/logrotate.conf`, `deploy/.env.production.example` header | **Changed** |
| Test labels | `tests/run_tests.php` banner, `tests/TestDatabase.php` config name | **Changed** (labels only, no assertions) |
| Technical id | `DB_NAME` default `project_workspace` (config, migrate, bin scripts, tests, CI) | **Kept**: renaming would point existing installs at a new, empty database |
| Technical id | `/var/www/project-workspace`, `/var/lib/project-workspace` (vhost, backup, logrotate, cron, docs) | **Kept**: existing servers, cron jobs and backups use these paths |
| Technical id | Release ZIP folder `project-workspace/`, `build/project-workspace-*.zip` | **Kept**: deploy instructions extract to that path |
| Technical id | Composer package `gfaad/project-workspace`, logger prefix `[project-workspace]` | **Kept**: package identity / log filters |
| Technical id | `VC_TEST_*` environment keys, folder name `VC` | **Kept**: CI and test instructions use them |
| Historical | `docs/reports/*` (earlier audits and reports) | **Kept**: records of what was true at the time |
| Not present | Logo, favicon, manifest, theme colour, email templates | Favicon, icons, theme colour and meta description **added**. There are no email templates (the app sends no email). |

## 2. Brand assets

- Mark: one continuous white stroke forming a "U" and then an upside-down "U" (ulta-pulta), on the existing blue `#1f5fa8`. Only the existing blue and white are used, matching the plain UI.
- `public/favicon.ico` (16/32/48 px, generated with PHP GD from the same geometry), `public/assets/img/favicon.svg`, `apple-touch-icon.png` (180), `icon-512.png`.
- Navbar wordmark: inline SVG mark + "ULTAPULTA" text in CSS (no web font, no new dependency).
- README wordmark: `docs/brand/ultapulta-wordmark.svg`.
- Page titles: `<page> · ULTAPULTA`. Footer: "ULTAPULTA · Your files. Your versions. Your kind of chaos."

## 3. Corrections made while rewriting the README

- It said the code was "tested in CI on 7.1 and 7.2" and that "GitHub Actions runs all of them". CI has never run; both now say it is configured and has not run yet.
- It now states plainly that ULTAPULTA is not a Git replacement and that its merge is a line-based three-way merge, not Git-compatible merging.

## 4. Regression results (after the rebrand)

| Check | Result |
|---|---|
| PHP lint | 76 files, 0 errors |
| PHP 7.3+ syntax scan | 0 findings |
| `tests/run_tests.php` | 43 passed, 0 failed, 0 skipped |
| PHPUnit | 39 tests, 143 assertions, OK |
| Live suites, PHP built-in server | features 25/25, http 17/17, P0 11/11 |
| Live suites, Apache 2.4 (threaded) | features 25/25, http 17/17, P0 11/11 |
| `bin/verify-storage.php` after each run | OK |
| Error-level log lines | 0 |
| `/favicon.ico`, `favicon.svg`, `apple-touch-icon.png` on both servers | 200 with correct types |
| 404 page | status 404, tab title "Khel khatam · ULTAPULTA" |
| Release ZIP | 118 entries, contains the new icons, no `.env`/payloads/logs |
| Old name in `templates/`, `public/`, `app/`, `config/` | none |
| CI workflow | unchanged (it contains no product name); not executed (needs a push) |

The live suites cover login, registration, navigation, upload/download, version history, conflict creation and resolution, invitations, the permission matrix, Trash and recovery, and error statuses.

## 5. Not verified

- The CI workflow has still not run.
- The demo video was checked in Chrome only.
- Favicon appearance was checked as generated images; not in every browser.
