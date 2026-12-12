<p align="center">
  <img src="docs/brand/ultapulta-wordmark.svg" alt="ULTAPULTA" width="480">
</p>

# ULTAPULTA — Lightweight Project Collaboration & File Versioning Platform

**Your files. Your versions. Your kind of chaos.**

ULTAPULTA is a small, self-hosted web application for sharing project files with a few collaborators. Every upload becomes an immutable, checksummed version; when two people change the same file at the same time, the later upload is kept and the person gets a page to resolve the conflict instead of silently overwriting someone's work.

It is built with a **deliberately constrained, conventional stack**: plain PHP (kept compatible with PHP 7.1), MySQL, jQuery and Bootstrap 4, served by Apache. No framework, no build step, no JavaScript bundler. The point is to show how far careful engineering goes with modest tools.

> ULTAPULTA is **not** a Git replacement. There are no branches, commits or pull requests, and its text merge is a simple line-based three-way merge for the conflict page, not Git-compatible merging.

The project was previously called *Project Workspace*. The product name changed; technical identifiers (database name `project_workspace`, deploy paths such as `/var/www/project-workspace`, the Composer package name, environment variable names) were kept so existing installations keep working.

![File browser](docs/screenshots/02-file-browser.png)

---

## Contents

1. [Problem](#1-problem)
2. [Product philosophy](#2-product-philosophy)
3. [Features](#3-features)
4. [Technology stack](#4-technology-stack)
5. [Architecture](#5-architecture)
6. [Database overview](#6-database-overview)
7. [Installation](#7-installation)
8. [Configuration](#8-configuration)
9. [Testing](#9-testing)
10. [Screenshots](#10-screenshots)
11. [Security](#11-security)
12. [Known limitations](#12-known-limitations)
13. [Roadmap](#13-roadmap)
14. [Documentation](#14-documentation)

---

## 1. Problem (why ULTAPULTA exists)

Small teams — a student group, a two-person agency, a few people preparing a deliverable — need to share a set of files, see who changed what, and get an earlier version back when something goes wrong.

- **Git** solves this, but its model (staging, commits, branches, merges, remotes) is a lot to learn when all you want is "keep the old version".
- **Generic file-sync tools** keep versions too, but treat history as a hidden recovery feature: there is no "what changed" note, no way to say *this set of files is the version we sent to the client*, and roles are often all-or-nothing.

## 2. Product philosophy

- **Versions you can see, name and roll back.** Every upload is a new, immutable, checksummed version with an optional note. Restoring never rewrites history; it adds a new version.
- **Three roles, no surprises.** Owner, Editor, Viewer — checked on the server on every request.
- **Nothing is lost by accident.** Deleting moves items to Trash with their full history. Only the owner's explicit "Delete permanently" removes versions.
- **Simple to run.** One PHP application and one MySQL database. Uploaded files live on disk outside the web root.
- **Conventional code.** A front controller, a small router, controllers, models and PHP templates — readable by anyone who knows PHP.

## 3. Features

### Projects and collaboration
- Create, rename, delete (recoverable for 30 days) and restore projects.
- Roles: **Owner** (everything), **Editor** (upload, replace, rename, delete, restore, checkpoints), **Viewer** (browse, preview, download).
- Invite **anyone by email**, registered or not. The invitee opens the link, creates an account with that address (pre-filled) or signs in, and accepts.
- Invitation links are single-use, expire (7 days by default), can be revoked or re-issued, and only a SHA-256 hash of each token is stored.

### Files and versions
- Nested folders, search, preview of text/code and images, downloads, ZIP export of the project or of one folder.
- **Multi-file and folder upload** (folder structure is kept), with a progress bar, per-file results, client-side size checks and batching to stay within server limits.
- Uploading a file with an existing name adds a new version; **uploading identical content creates nothing** (protects against double submits).
- **Version notes** — an optional "What changed?" stored with each version and shown in the history and activity feed.
- **Version history** with uploader, time, size, SHA-256, note and restore provenance ("Restored from v1").
- **Safe replacement** — optimistic concurrency (a stale page cannot overwrite a newer version) and the replacement must be the same file type.

### Edit conflicts
- If someone saves a newer version while you are working on the same file, your upload is **kept, not lost**, and you get a **Resolve conflict** page.
- It shows who saved what, the version you started from, and a line-by-line comparison of their text and yours.
- Choose: **keep their version**, **save my version**, **keep both** (yours becomes a separate copy), or **combine both** — non-overlapping text changes are merged automatically; lines changed on both sides are marked with `<<<<<<<` / `>>>>>>>` for you to edit, and the text cannot be saved while markers remain.
- Only the person whose upload conflicted can see and resolve it. Every outcome is a new version; nothing in the history is overwritten.
- Files without an extension (`Makefile`, `LICENSE`, `.gitignore`) are supported; server configuration files (`.htaccess`, `.user.ini`) are refused.

### Checkpoints
- Save a **named checkpoint** ("Initial setup", "Final submission") that records which version every file is at.
- Inspect a checkpoint against the current state (unchanged, changed since, in Trash, moved), download it as a ZIP, and **restore** it.
- Restoring is non-destructive: an automatic "Before restoring …" checkpoint is saved first, old content comes back as new versions, files are brought back from Trash and moved back to their original location.

### Trash, activity and storage
- **Trash** for files and folders (a deleted folder is one item and restores as a unit; name conflicts are resolved with "(restored)").
- **Activity feed** in plain language ("Daniel uploaded a new version of main.css (v2) — "Updated typography""), with filters and paging.
- **Storage breakdown** — current files, older versions and Trash.

## 4. Technology stack

| Layer | Technology | Notes |
|---|---|---|
| Language | PHP 7.1+ | Code is kept PHP 7.1-compatible (checked statically; CI is configured for 7.1 and 7.2 but has not run yet). Deploy on a supported PHP (8.2/8.3). |
| Database | MySQL 5.7+ / MariaDB 10.2+ | InnoDB, utf8mb4, foreign keys, one generated column. |
| Web server | Apache 2.4 | `mod_rewrite` front controller; works with mod_php or PHP-FPM. |
| Front end | HTML5, CSS3, jQuery 3.3.1, Bootstrap 4.1.3 | Loaded from CDNs with Subresource Integrity. Progressive enhancement: forms work without JavaScript. |
| Dependencies | Composer | Runtime: `vlucas/phpdotenv` only. Dev: PHPUnit 9.6. A built-in fallback autoloader runs the app without `vendor/`. |
| Tests | PHPUnit 9.6, a dependency-free PHP test runner, live HTTP scripts | See [Testing](#9-testing). |

## 5. Architecture

```mermaid
flowchart LR
    B[Browser<br/>Bootstrap 4 + jQuery] -->|HTTP| A[Apache 2.4<br/>mod_rewrite]
    A --> FC[public/index.php<br/>front controller]
    FC --> R[Router]
    R --> C[Controllers<br/>Auth · Project · File · Trash · Checkpoint · Collaborator · Conflict]
    C --> ACC[Access<br/>role checks]
    C --> S[Services<br/>FileVersioning · ConflictResolution · TextMerge · CheckpointRestore · Storage · FileDelivery]
    C --> V[PHP templates]
    S --> M[Models<br/>PDO, prepared statements]
    C --> M
    M --> DB[(MySQL / MariaDB)]
    S --> FS[(Private storage<br/>outside web root)]
    C --> L[Logger<br/>JSON lines]
```

Request lifecycle: Apache rewrites every non-file request to `public/index.php` → configuration and session start → `Router` matches the route → the controller calls `Access::requireProject()` (login, membership, role) and `CSRF::validateOrFail()` for POSTs → models/services do the work inside transactions → a template renders, or the user is redirected with a flash message (JSON for AJAX requests).

All version-creating operations (upload, replace, restore, checkpoint restore) go through one service, `App\Services\FileVersioning`, so the integrity rules are implemented once. Details: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## 6. Database overview

```mermaid
erDiagram
    users ||--o{ project_members : "is member"
    projects ||--o{ project_members : has
    projects ||--o{ invitations : issues
    projects ||--o{ files : contains
    files ||--o{ file_versions : "has versions"
    files |o--o| file_versions : "current version"
    projects ||--o{ project_checkpoints : has
    project_checkpoints ||--o{ checkpoint_files : lists
    checkpoint_files }o--|| file_versions : "references"
    projects ||--o{ audit_events : logs
    files ||--o{ file_conflicts : "pending uploads"
```

Plus `rate_limits` (login/registration/invitation throttling) and `schema_migrations` (applied migrations). Uploaded bytes are stored on disk; the database holds metadata and SHA-256 checksums. Details: [docs/DATABASE.md](docs/DATABASE.md).

## 7. Installation

Requirements: PHP 7.1+ (8.2/8.3 recommended) with `pdo_mysql`, `mbstring`, `fileinfo`, `zip`; MySQL 5.7+ or MariaDB 10.2+; Composer.

```bash
composer install
cp .env.example .env          # then edit DB_* and STORAGE_PATH
php database/migrate.php      # creates the database and applies all migrations
php -d upload_max_filesize=50M -d post_max_size=55M -S localhost:8000 -t public
```

Open http://localhost:8000 and create an account.

- `php database/migrate.php --status` lists applied and pending migrations. Re-running the migrator is safe.
- An existing database created from the old `database/schema.sql` is adopted automatically (nothing is changed), then newer migrations are applied.
- For Apache, PHP-FPM, HTTPS, backups and cron jobs, see [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

## 8. Configuration

All settings come from environment variables or `.env` (see [.env.example](.env.example)).

| Variable | Default | Purpose |
|---|---|---|
| `APP_URL` | `http://localhost` | Base URL used in invitation links |
| `APP_DEBUG` | `false` | Show error details (never in production) |
| `APP_DISPLAY_TIMEZONE` | `UTC` | Time zone for displayed times (storage is always UTC) |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | — | Database connection |
| `MIGRATE_DB_USER`, `MIGRATE_DB_PASS` | — | Optional maintenance account for migrations |
| `STORAGE_PATH` | `storage/files` | Private file storage (must be outside the web root) |
| `MAX_UPLOAD_SIZE` | `52428800` (50 MB) | Per-file limit (PHP's own limits also apply) |
| `MAX_UPLOAD_FILES` | `50` | Files per upload request |
| `MAX_ZIP_BYTES`, `MAX_ZIP_FILES` | `1073741824` (1 GB), `10000` | Largest ZIP export (folder or checkpoint) |
| `FILES_PER_PAGE` | `200` | Items per page in the file browser |
| `MAINTENANCE_FILE` | `storage/maintenance.flag` | While this file exists every request gets 503 (`php bin/maintenance.php on\|off`) |
| `ALLOWED_EXTENSIONS` | list | Allowed file extensions |
| `ALLOW_EXTENSIONLESS_UPLOADS` | `true` | Allow `Makefile`, `.gitignore`, … |
| `RATE_LIMIT_LOGIN_ATTEMPTS` | `5` | Failed sign-ins per account per window |
| `RATE_LIMIT_LOGIN_IP_ATTEMPTS` | `20` | Failed sign-ins per IP per window |
| `RATE_LIMIT_LOGIN_WINDOW` | `900` | Window in seconds |
| `TRUSTED_PROXIES` | — | Reverse proxies allowed to set `X-Forwarded-For` and `X-Forwarded-Proto` |
| `INVITATION_EXPIRY_HOURS` | `168` | Invitation lifetime |
| `DELETED_RETENTION_DAYS` | `30` | Deleted projects are recoverable for this long |
| `TRASH_RETENTION_DAYS` | `0` | Auto-purge Trash after N days (0 = never) |
| `LOG_PATH`, `LOG_LEVEL` | `storage/logs/app.log`, `info` | Application log (JSON lines) |

**PHP limits matter:** `MAX_UPLOAD_SIZE` only works if `upload_max_filesize` and `post_max_size` allow it. The upload dialog shows the effective limit; a too-large request gets a clear message. Recommended values: [deploy/php-production.ini](deploy/php-production.ini).

## 9. Testing

| Suite | Command | Needs |
|---|---|---|
| Unit + SQLite integration (43 cases, runs on PHP 7.1+) | `php tests/run_tests.php` | `pdo_sqlite` |
| PHPUnit (39 tests) | `vendor/bin/phpunit` | PHP 7.3+, `composer install` |
| Feature E2E over HTTP (25 checks) | `php tests/e2e_features_test.php` | running test server + migrated test DB |
| Original E2E over HTTP (17 checks) | `php tests/e2e_http_test.php` | same |
| P0 regression incl. parallel uploads (11 checks) | `php tests/e2e_p0_regression.php` | same; a multi-threaded server for real concurrency |

The live suites use a **disposable** database (they truncate tables). How to run them, and what each covers: [docs/TESTING.md](docs/TESTING.md). A GitHub Actions workflow ([.github/workflows/ci.yml](.github/workflows/ci.yml)) is configured to run all of them on PHP 7.1, 7.2, 8.2, 8.3, MySQL 5.7 and MariaDB 10.6; it has not run yet (it runs once the repository is pushed to GitHub).

## 10. Screenshots

| | |
|---|---|
| ![Upload dialog](docs/screenshots/03-upload-dialog.png) **Upload** — multiple files or a folder, with a note and client-side limits | ![Version history](docs/screenshots/04-version-history.png) **History** — every version with its note and checksum |
| ![Checkpoint](docs/screenshots/05-checkpoint.png) **Checkpoint** — compare with now, download, restore | ![Activity](docs/screenshots/07-activity.png) **Activity** — readable feed with version notes |
| ![Trash](docs/screenshots/06-trash.png) **Trash** — restore or delete permanently | ![Invitation](docs/screenshots/09-invitation.png) **Invitation** — works for people without an account |
| ![Conflict](docs/screenshots/10-conflict.png) **Edit conflict** — compare, then keep theirs, keep mine, keep both or combine | |

All screenshots show demo data created for this README. Demo videos (demo data, captions in English): `demo-video/ultapulta-highlights.mp4` (36 s, the edit-conflict story) and `demo-video/ultapulta-demo.mp4` (81 s, every feature). The logo and favicon are in [docs/brand/](docs/brand/) and `public/assets/img/`.

## 11. Security

Highlights (full details in [docs/SECURITY.md](docs/SECURITY.md)):

- Passwords with `password_hash()`; session ID regenerated on login; idle session timeout; HttpOnly/SameSite cookies, `Secure` under HTTPS.
- CSRF token on every state-changing request; prepared statements everywhere; all output escaped.
- Authorization on the server for every project route, with the role re-read from the database on each request.
- Login throttling per account **and** per IP that counts failures only (signing into another account cannot reset it).
- Uploads: size, extension and content-type checks; executables and PHP code rejected; stored under random names outside the web root; downloads sent as attachments with `nosniff` and a sandbox CSP.
- Content-Security-Policy on every page; no inline scripts.
- Invitation tokens: 256-bit, hashed at rest, single-use, expiring, revocable, bound to the invited email.
- Structured security log (failed logins, CSRF failures, access denials) without secrets.

## 12. Known limitations

Being honest about what this is not (yet):

- **No email delivery.** The owner copies the invitation link and sends it. There is no email verification, so the invitation token is the proof that someone received the link.
- **No password reset or account self-service** (change password, delete account).
- **No storage quotas**; a public deployment with open registration could be filled by one user.
- **No resumable uploads**; a dropped connection restarts that file.
- **No move between folders** (rename only), no bulk delete. Text comparison exists only on the conflict page, not between arbitrary versions in the history.
- Only the current version of each file is in ZIP exports (checkpoint ZIPs give an earlier state).
- PHP 7.1/7.2 compatibility is verified in CI only after the repository is pushed to GitHub; locally it was checked statically. PHP 7.1/7.2 are end-of-life and must not be used for a public deployment.
- Not deployed publicly; there are no users or usage statistics.

## 13. Roadmap

Short version (full list in [docs/ROADMAP.md](docs/ROADMAP.md)):

1. Optional email delivery (SMTP) for invitations and password resets.
2. Account settings: change password, sign out other sessions.
3. Per-project storage quotas and an upload rate limit.
4. Move files between folders; bulk actions.
5. Text diff between any two versions in the history (the comparison already exists on the conflict page).

Deliberately **out of scope**: Git-style branches and branch merging (conflicts between people editing the same file *are* handled, see Edit conflicts), real-time co-editing, two-way desktop sync, per-file permissions, a framework or SPA rewrite.

## 14. Documentation

| Document | Contents |
|---|---|
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Layers, request lifecycle, versioning rules, transactions |
| [docs/DATABASE.md](docs/DATABASE.md) | Tables, constraints, migrations |
| [docs/SECURITY.md](docs/SECURITY.md) | Threat model, controls, known gaps |
| [docs/TESTING.md](docs/TESTING.md) | Test suites, how to run them, CI |
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | Production setup, backups, operations |
| [docs/ROADMAP.md](docs/ROADMAP.md) | What comes next and what will not be built |
| [docs/reports/](docs/reports/) | Earlier verification and audit reports (historical) |
| [CHANGELOG.md](CHANGELOG.md) | Release notes |
| [IMPLEMENTATION_REPORT.md](IMPLEMENTATION_REPORT.md) | What was implemented and how it was verified |

License: **All rights reserved** (proprietary). See [LICENSE](LICENSE). No permission is granted to copy, use or redistribute the code, or to use it for AI training, without written permission.
