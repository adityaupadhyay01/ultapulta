# Database

MySQL 5.7+ or MariaDB 10.2+, InnoDB, `utf8mb4_unicode_ci`. The schema is defined entirely by the numbered files in `database/migrations/`.

## Migrations

```bash
php database/migrate.php            # apply pending migrations
php database/migrate.php --status   # list applied / pending
```

| Migration | Contents |
|---|---|
| `001_baseline.sql` | users, projects, project_members, invitations, files, file_versions, audit_events, rate_limits |
| `002_unique_live_file_names.sql` | `files.live_name_key` (generated) + unique key: no two live items with the same name in a folder |
| `003_rate_limit_subject.sql` | `rate_limits.subject` for per-account login throttling |
| `004_version_notes_and_trash.sql` | `file_versions.note`, `file_versions.restored_from_version_id`, `files.deleted_by`, `files.deleted_root_id` |
| `005_project_checkpoints.sql` | `project_checkpoints`, `checkpoint_files` |
| `006_file_conflicts.sql` | `file_conflicts`: uploads waiting for an edit conflict to be resolved |

Rules:

- The runner records each applied file in `schema_migrations`; re-running is safe.
- A database created from the old `database/schema.sql` is adopted (001 recorded without running).
- A database older than the audit remediation is refused; apply `migrations/legacy/pre_baseline_002_audit_remediation.sql` manually first.
- Never edit an applied migration; add a new numbered file. Back up before migrating — MySQL DDL is not transactional.
- Production: run migrations with a maintenance account (`MIGRATE_DB_USER`/`MIGRATE_DB_PASS`); the application account only has `SELECT, INSERT, UPDATE, DELETE` (`deploy/mysql-restricted-user.sql`).

## Tables

| Table | Purpose | Key constraints |
|---|---|---|
| `users` | Accounts | unique `email` (stored lower-case) |
| `projects` | Projects; `deleted_at` = soft-deleted | FK owner → users |
| `project_members` | Role per user per project (`owner`, `editor`, `viewer`) | unique (project, user); cascades with project |
| `invitations` | Pending/accepted/declined/revoked invitations | unique `token` (SHA-256 of the raw token), `expires_at` |
| `files` | Files and folders (`is_folder`), `folder_path` + `filename`, `current_version_id` | unique live name per folder (`uk_files_live_name`); Trash columns `deleted_at`, `deleted_by`, `deleted_root_id` |
| `file_versions` | Immutable versions: payload path, size, MIME, SHA-256, uploader, note, restore provenance | unique (file, version_number); cascades with file |
| `project_checkpoints` | Named snapshots, `is_automatic` for safety checkpoints | cascades with project |
| `checkpoint_files` | (checkpoint, file) → version + path/name at that time | cascades with checkpoint, file and version |
| `file_conflicts` | Pending upload (payload path, size, SHA-256, note), base and newer version, resolution | cascades with file/project/user; version refs SET NULL |
| `audit_events` | Activity and security-relevant actions with JSON metadata | indexed by project, user, action, time |
| `rate_limits` | Throttling records keyed by IP or subject (hashed account) | pruned on access |
| `schema_migrations` | Applied migrations | — |

## Integrity guarantees

- **One live item per name per folder.** `live_name_key = SHA2(project/lower(folder)/lower(name))` when `deleted_at IS NULL`, else `NULL`; a unique index ignores NULLs, so Trash items do not block names.
- **Version numbers are unique per file**, assigned under a row lock on the file.
- **Folder existence** is checked (and the folder row locked) before adding files to it.
- **Deleting a project** cascades members, invitations, files, versions and checkpoints when the retention purge runs; payloads are removed after the commit.
- **Permanent Trash deletion** clears `current_version_id`, deletes the file rows (versions and checkpoint references cascade), then removes payloads.

## Time

All timestamps are written by PHP in UTC, and the PHP connection sets `time_zone = '+00:00'`, so `CURRENT_TIMESTAMP` defaults agree. Templates convert to `APP_DISPLAY_TIMEZONE`.

> Upgrading an existing installation: rows written before this change used the server's local time. They will be displayed shifted by the server's UTC offset; expiry and retention checks are affected by the same offset for at most one cycle.

## SQLite in tests

`tests/TestDatabase.php` builds an equivalent SQLite schema for fast tests (partial unique index instead of the generated column). Keep it in sync when adding a migration; the live suites in CI run against real MySQL and MariaDB using the migrations themselves.
