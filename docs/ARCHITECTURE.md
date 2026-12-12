# Architecture

ULTAPULTA is a conventional server-rendered PHP application. There is no framework: a front controller, a small regex router, controllers, static-method models over PDO, a few services, and PHP templates.

## Directory layout

```
app/
  Controllers/   HTTP endpoints: Auth, Project, File, Trash, Checkpoint, Collaborator
  Core/          Application (bootstrap, routes, error handling), Router, Access (authorization),
                 Auth, Session, CSRF, Database (PDO), View, Logger, Autoload (fallback)
  Services/      FileVersioning, CheckpointRestore, Storage, FileDelivery, UploadRejectedException
  Models/        User, Project, ProjectMember, Invitation, File, FileVersion, Checkpoint, AuditEvent
  Helpers/       functions.php (escaping, formatting, limits), ActivityPresenter
  Middleware/    RateLimiter
config/app.php   all configuration, read from environment / .env
database/        migrate.php (runner) and migrations/NNN_*.sql
public/          web root: index.php, .htaccess, assets/
templates/       PHP views (layouts/, partials/, auth/, projects/, files/, checkpoints/, collaborators/, errors/)
storage/         default private storage (files/) and logs/ — outside the web root
bin/             CLI: purge-deleted.php (retention), build-release.php (release ZIP)
deploy/          Apache vhost, PHP ini, logrotate, backup script, production .env template
tests/           PHPUnit suites, dependency-free runner, live HTTP suites
```

## Request lifecycle

1. Apache (`public/.htaccess`) rewrites any request that is not an existing file to `index.php?_url=…`.
2. `public/index.php` loads Composer's autoloader (or `app/Core/Autoload.php` if `vendor/` is missing), `.env`, and `config/app.php`.
3. `Application::__construct` sets UTC, configures the logger and error handlers, the database and the router.
4. `Application::run` sends security headers (including the CSP), answers 503 while maintenance mode is on, answers `GET /health` itself (neither starts a session), then starts the session, rejects bodies larger than `post_max_size` with a clear message, and dispatches.
5. The controller calls `Access::requireProject($id, $minRole)` — login, project exists and is not deleted, membership, role — then `CSRF::validateOrFail()` for POSTs.
6. Work happens in models/services, inside transactions where data changes.
7. The response is a rendered template, a redirect with a flash message, a file download, or JSON when the request came from JavaScript (`wantsJson()`).
8. Uncaught throwables are logged with a request id and answered with status 500 and the error page.
9. Every error status (403, 404, 410, 419, 429, 500, 503) shows the same standalone error page (`templates/errors/page.php`, no site layout): the fixed lines "Khel khatam / Khel khatam hua. / Error aa gaya.", one line naming the status, and a link back. AJAX requests get JSON instead. Statuses Apache does not know (419) are sent with a full status line (`setHttpStatus()`), because mod_php would otherwise turn them into 500.

## Authorization

`App\Core\Access` is the single place that decides project access:

| Role | Level | May |
|---|---|---|
| viewer | 1 | browse, preview, download, history, activity, checkpoints (view/download) |
| editor | 2 | + upload, replace, rename, delete, restore versions, Trash (view/restore), create checkpoints |
| owner | 3 | + collaborators, settings, delete project, delete permanently from Trash, restore/delete checkpoints |

The role is read from `project_members` on every request, so removing a collaborator takes effect on their next click. Denials are logged (`security.access_denied`).

## File versioning rules

All version-creating operations go through `App\Services\FileVersioning`:

| Operation | Method | Notes |
|---|---|---|
| Upload (new name or same name) | `storeUpload()` | Same name → new version; identical bytes → nothing stored |
| Replace a specific file | `replace()` | Requires `expected_version_id` (optimistic concurrency) and the same file type |
| Restore an old version | `restoreVersion()` | Verifies the old payload's SHA-256, copies it as a new version, records `restored_from_version_id` |
| Checkpoint restore (per file) | `copyVersionAsCurrent()` | Same as restore, called inside the checkpoint transaction |
| Folder uploads | `ensureFolderPath()` | Creates missing folders along the path |

Invariants:

1. **Versions are immutable.** No operation edits or deletes a version except an owner's explicit "Delete permanently" (Trash) and the retention purge of a deleted project.
2. **The payload is written inside the transaction** and its SHA-256 verified after the write; on any failure the transaction rolls back and the new payload is deleted. There are no rows without payloads and no orphan payloads.
3. **The destination folder is locked** (`SELECT … FOR UPDATE`) while a file is added, so it cannot be deleted or renamed concurrently.
4. **Live names are unique per folder** (case-insensitive), enforced by the database (`uk_files_live_name`); concurrent requests that race get a "someone else created … at the same moment" message instead of duplicates.

## Edit conflicts

`FileVersioning::replace()` carries the version the user was looking at (`expected_version_id`). If the file has a newer version by the time the request arrives, the upload is **not** discarded: its payload is stored and a `file_conflicts` row records the version the user started from (base) and the newer one (theirs). The user is sent to `/projects/{id}/conflicts/{conflictId}` (JSON 409 for AJAX).

The conflict page (`ConflictController`, visible only to the uploader while they are editor/owner) shows the three versions and, for text files up to 512 KB, a line diff (theirs → yours) and a three-way merge (`App\Services\TextMerge`, a small dependency-free diff3). `App\Services\ConflictResolution` applies the choice in one transaction:

| Choice | Result |
|---|---|
| Keep their version | upload deleted (after commit) |
| Save my version | upload becomes the next version (payload reused, SHA-256 re-verified) |
| Keep both | upload becomes a new file `name (conflicted copy, User).ext` |
| Combine both | edited text becomes the next version; refused while `<<<<<<<`/`>>>>>>>` markers remain |

"Save my version" and "Combine" re-check that nobody saved yet another version meanwhile; if so, nothing is saved and the page shows the newest version.

## Trash

Deleting sets `deleted_at` on the item and everything inside it, and records `deleted_root_id` (the item the user chose) and `deleted_by`. Trash lists one row per delete action. Restoring un-deletes the whole batch; if the original folder no longer exists the item goes to the project root, and name conflicts are resolved with "(restored)". Permanent deletion removes rows (versions and checkpoint references cascade) and then the payloads, only after the commit succeeded.

## Checkpoints

`Checkpoint::create()` records `(file_id, version_id, folder_path, filename)` for every live file with one `INSERT … SELECT`, so the snapshot is consistent. `CheckpointRestore::restore()`:

1. saves an automatic "Before restoring …" checkpoint;
2. in one transaction, for each file: brings it back from Trash, moves it back to its checkpoint location if that spot is free, and copies the checkpoint version in as a new version if the content differs;
3. optionally moves files added since the checkpoint to Trash.

If anything fails, everything is rolled back and new payloads are removed.

## Uploads from the browser

`public/assets/js/app.js` upgrades the upload forms (they work without JavaScript as normal multipart posts):

- selected files are validated client-side (size, empty, replacement type);
- multi-file and folder selections are split into batches that respect `max_file_uploads` and `post_max_size`;
- each batch is sent with `XMLHttpRequest` (progress bar), with relative paths in `paths[]` because PHP 7.x keeps only the base name of uploaded files;
- the server answers JSON with a result per file; the dialog shows a summary; a second click while uploading is ignored.

## Logging

`App\Core\Logger` writes JSON lines to `LOG_PATH`: unhandled exceptions, PHP warnings and fatals, failures inside controllers, and security events. Stack traces contain file/line/function only (never call arguments); invitation tokens in URLs are redacted.

## Design decisions

| Decision | Reason |
|---|---|
| No framework | Keeps the 2017–2018 stack and makes every request path readable end to end. |
| Folder paths stored as strings (`folder_path`) | Simple queries and ZIP export; renames update descendants in one transaction. |
| Payload names are random, not content hashes | Simple purge (one payload per version); deduplication is a possible future optimization. |
| Restore copies the payload | Each version owns its bytes, so deleting one version can never break another. |
| Raw invitation token shown once, hash stored | A database leak does not expose working invitation links. |
| UTC storage, display time zone configurable | Avoids PHP/MySQL time zone mismatches in expiry and retention logic. |
| Server-rendered HTML with JSON only where needed | Works without JavaScript; AJAX only for upload progress and batching. |
