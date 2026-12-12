# PRODUCT_IMPROVEMENT_AUDIT.md

**Product:** Project Workspace — lightweight project collaboration & file versioning
**Audit date:** 2026-11-13
**Scope:** Full source inspection of `app/`, `templates/`, `public/`, `config/`, `database/`, `bin/`, `deploy/`, `tests/`, and all repository reports. No project files were modified to produce this audit.

### Evidence legend

Every finding carries one tag:

| Tag | Meaning |
|---|---|
| **[SRC]** | Confirmed by reading the source code (file/function cited) |
| **[RAN]** | Confirmed by a command executed during this audit |
| **[REPORT]** | Claimed by a repository report; not re-executed during this audit |
| **[INF]** | Inferred from code or well-known PHP/browser behaviour; not executed |
| **[UNV]** | Not verified |

Tests executed during this audit (PHP 8.2.12, XAMPP): `php -l` on all non-vendor PHP files → 0 errors; `php -d extension=zip tests/run_tests.php` → 18 pass / 0 fail / 0 skip; PHPUnit 9.6.38 (`--do-not-cache-result`) → 17 tests, 62 assertions, OK. **[RAN]**
Apache/HTTPS/E2E/backup-drill results are **[REPORT]** only.

### Recommendation format

Each recommendation is written as:

> **ID · Title** — `Priority · Complexity`
> - **Problem** – current state (with evidence tag)
> - **Why it matters**
> - **Solution**
> - **Benefit**
> - **Where** – files / components

Priorities: **P0** critical (security, data loss, serious reliability) · **P1** required before a stable public MVP · **P2** meaningful quality improvement · **P3** future/optional.

---

## A. Executive Summary

Project Workspace is a small, honest, conventionally built PHP application. Its core — authenticated, role-checked, CSRF-protected access to an immutable per-file version history with SHA-256 checksums, stored outside the web root — is **genuinely solid**. I found no SQL injection, no stored XSS, no IDOR, no path traversal and no CSRF gaps in the code I read. The security hygiene is better than most products at this stage.

Its weaknesses are elsewhere, and they are more important than the reports suggest:

1. **The product promise ("Create a project. Add your people. Get to work.") is broken at the "add your people" step.** You can only invite people who have *already registered with that exact email*, the invite link must be copied and sent by hand, and an invitee who registers from the link is dropped on the dashboard without the invitation. [SRC]
2. **Getting files *in* is too slow for anything called a "project".** One file per upload, no folder upload, no multi-select, no ZIP import, and extensionless files (`Makefile`, `LICENSE`, `Dockerfile`, `.gitignore`) are rejected outright. [SRC]
3. **Several data-integrity holes in the file model:** uploads into non-existent folders, no uniqueness on live file names, plain uploads that silently version over a colleague's work, double-submits that create duplicate versions, and download names that drift after rename. [SRC/INF]
4. **The operational layer is thin:** exceptions are never logged, there is no migration system (and the one migration file cannot run against the current schema), no quotas on an open-registration service, inconsistent backups, and PHP upload limits are undocumented and will produce a misleading "Invalid security token" error. [SRC/INF]
5. **The documentation overclaims.** `PRODUCTION_READINESS_CHECKLIST.md` declares "READY FOR v1.0" while the defects above exist and staging/production were never exercised.

**My honest headline:** this is a well-secured prototype, not yet a product. The next release should not add surface area; it should fix the invitation flow, bulk upload, the file-model integrity holes, logging/migrations, and quotas. Those ~15 changes would move the product further than any number of new features.

**Challenge to the founding assumption:** "simpler than Git" is not, by itself, a reason to use this. The real alternatives for the target audience are Google Drive, Dropbox, OneDrive and Nextcloud — all of which already have sharing, roles and version history, and are simpler than Git. The product must win on something those tools do poorly. Section C proposes what that is.

---

## B. Current Product Assessment

### What exists and works

| Area | Assessment | Evidence |
|---|---|---|
| Auth (register/login/logout, bcrypt, session regeneration, CSRF) | Solid | [SRC] `AuthController`, `Auth`, `Session`, `CSRF`; [RAN] tests |
| RBAC (owner/editor/viewer), checked per request from DB | Solid; removal is immediate | [SRC] `FileController::requireProjectAccess`, `Project::getMemberRole` |
| Immutable version history + SHA-256 + restore-as-new-version | Strongest part of the product | [SRC] `FileController::upload/replace/restoreVersion`; [RAN] |
| Optimistic concurrency on Replace | Present (only on Replace) | [SRC] `FileController::replace` |
| Invitations: hashed, single-use, expiring, revocable, email-bound | Secure, but UX-hostile | [SRC] `Invitation` |
| Private storage + streamed download with `nosniff` + CSP sandbox | Solid | [SRC] `FileController::sendFileDownload` |
| Project soft-delete + 30-day restore + purge script | Works (project level only) | [SRC] `ProjectController`, `bin/purge-deleted.php` |
| Activity timeline | Exists, but raw and developer-facing | [SRC] `templates/projects/activity.php` |
| ZIP export | Works synchronously, current versions only | [SRC] `FileController::downloadZip` |

### Maturity verdict

| Dimension | Rating (1–5) | Comment |
|---|---|---|
| Security fundamentals | 4 | Few real issues; mostly hardening |
| Data integrity | 3 | Good version model; several holes around naming/folders/concurrency |
| Core UX (getting work done) | 2 | Upload & invite friction undermine the promise |
| Visual design | 3 | Clean Bootstrap 4; emoji icons, no responsive/a11y work |
| Operability | 2 | No logging, no migrations, no monitoring |
| Testability | 3 | Good model tests; no controller/browser/real-concurrency tests, no CI |
| Documentation | 2 | Plenty of it, but stale, contradictory and overclaiming |

---

## C. Product Strategy & Positioning

### C.1 Is the problem clearly defined?

Partially. "Git is too complicated" defines what the product is *not*, but not *who it is for* or *what job it does*. The README describes "startup teams"; the extension allowlist (`php`, `py`, `java`, `sql`) suggests developers; the preview/versioning model suggests documents and deliverables. These audiences want different things: developers want bulk/folder upload and will compare it to Git; document teams will compare it to Google Drive.

### C.2 Is it genuinely simpler than Git for its audience?

For a single file: yes — upload, replace, restore are one or two clicks. For a *project* (dozens to hundreds of files): **no.** Uploading a 40-file project means 40 modal round-trips [SRC `templates/files/browse.php` single `<input type="file" name="file">`]. Git, Drive and Dropbox all handle this in one action. The simplicity currently ends exactly where real project work begins.

### C.3 Where can it actually win?

Drive/Dropbox treat versions as a hidden recovery feature. Git treats them as the centre of the universe but with heavy ceremony. The defensible middle ground:

> **"Versions you can see, name, and roll back — without Git."**

Concretely, three capabilities (all built on the existing immutable `file_versions` table) would make that position real:

1. **Version notes** — an optional one-line "what changed" on upload/replace (the Git commit message, without commits).
2. **Project checkpoints** — "Save checkpoint: *Sent to client v2*" records the current version of every file; any checkpoint can be downloaded as a ZIP or restored. This is the single most valuable Git concept for non-developers (tags/snapshots), and it is cheap here because versions are already immutable.
3. **Clear "who changed what, when"** — a human-readable activity feed and per-file history with restore provenance.

Plus the self-hosted, small-footprint angle: one PHP app + MySQL on a $5 VPS or shared host, with data you own. That is a real niche (agencies, student teams, small firms with data-residency constraints, schools).

### Recommendations

**C1 · Define one primary audience and job-to-be-done** — `P1 · Low`
- **Problem:** Audience is implied three different ways (README "startup teams", code-centric extension list, document-centric previews). [SRC README, `.env.example`]
- **Why it matters:** Every UX decision (bulk upload, previews, terminology) depends on it.
- **Solution:** Write a one-paragraph positioning statement in README: *"For small teams (2–10) who exchange and revise project files — documents, designs, code snapshots — and need to see who changed what and roll back, without learning Git."* Use it to arbitrate features.
- **Benefit:** Focus; easier "no" decisions.
- **Where:** `README.md`

**C2 · Adopt "visible, named, restorable versions" as the differentiator** — `P2 · Low (decision) / see H & O for build items`
- **Problem:** Today versioning is good but invisible-ish (no notes, no checkpoints, raw audit). [SRC `templates/files/history.php`]
- **Why it matters:** Without a differentiator the product is a weaker Drive.
- **Solution:** Prioritise version notes (E5), restore provenance (H9), and checkpoints (O1) over generic features.
- **Benefit:** A reason to choose this product.
- **Where:** Product roadmap

**C3 · Make "add your people" actually work** — `P1` (see K1–K3)
- The invitation flow is the core promise and currently the weakest flow. Details in section K.

### Unnecessary features?

The feature set is already lean. Nothing needs removing. The *Replace* modal and *same-name Upload* are two paths to the same outcome with different safety guarantees — they should be unified (H4), not both kept as-is.

### Essential missing capabilities (summary)

Multi-file/folder upload; invite-by-email for unregistered users; account basics (change password, reset password); file/folder recovery; a "leave project" action; quotas for public deployment. Each is detailed below.

---

## D. UI/UX Improvement Opportunities

General observations [SRC]:
- Bootstrap 4.1.3 + jQuery 3.3.1 from CDNs with SRI; layout `templates/layouts/main.php`.
- `public/assets/css/app.css` (403 lines) contains **no `@media` queries, no `:focus` styles, no `prefers-reduced-motion`** (grep, [RAN]).
- Icons are emoji (`fileIcon()` in `app/Helpers/functions.php`, tab labels like `📁 Files`), which render differently per OS and are read aloud by screen readers ("file folder Files").
- The project tab bar is copy-pasted in five templates (`files/browse.php`, `files/history.php`, `projects/activity.php`, `projects/settings.php`, `collaborators/index.php`).

### D.1 Global

**D1 · Fix the hidden `required` file input that can silently block submission** — `P1 · Low`
- **Problem:** Upload and Replace use `<input type="file" name="file" class="d-none" required>` inside `.upload-zone` [SRC `files/browse.php:276`, `files/preview.php:134`]. Browsers cannot focus a `display:none` required field; Chromium blocks submit with only a console error ("An invalid form control is not focusable") when no file is chosen. [INF]
- **Why it matters:** User clicks "Upload", nothing happens, no message.
- **Solution:** Remove `required` from the hidden input and validate in JS (disable the submit button until a file is selected, show inline text), keeping server validation as-is.
- **Benefit:** No dead clicks.
- **Where:** `templates/files/browse.php`, `templates/files/preview.php`, `public/assets/js/app.js`

**D2 · Fix the upload-zone click handler recursion risk** — `P1 · Low`
- **Problem:** `$uploadZone.on('click', () => $fileInput.trigger('click'))` where `$fileInput` is a *child* of `$uploadZone` [SRC `app.js:34-36`]. A jQuery-triggered click on the child bubbles to the parent handler, which triggers again. This is a known pattern for "Maximum call stack size exceeded" / double file dialogs. [INF — not reproduced in a browser]
- **Why it matters:** The primary action of the product may misbehave in some browsers; no browser test covers it.
- **Solution:** Make the zone a `<label for="...">` wrapping the input (no JS needed), or stop propagation on the input's click.
- **Benefit:** Reliable upload UX; less JS.
- **Where:** `public/assets/js/app.js`, upload templates

**D3 · Disable submit buttons and show progress on upload/replace** — `P1 · Low`
- **Problem:** Non-AJAX multipart POST with no loading state. A 50 MB upload looks frozen; users double-click. A second submit of the same filename creates a duplicate version (v2 identical to v1) because same-name upload auto-versions [SRC `FileController::upload`]. The `form.ajax-upload` progress code in `app.js:86-132` is **dead code** — no template uses `ajax-upload` [RAN grep], and the server returns redirects, not the JSON the handler expects [SRC].
- **Why it matters:** Perceived reliability and accidental duplicate versions.
- **Solution:** Either wire up the existing XHR progress (server responds `{redirect}` when `X-Requested-With` is set) or, minimally, disable the button and show "Uploading…" on submit. Also add the idempotency guard in H5.
- **Benefit:** Fewer duplicates, users trust the action.
- **Where:** `app.js`, `FileController::upload/replace`, upload templates

**D4 · Stop auto-dismissing error messages** — `P2 · Low`
- **Problem:** All `.alert` elements fade out after 5 s, including errors [SRC `app.js:21-25`]. Upload failures (e.g. "File type (.x) is not permitted") vanish before being read. Violates WCAG 2.2.1 (timing adjustable).
- **Solution:** Auto-dismiss only `alert-success`/`alert-info`; errors and warnings stay until closed. Add `role="alert"` only to errors, `role="status"` to success.
- **Where:** `app.js`, `templates/layouts/main.php`

**D5 · Extract the project header + tab bar into a partial** — `P2 · Low`
- **Problem:** Duplicated in 5 templates; `history.php` has no project header at all, and `settings.php` hardcodes "OWNER". [SRC]
- **Solution:** `templates/partials/project_header.php` taking `$project`, `$userRole`, `$activeTab`, `$storageUsage`; render via `View::renderPartial`.
- **Benefit:** Consistency; one place to fix a11y/responsiveness.
- **Where:** templates listed above, `app/Core/View.php`

**D6 · Replace emoji icons with an icon font of the era (or inline SVG) and add accessible labels** — `P2 · Low`
- **Problem:** Emoji icons vary by OS, can't be coloured, and are announced verbosely by screen readers. Tabs read "file folder Files". [SRC]
- **Solution:** Font Awesome 4.7/5.x (2017–2018 appropriate) or Octicons via SRI CDN; `aria-hidden="true"` on decorative icons.
- **Benefit:** Visual consistency with the Bootstrap 4 era; better a11y.
- **Where:** `fileIcon()`, all templates

**D7 · Basic responsive and keyboard accessibility pass** — `P2 · Medium`
- **Problem:** No custom breakpoints or focus styles [RAN grep]. File rows carry up to five buttons ("Preview / Download / History / Rename / Delete") per row [SRC `browse.php:217-245`], which will wrap badly on phones. Repeated buttons have no accessible names that include the file ("Delete", "Delete", "Delete"…). Role `<select class="role-select">` auto-submits on `change` [SRC `app.js:137-139`], so keyboard users changing role with arrow keys may submit unintended roles.
- **Solution:** (a) collapse row actions into a Bootstrap dropdown ("⋯") below `md`; (b) add `aria-label="Delete report.pdf"` etc.; (c) visible `:focus` outlines; (d) role select gets an explicit "Save" button (or confirm on change); (e) a skip-link to `<main>`.
- **Benefit:** Usable on phones and with keyboards/screen readers.
- **Where:** `app.css`, `browse.php`, `collaborators/index.php`, `app.js`

**D8 · Replace `confirm()` with a Bootstrap confirmation modal for destructive actions** — `P3 · Low`
- **Problem:** Native `confirm()` [SRC `app.js:10-16`] is fine functionally but can't explain consequences (e.g., "Folder contains 37 files; they can be recovered for 30 days").
- **Solution:** A single reusable modal populated from `data-confirm`, `data-confirm-detail`.
- **Where:** `app.js`, layout

### D.2 Dashboard (`templates/projects/index.php`)

**D9 · Make project cards informative and the list scannable** — `P2 · Low`
- **Problem:** Cards show name, truncated description, role, member count, `timeAgo(updated_at)`. No file count/size, no "last changed by". No sort, search or pagination (`Project::findForUser` returns all). Delete sits in a card dropdown one click from the dashboard [SRC].
- **Solution:** Add "N files · size · last change by X"; sort by recent (default) / name; client-side filter box once >9 projects; move Delete exclusively into Settings → Danger Zone (it already exists there).
- **Benefit:** Faster navigation; fewer accidental deletes.
- **Where:** `projects/index.php`, `Project::findForUser`

**D10 · Tell collaborators when a shared project was deleted** — `P2 · Low`
- **Problem:** Editors/viewers see a deleted project simply disappear; only the owner sees "Recently Deleted". [SRC `Project::findDeletedForOwner`]
- **Solution:** A dismissible notice "Project X was deleted by its owner on DATE" for members (query memberships of soft-deleted projects within retention).
- **Where:** `ProjectController::index`, `Project`

### D.3 File explorer (`templates/files/browse.php`)

**D11 · Sorting, columns and selection** — `P2 · Medium`
- **Problem:** Fixed sort (folders first, name asc) [SRC `File::findInProject`]; meta shows size + `timeAgo` but not *who* changed it or which version.
- **Solution:** Columns: Name · Version · Modified by · Modified · Size; sortable via `?sort=` whitelist; row checkboxes for bulk actions (E3).
- **Benefit:** Answers "what changed recently and by whom" at a glance — core to the differentiator.
- **Where:** `browse.php`, `File::findInProject`

**D12 · Upload directly by drag-and-drop onto the file list** — `P2 · Medium`
- **Problem:** Users must open a modal, then drop into the modal's zone.
- **Solution:** Make the whole `.file-browser` a drop target that opens the upload modal pre-filled (works with E1 multi-upload).
- **Where:** `browse.php`, `app.js`

**D13 · Fix misleading folder-name guidance** — `P3 · Low`
- **Problem:** Modal says "Use alphanumeric characters, hyphens, and underscores" but `sanitizeFilename` also allows spaces and dots, and silently rewrites anything else to `_` [SRC]. `autofocus` inside a Bootstrap modal does nothing [INF].
- **Solution:** Accurate hint; show the sanitized name before submit (or reject with a message rather than rewrite); focus the field on `shown.bs.modal`.
- **Where:** `browse.php`, `app.js`, `functions.php::sanitizeFilename`

**D14 · Search results: show the path as a link and indicate truncation** — `P3 · Low`
- **Problem:** Search is capped at 200 rows with no notice [SRC `File::searchInProject LIMIT 200`]; "(in path)" is plain text; upload buttons disappear during search.
- **Solution:** Link the folder path; show "Showing first 200 results — refine your search".
- **Where:** `browse.php`, `File::searchInProject`

### D.4 Preview & history

**D15 · Preview: say when content is truncated; render common formats** — `P2 · Medium`
- **Problem:** Text preview silently stops at 1 MB [SRC `FileController::preview`]; Markdown shown raw; CSV shown raw; PDFs show "Preview is not available". No line numbers.
- **Solution:** (a) "Showing first 1 MB of 4.2 MB — Download for full file"; (b) render `.md` with a vetted 2018-era library (Parsedown, safe mode) and CSV as a table (first N rows); (c) PDFs inline via `<iframe>` pointing to a dedicated `?inline=1` endpoint served with `Content-Disposition: inline` + strict CSP — or leave as download (acceptable MVP).
- **Benefit:** Previews become useful, reducing downloads.
- **Where:** `FileController::preview`, `templates/files/preview.php`

**D16 · History: show restore provenance, notes, and current-vs-previous size** — `P2 · Low`
- **Problem:** A restore creates "Version 3" that looks like any upload; the fact that it came from v1 exists only in the audit log [SRC `restoreVersion` → `AuditEvent` metadata]. No version notes. No breadcrumb project header.
- **Solution:** Add `file_versions.restored_from_version_id` and `note` (see G6/H9); render "Restored from v1 by Asha" and the note.
- **Where:** `files/history.php`, `FileVersion`, schema

### D.5 Collaborators & invitations

Covered in section K (K1–K6). UI-specific: the invite link is shown once in a permanent alert [SRC `collaborators/index.php:55-66`]; "Copy Link" uses deprecated `document.execCommand('copy')` [SRC `app.js:155-162`] — acceptable for the era, but add a visible fallback "Select the text and press Ctrl+C" if it returns false (`P3 · Low`).

### D.6 Activity (`templates/projects/activity.php`)

**D17 · Human-readable activity feed** — `P2 · Low`
- **Problem:** Shows raw action codes (`file.upload`, `collaborator.role_change`) and raw metadata (`restored_from_version: 1 • new_version: 3`) [SRC]. Limited to 50 events, no paging, no filtering; file names aren't links.
- **Solution:** A presenter map `action → sentence` ("Asha restored **report.pdf** to v1 (now v3)"); link to file/history when the target still exists; `?before=<id>` pagination; filter by member/type.
- **Benefit:** The audit log becomes the "what happened" view teams actually read.
- **Where:** `projects/activity.php`, new `app/Helpers/activity.php` (or method on `AuditEvent`)

### D.7 Auth & account

**D18 · Account menu with Profile/Change password** — `P1 · Low` (see E8)
- **Problem:** User dropdown contains only "Sign Out" [SRC `layouts/main.php:40-45`].

---

## E. Feature Completeness Audit

### Works well
Version history & restore; RBAC; project soft-delete/restore; ZIP export; search by name/path; rename (including folder cascade); recursive soft-delete. [SRC/RAN]

### Incomplete / missing

**E1 · Multi-file and folder upload** — `P1 · Medium`
- **Problem:** One file per request (`name="file"`, no `multiple`) [SRC/RAN grep]. A project with 50 files needs 50 modal cycles.
- **Why it matters:** This is the single largest usability gap for something called a "project" workspace.
- **Solution:** `name="files[]" multiple` plus `webkitdirectory` (supported in Chrome/Firefox/Edge since 2017–2018) for folder upload, sending relative paths in a parallel `paths[]` field. Server loops existing `validateUploadedFile` + version logic per file, one transaction per file, and reports per-file results ("18 uploaded, 2 rejected: …"). Auto-create missing folders from relative paths (with H2's existence checks).
- **Benefit:** Realistic onboarding of existing projects.
- **Where:** `FileController::upload` (refactor into a per-file service, F3), `browse.php`, `app.js`

**E2 · Allow extensionless files and dotfiles** — `P1 · Low`
- **Problem:** `validateUploadedFile` rejects `$extension === ''` [SRC `FileController.php:169`], and `sanitizeFilename` trims leading dots [SRC `functions.php:252`] so `.gitignore` becomes `gitignore` → no extension → rejected. `Makefile`, `LICENSE`, `README`, `Dockerfile`, `.env.example` cannot be uploaded. Meanwhile `isTextPreviewable()` lists `htaccess`, `env`, `gitignore` — unreachable code paths.
- **Solution:** Permit empty extensions subject to the existing `finfo` executable/PHP-content checks; preserve a single leading dot; keep the blocklist (`.htaccess` should stay blocked by name). Add an explicit filename blocklist (`.htaccess`, `.user.ini`, `web.config`).
- **Benefit:** Code projects become uploadable.
- **Where:** `FileController::validateUploadedFile`, `sanitizeFilename`

**E3 · Bulk operations (delete, download selected as ZIP)** — `P2 · Medium`
- **Problem:** Every operation is per item. [SRC]
- **Solution:** Row checkboxes → "Download selected (ZIP)" and "Delete selected" (single POST with `ids[]`, each id scoped via `File::findById($id, $projectId)`).
- **Where:** `FileController`, `browse.php`

**E4 · Recover deleted files and folders ("Trash")** — `P1 · Medium`
- **Problem:** Files/folders are soft-deleted (`files.deleted_at`) but there is no UI or route to restore them [SRC routes in `Application::registerRoutes`]. A mis-click on a folder Delete is unrecoverable for users even though the data still exists.
- **Why it matters:** Accidental data loss is the #1 fear in collaboration tools; the data is already there.
- **Solution:** `/projects/{id}/trash` listing deleted top-level items (folders show contained count) with Restore (editor+) — restoring a folder restores descendants deleted at the same `deleted_at`. Handle name conflicts by suffixing " (restored)". Permanent purge after retention (H8).
- **Benefit:** Turns a scary action into a safe one.
- **Where:** `File` (new `restoreRecursive`, `findDeleted`), `FileController`, new template

**E5 · Version notes ("what changed")** — `P2 · Low`
- **Problem:** No way to say why a version exists. [SRC schema]
- **Solution:** Optional `note VARCHAR(500)` on upload/replace forms → `file_versions.note`; shown in history and activity.
- **Benefit:** The lightweight commit message — core differentiator (C2).
- **Where:** schema, `FileVersion::create`, upload/replace templates

**E6 · Move files/folders between folders** — `P2 · Medium`
- **Problem:** Only rename within the same folder [SRC `File::rename`]. Reorganising requires download + re-upload, losing history.
- **Solution:** "Move to…" with a folder picker; reuse the descendant-path update from `File::rename` (generalise to `File::move($id, $projectId, $newParentPath, $newName)`), with existence/conflict checks.
- **Benefit:** Reorganise without losing history.
- **Where:** `File`, `FileController`, browse template

**E7 · ZIP export improvements** — `P2 · Low–Medium`
- **Problem:** Whole-project only; current versions only; synchronous; empty folders omitted [SRC `downloadZip`].
- **Solution:** (a) export a single folder (`?path=`); (b) include empty folders (`addEmptyDir`); (c) later: export a checkpoint (O1). Size guard: refuse synchronous export above a configured size and explain (J5).
- **Where:** `FileController::downloadZip`

**E8 · Account self-service: change password, change name, password reset** — `P1 · Medium`
- **Problem:** No profile page, no password change, no reset [SRC routes]. A user who forgets their password is permanently locked out; an admin must edit the DB.
- **Solution:** (a) `/account` with name + change password (requires current password; regenerates session; invalidates other sessions via a `users.session_version` counter checked in `Auth::check`); (b) password reset via emailed single-use, hashed, 1-hour token (reuse `Invitation` token pattern) — requires mail (K2). If email isn't available, document an admin CLI `bin/reset-password.php`.
- **Benefit:** Baseline expectation for any account system.
- **Where:** `AuthController`, new `AccountController`, `User`, schema

**E9 · Project storage indicators → quotas** — `P1 · Low–Medium` (see I3)
- Storage usage is shown [SRC] but nothing enforces limits. Detailed in I3/H10.

**E10 · Notifications** — `P3 · Medium`
- **Problem:** No notification of invites, role changes, removals, or changes to files. [SRC]
- **Solution:** Phase 1 (with K2's mailer): email on invitation only. Phase 2: optional daily digest per project ("12 files changed by 3 people"). Avoid real-time push.
- **Where:** new `Mailer`, cron script

**E11 · Simplify: unify Upload-same-name and Replace** — `P1 · Low` (see H4)

---

## F. Backend Architecture Improvements

The architecture (front controller → regex router → controllers → static models → PHP templates) is appropriate and should be kept. The issues are local.

**F1 · Log every unhandled exception and every caught failure** — `P0 · Low`
- **Problem:** `Application::handleError` renders a 500 page but never logs [SRC]. Controllers catch exceptions and flash a generic message without logging (`upload`, `replace`, `restoreVersion`, `delete`, `downloadZip`) [SRC]. No `error_log` call exists anywhere in `app/`, `public/`, `config/`, `bin/` [RAN grep]. `catch (\Exception)` misses `\Error`/`TypeError` [SRC].
- **Why it matters:** In production every failure is invisible; you cannot debug users' "upload failed" reports or notice attacks/corruption.
- **Solution:** A tiny `App\Core\Logger` (append JSON lines to `LOG_PATH`, fall back to `error_log`) with request id, user id, route, exception class/message/file/line. Call it in `handleError` and all controller `catch` blocks. Change top-level catch to `\Throwable` (PHP 7.0+). Register `set_error_handler`/`register_shutdown_function` for fatals. Optionally adopt Monolog 1.x (2017-era) via Composer — but the hand-rolled 40-line logger is sufficient.
- **Benefit:** Operability; diagnosable incidents.
- **Where:** `app/Core/Application.php`, all controllers, `config/app.php`, `public/index.php`

**F2 · Centralise authorization in one helper** — `P2 · Low`
- **Problem:** Three variants of the same access check: `FileController::requireProjectAccess($id,$minRole)`, `CollaboratorController::requireProjectAccess($id,$requireOwner)`, and inline checks repeated five times in `ProjectController` [SRC]. CSRF-vs-login ordering also differs (Collaborator validates CSRF before login, so an expired session shows "Invalid security token" rather than a login redirect) [SRC].
- **Solution:** `App\Core\Access::project($projectId, $minRole)` returning `[$project, $role]`, used everywhere; standard order: login → project → role → CSRF.
- **Benefit:** One place to audit; consistent errors.
- **Where:** new `app/Core/Access.php`; three controllers

**F3 · Extract a `FileStorage` / `VersionService` from `FileController`** — `P2 · Medium`
- **Problem:** `FileController` (1,045 lines) mixes HTTP, validation, filesystem moves, hashing, transactions and auditing; `upload`, `replace` and `restoreVersion` each reimplement "make dir → random name → move/copy → hash → create version → update pointer → audit → commit/cleanup" [SRC].
- **Solution:** `app/Services/FileVersioning.php` with `storeNewVersion($projectId, $fileId|null, $folderPath, $name, $sourcePath, $isUpload, $userId, $note, $expectedVersionId=null)` and `app/Services/Storage.php` (path building, `isInside`, move/copy, hash, delete). Controllers keep only request parsing and responses. This is required groundwork for E1 (bulk upload) and H-series fixes.
- **Benefit:** One correct implementation of the most important logic; unit-testable without HTTP.
- **Where:** `FileController`, new `app/Services/`

**F4 · Make the router robust: HEAD support, 405, and positional args** — `P2 · Low`
- **Problem:** (a) `HEAD` requests never match `GET` routes → 404 [SRC `Router::dispatch` strict method equality]; uptime monitors and link checkers using HEAD will report the site down. (b) `call_user_func_array($handler, $params)` passes a **string-keyed** array: on PHP 8 these become *named arguments* (route placeholder names must equal parameter names), on PHP 7.x they are positional — two different behaviours across the supported runtimes [SRC]. (c) Wrong method returns 404 instead of 405.
- **Solution:** Treat HEAD as GET (and suppress body); `array_values($params)` before dispatch; return 405 with `Allow` header when the path matches another method.
- **Where:** `app/Core/Router.php`

**F5 · One environment loader** — `P2 · Low`
- **Problem:** Four `.env` parsers: phpdotenv (`public/index.php`), `Autoload.php`, `database/migrate.php`, `bin/purge-deleted.php` [SRC]. All but phpdotenv silently fall back to `.env.example` if `.env` is missing — production would run with placeholder credentials.
- **Solution:** One `bin/bootstrap.php` used by web and CLI; fail loudly if `.env` missing outside `APP_ENV=testing`.
- **Where:** `app/Core/Autoload.php`, `database/migrate.php`, `bin/purge-deleted.php`, `public/index.php`

**F6 · Set runtime defaults explicitly** — `P1 · Low`
- **Problem:** No `date_default_timezone_set` anywhere [RAN grep]. App writes timestamps with PHP `date()` while schema defaults use MySQL `CURRENT_TIMESTAMP` [SRC]; if PHP and MySQL time zones differ, `deleted_at` retention windows, invitation expiry and `timeAgo` drift. `display_errors`/`log_errors` depend on host `php.ini`.
- **Solution:** `APP_TIMEZONE` (default `UTC`) applied in bootstrap and `SET time_zone = '+00:00'` in the PDO init command; set `display_errors=0`, `log_errors=1` at bootstrap when not debug.
- **Where:** `public/index.php`, `app/Core/Database.php`, `config/app.php`

**F7 · Keep audit writes inside the business transaction where one exists** — `P3 · Low`
- **Problem:** Some audit logs are inside transactions (upload/replace/restore), others after the change (rename, delete, collaborator actions, project delete) [SRC]. A failing audit insert after a committed change yields a 500 despite success.
- **Solution:** Wrap state change + audit in one transaction consistently, or make audit failures non-fatal (log + continue). Pick one rule and document it.
- **Where:** controllers, `AuditEvent::log`

**F8 · Config consistency and validation** — `P2 · Low`
- **Problem:** Three divergent extension lists (`config/app.php` default lacks `mp3,mp4,wav`; `.env.example` has them; `isTextPreviewable` has others) [SRC]; `rate_limit.trusted_proxies` is read by `getClientIp()` but never defined in `config/app.php` [SRC]. `APP_URL` defaults to `http://localhost` and is used to build invitation links [SRC `url()`], so a misconfigured server issues broken invite links.
- **Solution:** Single source of truth for extension policy; add `TRUSTED_PROXIES` to config/.env.example; validate critical config at boot (`APP_URL` scheme/host, `STORAGE_PATH` writable and outside `public/`) and fail with a clear message.
- **Where:** `config/app.php`, `functions.php`, bootstrap

**F9 · Dependency hygiene for the dual-runtime goal** — `P2 · Low`
- **Problem:** `composer.lock` pins PHPUnit 9.6 (needs PHP ≥ 7.3), contradicting the PHP 7.1/7.2 target [SRC/REPORT]. `phpdotenv` 2.x is unmaintained (works). `phpunit.xml` uses the deprecated `<filter><whitelist>` schema [RAN warning].
- **Solution:** Keep runtime deps minimal (only phpdotenv — or drop it in favour of the in-repo loader after F5). For tests, document two paths: PHP ≥ 7.3 → PHPUnit 9.6 (current lock); PHP 7.1/7.2 → `tests/run_tests.php` (already dependency-free). Migrate `phpunit.xml` to the 9.x `<coverage>` schema.
- **Where:** `composer.json`, `phpunit.xml`, README

**F10 · Request-scoped "expired session on POST" handling** — `P2 · Low`
- **Problem:** `Auth::requireLogin` stores `REQUEST_URI` as `intended_url` regardless of method [SRC]. If a session expires and the user submits an upload, after login they are redirected via GET to `/projects/5/files/upload` → 404, and the upload is lost.
- **Solution:** Only store `intended_url` for GET; for POST, store the Referer path (validated by `safeRedirectPath`) and flash "Your session expired; please retry".
- **Where:** `app/Core/Auth.php`

---

## G. Database Improvements

**G1 · Real migration system; fix the broken migration path** — `P0 · Medium`
- **Problem:** [SRC]
  - `database/migrate.php` executes `schema.sql`, which hardcodes `CREATE DATABASE project_workspace; USE project_workspace;` — `DB_NAME` from `.env` is ignored.
  - `CREATE TABLE` without `IF NOT EXISTS` → re-running fails.
  - `migrations/002_audit_remediation.sql` is never executed by anything, and cannot run against a database created from the current `schema.sql` (it adds `expires_at`/`revoked_at` that already exist and drops `idx_file_version`, which doesn't exist).
  - No record of which schema version a database is at.
- **Why it matters:** The first schema change after go-live has no safe path; operators will hand-edit production. This is the most likely route to accidental data loss.
- **Solution:** `schema_migrations(version VARCHAR(50) PRIMARY KEY, applied_at DATETIME)`. Convert current `schema.sql` into `migrations/001_baseline.sql` (no `CREATE DATABASE`/`USE`); mark `002` as a legacy-upgrade script (or delete it and record the baseline as already including it). `migrate.php` applies unapplied files in order, each in a transaction where DDL allows, using `DB_NAME`. Document "run migrations with a privileged account" (the app user correctly has only DML grants [SRC `deploy/mysql-restricted-user.sql`]).
- **Benefit:** Safe, repeatable schema evolution.
- **Where:** `database/`, README, `DEPLOYMENT_REPORT.md`

**G2 · Enforce uniqueness of live names in a folder** — `P0 · Medium`
- **Problem:** No unique constraint on `(project_id, folder_path, filename)` among non-deleted rows [SRC schema]. Uniqueness relies on `existsInFolder`/`findByNameInFolderForUpdate` checks; for a *new* name there is no row to lock, so two concurrent uploads of the same new filename can both insert (or, under InnoDB gap locking, one deadlocks and fails) [INF]. `createFolder` and `rename` have the same check-then-insert pattern without locking [SRC].
- **Why it matters:** Duplicate logical files split version history and make "which is current?" ambiguous.
- **Solution:** MySQL 5.7 has no partial indexes; use a generated column: `live_key VARCHAR(64) AS (IF(deleted_at IS NULL, SHA2(CONCAT(project_id,'/',folder_path,'/',filename),256), NULL)) STORED` + `UNIQUE KEY uk_live_name (live_key)` (NULLs don't collide). Catch the duplicate-key error (`23000`) and convert it into "a file with that name already exists / was just uploaded — retry to add a new version". Remember `utf8mb4_unicode_ci` makes `Report.pdf` = `report.pdf` in comparisons — decide whether names are case-insensitive (recommended: yes, matches Windows/macOS users) and make SHA2 input `LOWER()` accordingly.
- **Benefit:** Integrity enforced by the database, not by luck.
- **Where:** schema/migration, `File::createFile/createFolder/rename`, `FileController::upload`

**G3 · Folder existence integrity** — `P0 · Low`
- **Problem:** `upload` and `createFolder` accept any sanitized `folder_path` without checking that the parent folder exists [SRC `FileController::upload`, `createFolder`]. A crafted POST (or a stale browser tab after a folder was deleted) creates files in a path nobody can browse to; they appear only in search and in ZIP exports.
- **Solution:** Before insert, verify every ancestor exists as a live folder (`File::folderExists($projectId, $path)`), inside the same transaction; for bulk/folder upload (E1), create missing ancestors explicitly. Long term (P3) consider `parent_id` instead of string paths, but not required now.
- **Where:** `File`, `FileController::upload/createFolder`

**G4 · Index review** — `P2 · Low`
- **Problem/Solution:** [SRC schema]
  - `audit_events`: add composite `(project_id, created_at, id)` to serve `getForProject`'s `WHERE project_id ORDER BY created_at DESC, id DESC` without filesort.
  - `files`: the hot lookups are `(project_id, folder_path, filename, deleted_at)`; the existing `idx_project_folder(project_id, folder_path(191))` is acceptable; G2's unique key will cover name lookups.
  - `invitations`: `isPending` filters `(project_id, email)` — add composite `(project_id, email)`.
  - `rate_limits`: `(ip_address, action, window_start)` composite instead of separate indexes.
- **Where:** migration

**G5 · Retention for `audit_events` and `rate_limits`** — `P2 · Low`
- **Problem:** `audit_events` grows forever and has no FK to projects, so rows (with filenames, emails, IPs) survive project purge [SRC schema, `bin/purge-deleted.php`]. `rate_limits` is pruned only as a side effect of `RateLimiter::check` [SRC].
- **Solution:** Purge script also deletes audit rows of purged projects (or anonymises IP/metadata); configurable `AUDIT_RETENTION_DAYS` for IP addresses; nightly `DELETE FROM rate_limits WHERE window_start < NOW() - INTERVAL 1 DAY`.
- **Where:** `bin/purge-deleted.php`, new maintenance script

**G6 · Version metadata columns** — `P2 · Low`
- **Problem:** Can't record notes or restore provenance [SRC schema].
- **Solution:** `file_versions.note VARCHAR(500) NULL`, `restored_from_version_id INT UNSIGNED NULL` (FK to `file_versions.id` ON DELETE SET NULL). Store `files.deleted_by` for Trash UI (E4).
- **Where:** migration, `FileVersion::create`

**G7 · Membership integrity: exactly one owner, and owner matches `projects.owner_id`** — `P2 · Low`
- **Problem:** Ownership exists in two places (`projects.owner_id` and `project_members.role='owner'`) with no constraint keeping them aligned [SRC]. Today only `Project::create` writes both; ownership transfer (K5) will need to update both atomically.
- **Solution:** Treat `project_members` as the source of truth for authorization (already the case) and keep `owner_id` only for restore/purge queries, updating both in one transaction in any future transfer. Add a consistency check to the test suite.
- **Where:** `Project`, `ProjectMember`

**G8 · Cached storage counters** — `P3 · Low`
- **Problem:** `Project::getStorageUsage` runs two aggregate joins on every file-browser, activity and settings page view [SRC].
- **Solution:** Maintain `projects.active_bytes`, `projects.total_bytes` in the same transaction as version creation/deletion; nightly recompute to self-heal. Only when needed (J-section, ~1,000+ users).
- **Where:** `Project`, version service

---

## H. File Storage & Versioning Improvements

Lifecycle review (all [SRC] in `FileController` unless noted):

| Stage | Current | Assessment |
|---|---|---|
| Upload validation | error code, `is_uploaded_file`, size, ext allow/blocklist, `finfo`, exec/PHP-content checks, image/PDF consistency | Good; rejects extensionless (E2) |
| Storage | `STORAGE/{project}/{32 hex}` via `move_uploaded_file` inside a transaction holding the file row lock | Good |
| Metadata | version row, SHA-256 of stored bytes, `MAX+1` version under unique key | Good |
| Replace | expected-version token + `FOR UPDATE` | Good |
| Same-name Upload | auto new version, **no** expected-version token | Gap (H4) |
| Download | path confinement + headers; **SHA not verified** | Gap (H7) |
| Preview | first 1 MB for text; image via download URL | OK |
| Rename | updates `files.filename`; versions keep `original_filename` | Gap (H3) |
| Delete | soft delete (recursive) | No recovery UI (E4), no payload cleanup (H8) |
| Restore | verify SHA → copy payload → new version | Good; duplicates bytes (H6) |
| ZIP | temp file, current versions, synchronous | OK for small projects (J5) |
| Purge | projects only, DB first then disk | Good order; no file-level purge, no orphan sweep (H8) |

**H1 · Make PHP upload limits explicit and handle oversized POSTs** — `P0 · Low`
- **Problem:** `MAX_UPLOAD_SIZE` defaults to 50 MB [SRC config], but PHP defaults are `upload_max_filesize=2M`, `post_max_size=8M`; README and deploy docs never mention them [SRC]. When a request exceeds `post_max_size`, PHP empties `$_POST` and `$_FILES`, so `CSRF::validateOrFail()` fails and the user sees **"Invalid security token. Please go back and try again."** [INF — standard PHP behaviour]. Between 2 MB and 8 MB the user gets "File upload failed (code 1)" [SRC message format].
- **Why it matters:** On a default host, any file over 2 MB fails with a confusing or misleading message — the product appears broken.
- **Solution:** (a) Document required `php.ini` values (`upload_max_filesize`, `post_max_size` ≥ max + overhead, `max_execution_time`, `max_input_time`, `memory_limit`); (b) at boot compute the effective limit `min(MAX_UPLOAD_SIZE, upload_max_filesize, post_max_size)` and show *that* in the UI; (c) before CSRF validation on upload routes, detect `empty($_POST) && $_SERVER['CONTENT_LENGTH'] > post_max_size` and flash "File is larger than the server limit (X MB)"; (d) map `UPLOAD_ERR_*` codes to human messages; (e) client-side size check in `app.js` before submit.
- **Where:** `FileController::upload/replace`, `config/app.php`, `app.js`, README, deploy docs

**H2 · Folder existence checks** — `P0` — see **G3**.

**H3 · Decide and fix download-name semantics after rename/replace** — `P1 · Low`
- **Problem:** `download()` uses `$version['original_filename']` [SRC]. After renaming `draft.docx` → `final.docx`, Download still yields `draft.docx`. Replacing `notes.txt` with an upload named `notes_v2.txt` keeps the logical name `notes.txt` but downloads as `notes_v2.txt`. Preview type detection also uses the version's extension, while the list icon uses the logical name [SRC `preview` vs `browse.php`].
- **Solution:** Current download → logical `files.filename`; historical version download → `{logical-basename}-v{n}.{ext}` (already done for versions [SRC `downloadVersion`]); keep `original_filename` purely as provenance shown in history ("uploaded as notes_v2.txt"). Warn when a replacement changes extension.
- **Where:** `FileController::download/preview`, `files/history.php`

**H4 · One safe "upload a new version" path** — `P1 · Low`
- **Problem:** Replace requires `expected_version_id`; same-name Upload silently creates v(n+1) over whatever a colleague just uploaded [SRC]. The upload modal advertises this ("Uploading a file with the same name will automatically create a new version") [SRC `browse.php:280`] — but the uploader doesn't know whether they are building on the latest version.
- **Solution:** When an upload name collides, the server responds with a confirmation step ("`report.pdf` already exists (v4 by Asha, 10 min ago). Upload as v5?") carrying `expected_version_id`; on mismatch, the same conflict message as Replace. For bulk upload (E1), show a summary of collisions before committing.
- **Benefit:** No silent lost updates; one mental model.
- **Where:** `FileController::upload`, templates

**H5 · Idempotency guard against double-submit duplicates** — `P2 · Low`
- **Problem:** A double-click on Upload creates two identical versions [INF from SRC: no dedupe or token].
- **Solution:** Hidden one-time `upload_token` per rendered form stored in session; reject reuse. Additionally, if the new SHA-256 equals the current version's SHA, skip creating a version and flash "No changes — identical to current version" (cheap, and also prevents noise).
- **Where:** `FileController::upload/replace`, templates

**H6 · Content-addressed deduplication of payloads** — `P3 · Medium`
- **Problem:** Restore copies the payload [SRC `restoreVersion` `copy()`]; identical re-uploads store duplicate bytes.
- **Solution:** Store payloads at `STORAGE/{project}/{sha256[0:2]}/{sha256}`; version rows reference the hash; refcount via `SELECT COUNT(*)` at purge time. Keep per-project directories to preserve isolation and the simple project purge. **Not needed for MVP**; do it when storage cost matters.
- **Where:** storage service (F3), purge script, migration to backfill

**H7 · Verify integrity on read and periodically** — `P2 · Low`
- **Problem:** SHA-256 is verified only on restore [SRC]. Bit rot, partial writes or a bad backup restore are never detected on download or ZIP.
- **Solution:** `bin/verify-storage.php` (cron, weekly): for each version, check file exists, size matches, SHA matches; report missing/corrupt; also find **orphan files** on disk with no version row. Optionally verify on download for files < N MB.
- **Where:** new script, `FileVersion`

**H8 · File-level purge and orphan cleanup** — `P1 · Medium`
- **Problem:** Payloads of deleted files are never removed; only whole projects are purged [SRC `bin/purge-deleted.php`]. A crash between `move_uploaded_file` and `commit` (timeout, fatal) leaves an orphan payload with no row [INF]; nothing sweeps them.
- **Solution:** Extend purge: files with `deleted_at` older than retention → delete version rows + payloads (DB first, then disk, as already done for projects). Orphan sweep: payload files older than 24 h with no `file_versions.storage_path` reference → delete (or quarantine). Optional version-retention policy per project ("keep last N versions / versions newer than X days") as P3.
- **Where:** `bin/purge-deleted.php`, new sweep

**H9 · Restore provenance in data, not only audit** — `P2 · Low` — see **G6/D16**.

**H10 · Quotas** — `P1 · Low–Medium`
- **Problem:** No per-project or per-user storage limit; no upload rate limit [SRC]. Any registered user can upload unlimited 50 MB files.
- **Solution:** `PROJECT_QUOTA_BYTES` and `USER_QUOTA_BYTES` (owner-attributed, including history) checked in the version service before moving the payload; storage bar on Settings/browse showing usage vs quota; global free-disk check (`disk_free_space`) refusing uploads below a safety margin.
- **Where:** version service, `Project::getStorageUsage`, config

**H11 · Large and interrupted uploads** — `P3 · High`
- **Problem:** Single-request uploads only; a dropped connection restarts from zero.
- **Solution:** For MVP: raise limits sensibly (H1) and show progress (D3). Resumable/chunked uploads (e.g. Resumable.js, 2017-era, with server-side chunk assembly) only if real users regularly move >100 MB files. Don't build speculatively.
- **Where:** future

---

## I. Security & Privacy Findings

### Verified strengths (no vulnerability found) [SRC; several also [RAN] via tests]

- **SQL injection:** all queries use prepared statements; dynamic SQL is limited to constants (`forUpdateClause()`) and bound `LIMIT` (`AuditEvent::getForProject`).
- **XSS:** templates consistently use `e()`; unescaped `<?=` outputs are server-controlled constants/counts (grep [RAN]); flash messages escaped in layout; activity metadata escaped.
- **CSRF:** every POST route calls `CSRF::validateOrFail()`; tokens compared with `hash_equals`; SameSite=Lax cookie as defence in depth.
- **IDOR:** files scoped by `(id, project_id)`, versions by `(id, file_id)`, members and invitations checked against project.
- **Path traversal:** payload paths are server-generated random names; reads go through `isPathInsideStorage()` with `realpath`; ZIP entry names pass through `sanitizePath`/`sanitizeFilename`.
- **Open redirect:** `safeRedirectPath()` rejects absolute and protocol-relative URLs.
- **Invitation tokens:** 256-bit random, stored as SHA-256, single-use in a locked transaction, email-bound, expiring, revocable.
- **Upload execution:** storage outside web root plus `storage/.htaccess` `Require all denied` and `engine off`; downloads as `attachment` with `nosniff`; CSP sandbox for SVG/HTML.

### Findings

Severity reflects a public internet deployment.

**I1 · Login throttle resets on any successful login from the same IP** — `Medium · P1 · Low`
- **Component:** `AuthController::login` → `RateLimiter::clear('login')` [SRC]
- **Exploit scenario:** An attacker registers their own account. They submit 4 password guesses for the victim, then log in successfully to their own account, which deletes all `login` rate-limit rows for their IP, and repeat. The 5-per-15-minutes limit becomes effectively unlimited (bounded only by bcrypt cost and request rate).
- **Remediation:** Never clear on success, or clear only rows keyed to that *account*. Add a per-account limiter keyed by normalized email (e.g. 10 failures/hour) in addition to per-IP; record failures only (not every attempt) for the account key; log failed logins (F1).
- **Status:** Confirmed by code reading; not exploited in a test.

**I2 · No storage quota or upload rate limit (resource exhaustion)** — `Medium · P1 · Low–Medium`
- **Component:** `FileController::upload/replace`, open `AuthController::register` [SRC]
- **Exploit scenario:** Anyone can register (5/hour/IP), create a project and upload 50 MB files in a loop until the disk is full. A full disk then breaks uploads, sessions (file-based) and potentially MySQL for every user.
- **Remediation:** Quotas + free-disk guard (H10); per-user upload rate limit via the existing `RateLimiter`; optional `REGISTRATION_MODE=open|invite_only|closed` (default `invite_only` for self-hosted).
- **Status:** Confirmed absence of controls.

**I3 · Account and email enumeration** — `Low · P2 · Low`
- **Component:** `AuthController::register` ("An account with this email already exists"); `CollaboratorController::invite` ("No registered user found…", owner-only); `Auth::attempt` skips `password_verify` for unknown emails (timing) [SRC; timing is INF].
- **Exploit scenario:** Confirm whether a person has an account; target phishing.
- **Remediation:** Run a dummy `password_verify` for unknown users; in invite, accept any email (K1 makes this natural); in register, generic message acceptable if email verification exists — otherwise accept the trade-off and rely on rate limits. Document the choice.

**I4 · No password reset, change, or session revocation** — `Medium (account security) · P1 · Medium`
- **Component:** routes in `Application::registerRoutes`; `Auth` [SRC]
- **Exploit scenario:** A user whose password is phished cannot change it; there is no "log out other sessions"; a stolen session cookie stays valid while active (idle timeout only, no absolute lifetime).
- **Remediation:** E8 (change password + `session_version`), absolute session lifetime (e.g. 7 days, `SESSION_ABSOLUTE_LIFETIME`), `password_needs_rehash` on login.

**I5 · Exceptions and security events are not logged** — `Medium (detection) · P0 · Low`
- **Component:** `Application::handleError`, controllers [SRC]; failed logins not audited (only `user.login` success) [SRC].
- **Scenario:** Brute force, CSRF failures, permission denials and storage errors leave no trace.
- **Remediation:** F1, plus audit/log `auth.failed`, `csrf.failed`, `access.denied` (rate-limited logging).

**I6 · `.htaccess` misconfiguration hazards** — `Low · P1 · Low`
- **Component:** `public/.htaccess` [SRC]
- **Issue:** `php_flag engine on` under the comment "Prevent PHP execution of uploaded files" — the directive does the opposite of the comment, is unnecessary, and causes HTTP 500 on any Apache not using `mod_php` (PHP-FPM/CGI) [INF]. `X-XSS-Protection` is obsolete. No `Content-Security-Policy` for app pages.
- **Remediation:** Remove `php_flag` from `public/.htaccess`; add a conservative CSP compatible with the CDNs (`default-src 'self'; script-src 'self' code.jquery.com cdnjs.cloudflare.com stackpath.bootstrapcdn.com; style-src 'self' stackpath.bootstrapcdn.com 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'self'; form-action 'self'`) — first in `Content-Security-Policy-Report-Only`. Consider self-hosting the four CDN assets (removes third-party dependency and simplifies CSP).

**I7 · `X-Forwarded-Proto` and `X-Forwarded-For` trust model is incomplete** — `Low · P2 · Low`
- **Component:** `Session::isHttps` trusts `X-Forwarded-Proto` from any client; `getClientIp` reads an undefined `rate_limit.trusted_proxies` [SRC].
- **Impact:** A client can force `Secure` cookie flag on plain HTTP (harmless-ish: cookie then isn't sent → login loop). Behind a real reverse proxy, every client shares the proxy IP for rate limiting → one attacker can lock out all logins.
- **Remediation:** `TRUSTED_PROXIES` config used by both functions; prefer `SESSION_SECURE=true` in production (already in `deploy/.env.production.example` [SRC]).

**I8 · Invitation token exposure surfaces** — `Low · P3 · Low`
- **Component:** raw token in URL path `/invitations/{token}` (Apache access logs, browser history) and in the session (`new_invite_link`) [SRC].
- **Mitigations present:** single-use, email-bound, expiring, revocable, `Referrer-Policy: strict-origin-when-cross-origin`.
- **Remediation:** Accept as designed; optionally exclude `/invitations/` paths from access logs or log only the path prefix.

**I9 · Collaborator emails visible to all roles** — `Low (privacy) · P2 · Low`
- **Component:** `CollaboratorController::index` renders the member list for viewers; `templates/collaborators/index.php:91` prints `e($member['email'])` [SRC].
- **Impact:** Any viewer (e.g., an external client given read access) sees every member's email.
- **Remediation:** Product decision; recommended: viewers see names only; editors/owners see emails.

**I10 · Backup script hardening** — `Low · P2 · Low`
- **Component:** `deploy/backup.sh` [SRC]
- **Issues:** `source .env` executes the file as shell (a value containing `$(...)` or backticks runs as code; unquoted values with spaces/`#` break); `-p"${DB_PASS}"` exposes the password in `ps` output; backups are unencrypted and stored on the same host as the data; DB dump and storage tar are taken at different moments (see M6).
- **Remediation:** Parse `.env` with `grep`/`cut` or use a `~/.my.cnf`/`--defaults-extra-file` with mode 600; encrypt archives (`gpg --symmetric` or `age`) and copy offsite (`rsync`/`rclone` to another host/bucket).

**I11 · Privacy lifecycle** — `Low · P2 · Medium`
- **Component:** no account deletion/export; audit rows keep IP addresses indefinitely and survive project purge [SRC].
- **Remediation:** Account deletion flow (transfer or delete owned projects first; anonymise audit `user_id`/IP); IP retention window (G5); a short `PRIVACY.md` stating what is stored and for how long.

**I12 · Password policy edge cases** — `Low · P3 · Low`
- **Component:** `AuthController::register` (min 8, no max); bcrypt truncates at 72 bytes [SRC/INF].
- **Remediation:** Max 72 bytes or pre-hash consistently (be careful: changing scheme requires rehash on login); optional check against a small common-password list.

**I13 · Hosted file content risk** — `Info · P3 · Low`
- **Component:** allowlist includes `php`, `sh`, `bat`, `html`, `svg`, `zip` [SRC `.env.example`].
- **Note:** Not executable on the server and served as attachments — no vulnerability. But a public instance can be used to distribute malware to collaborators. For public SaaS, consider ClamAV scanning on upload (P3); for self-hosted, document the policy.

### Things I specifically did **not** find
No stored or reflected XSS, no SQLi, no IDOR, no CSRF-unprotected state change, no path traversal, no direct storage exposure (Apache config per [REPORT]), no ZIP-slip on export (the app never extracts archives). Do not let the I-list above suggest the codebase is insecure — it isn't; these are the remaining gaps.

---

## J. Performance & Scalability Improvements

### Behaviour by stage (single server, current architecture)

| Users | Expected behaviour | First bottleneck | Simplest fix |
|---|---|---|---|
| **10** | Fine | PHP upload limits (H1), synchronous ZIP for big projects | Configure php.ini; document |
| **100** | Fine on a 2 vCPU / 4 GB VM | Disk growth without quotas; Apache workers tied up by large downloads/ZIPs; folders with 1,000+ entries render slowly (no pagination) | Quotas (H10); `X-Sendfile` (J2); pagination (J3) |
| **1,000** | Fine for metadata; storage and long transfers dominate | ZIP generation in-request (time/disk); `getStorageUsage` aggregates on every page; `rate_limits` DELETE on every login check; audit table size | Async ZIP (J5); cached counters (G8); maintenance cron (G5); composite indexes (G4) |
| **10,000** | Needs deliberate ops, still one app server + one DB is plausible | Single disk capacity/backup time; file-based sessions if you add a 2nd web node; backup windows | Separate DB host; storage on a dedicated volume with snapshots; DB-backed sessions only if horizontally scaling; consider object storage behind the F3 storage interface |

Do **not** introduce queues, caches (Redis), CDNs or microservices before the 1,000-user stage; MySQL + filesystem + cron is enough.

**J1 · PHP-FPM + Apache event MPM (or mod_php prefork sized correctly)** — `P2 · Low`
- **Problem:** Every long download/ZIP holds a PHP worker for the whole transfer via `readfile()` [SRC `sendFileDownload`]. With prefork + mod_php, ~20–50 slow downloads exhaust workers.
- **Solution:** Production: Apache 2.4 event MPM + PHP-FPM (requires removing `php_flag` from `.htaccess`, I6), plus J2.
- **Where:** deploy docs, `public/.htaccess`

**J2 · Offload file transfer with `X-Sendfile`** — `P2 · Low`
- **Problem:** PHP streams every byte.
- **Solution:** After the authorization check, emit `X-Sendfile: /path` (Apache `mod_xsendfile`, 2010s-era) when `DOWNLOAD_ACCEL=xsendfile`; fall back to `readfile`. Range requests then work for free (resume large downloads, video seeking).
- **Where:** `FileController::sendFileDownload`, config

**J3 · Paginate folder listings, search and activity** — `P2 · Low`
- **Problem:** `File::findInProject` and `getAllInProject` are unbounded; activity capped at 50 without paging [SRC].
- **Solution:** `LIMIT/OFFSET` (or keyset on `filename`) with 200 items per page in browse; keyset paging in activity.
- **Where:** `File`, `AuditEvent`, templates

**J4 · Folder rename: one UPDATE instead of N** — `P3 · Low`
- **Problem:** `File::rename` updates each descendant in a PHP loop [SRC].
- **Solution:** Single `UPDATE files SET folder_path = CONCAT(:new, SUBSTRING(folder_path, :len+1)) WHERE project_id=:p AND (folder_path=:old OR folder_path LIKE :old_like)`.
- **Where:** `File::rename`

**J5 · ZIP export guardrails, then async** — `P2 · Low` (guardrails) / `P3 · Medium` (async)
- **Problem:** ZIP built synchronously in `sys_get_temp_dir()` [SRC]; large projects hit `max_execution_time` and fill `/tmp`; repeated clicks multiply load.
- **Solution:** MVP: refuse > `ZIP_SYNC_MAX_BYTES` with a clear message, `set_time_limit` proportional, use a configured temp dir on the data volume, one export per user at a time. Later: `exports` table + cron worker builds the ZIP and the user downloads it from a "Ready" link (retained 24 h).
- **Where:** `FileController::downloadZip`, cron

**J6 · Session storage** — `P3 · Low`
- **Problem:** Default file sessions in a shared temp dir [INF]; on shared hosting this is also a confidentiality risk.
- **Solution:** Set `session.save_path` to a private directory now; move to a DB session handler only when adding a second web server.

---

## K. Collaboration Improvements

The collaboration model (three roles, owner-managed) is the right level of simplicity. The flows around it are what fail.

**K1 · Invite anyone by email, registered or not** — `P1 · Medium`
- **Problem:** `CollaboratorController::invite` rejects emails that have no account ("No registered user found…") [SRC]. The owner must ask the person to register first, then come back and invite them.
- **Why it matters:** This is the core promise ("Add your people") and the moment new users are acquired.
- **Solution:** Create the invitation regardless. The invitation page, when the visitor is logged out, offers "Sign in" or "Create account" with the email pre-filled and locked; after registration, land back on the invitation (K3). Keep the email binding as is.
- **Where:** `CollaboratorController::invite/showInvitation`, `AuthController::register`, templates

**K2 · Optional email delivery of invitations** — `P1 · Medium`
- **Problem:** No mailer; the owner copies a once-shown link [SRC]. If they navigate away before copying, they must revoke and re-invite (the raw token is unrecoverable by design).
- **Solution:** `MAIL_DRIVER=none|mail|smtp` — PHPMailer 6 (2017) via Composer for SMTP; send the invitation email when configured; keep the copyable link as fallback. Add "Resend invitation" (creates a new token, revokes the old one) so the lost-link case has a one-click fix even without email.
- **Where:** new `app/Core/Mailer.php`, `CollaboratorController`, config

**K3 · Preserve invitation context through registration** — `P1 · Low`
- **Problem:** `AuthController::register` always redirects to `/projects`, ignoring `intended_url` [SRC]; an invitee who creates an account from the invite link loses it.
- **Solution:** Use `safeRedirectPath(Session::flash('intended_url'))` after successful registration, exactly as `login()` does.
- **Where:** `AuthController::register`

**K4 · "Leave project" for editors and viewers** — `P2 · Low`
- **Problem:** Only the owner can remove members [SRC]; no self-removal exists [RAN grep "leave"].
- **Solution:** `POST /projects/{id}/leave` for non-owners (CSRF, audit `collaborator.leave`).
- **Where:** `CollaboratorController`, collaborators template

**K5 · Ownership transfer** — `P2 · Medium`
- **Problem:** Owner is permanent [SRC `ProjectMember::updateRole` forbids owner]. If the owner leaves the organisation or wants to delete their account, the project is stuck.
- **Solution:** Owner selects an existing editor → confirm with password → transaction swaps roles in `project_members` and updates `projects.owner_id` (G7) → audit.
- **Where:** `CollaboratorController`, `Project`, `ProjectMember`

**K6 · Permission clarity in the UI** — `P2 · Low`
- **Problem:** Role meaning is explained only on the invitation page [SRC `collaborators/invitation.php:34`]. Viewers see disabled-by-omission UIs without knowing why.
- **Solution:** A small "What can each role do?" popover on the collaborators page and the role badge; on viewer pages a muted line "You have view-only access".
- **Where:** templates

**K7 · Concurrent modification awareness** — `P2 · Low`
- **Problem:** Conflicts are detected only on Replace (H4 extends it). Nobody knows someone else is about to change a file.
- **Solution:** Keep it simple: show "Last changed by X, N minutes ago" on preview/replace modal (data already available). Optional advisory lock ("I'm editing this — Asha, since 10:42", auto-expire 2 h) is P3 and only if users ask for it.
- **Where:** preview template, `FileVersion`

**K8 · Role upgrade via invitation for existing members** — `P3 · Low`
- **Problem:** `Invitation::accept` silently ignores the invited role when the user is already a member [SRC]. (Invite already blocks existing members, so this arises only in edge cases such as re-invites after concurrent membership changes.)
- **Solution:** Return a clear message, or apply the higher role.
- **Where:** `Invitation::accept`

**K9 · Notifications** — `P3` — see **E10**.

---

## L. Testing & Quality Assurance

### Current state
- `tests/run_tests.php`: 18 dependency-free cases on SQLite (unit + model-level integration) — **[RAN] PASS**.
- PHPUnit: 4 + 8 unit tests, 5 feature tests on SQLite — **[RAN] PASS**.
- `tests/e2e_http_test.php` (17 HTTP cases) and `tests/apache_https_verify.php` (10) against a live server + MariaDB — **[REPORT] PASS**, not re-run.
- No CI configuration exists (no git repository either) [RAN].

### Gaps

**L1 · Continuous integration** — `P1 · Low`
- **Problem:** Results depend on someone running scripts on one Windows/XAMPP machine; the stale `.phpunit.result.cache` shows that state drifts [SRC].
- **Solution:** Put the project in git; add CI (GitHub Actions/GitLab CI) with a matrix: PHP 7.1 & 7.2 (`php -l` + `tests/run_tests.php`), PHP 8.2/8.3 (+ PHPUnit + E2E against a MySQL 5.7 and MariaDB 10.6 service container). This also closes the PHP 7.1/7.2 verification gap cheaply.
- **Where:** new CI file, README

**L2 · Real concurrency tests against MySQL** — `P1 · Medium`
- **Problem:** `Database::forUpdateClause()` returns `''` on SQLite [SRC], so the SQLite "concurrent replacement" tests validate logic with a stale token, not locking. The E2E conflict case is also sequential (stale `expected_version_id`) [SRC `e2e_http_test.php:527-537`]. Same-new-name concurrent uploads (G2) are untested.
- **Solution:** E2E using `curl_multi` to fire N parallel uploads/replaces of the same file and assert: version numbers contiguous, exactly one live row per name, no orphan payloads.
- **Where:** `tests/e2e_http_test.php`

**L3 · Controller-level permission matrix test** — `P1 · Medium`
- **Problem:** Model tests bypass controllers; RBAC on routes is only covered by the E2E script.
- **Solution:** A table-driven test enumerating **every route** × {anonymous, outsider, viewer, editor, owner} × {expected status}; fails automatically when a new route is added without a policy entry.
- **Where:** new test using `tests/http_router.php` (PHP built-in server) in CI

**L4 · Regression tests for every finding in this audit** — `P1 · Low`
- Upload into non-existent folder (G3); extensionless upload (E2); oversized POST message (H1); rename → download name (H3); double-submit (H5); login-limiter reset (I1); register redirect to invitation (K3); HEAD request (F4); restore of deleted files (E4, when built).

**L5 · Browser smoke tests** — `P2 · Medium`
- **Problem:** No JS/browser coverage; D1/D2 class bugs are invisible to PHP tests.
- **Solution:** A handful of Playwright (or 2018-era Selenium/Nightwatch, if historical fidelity matters for tooling — it needn't) scripts: login, upload via click, upload via drop, rename modal, delete confirm, role change, mobile viewport screenshot.
- **Where:** `tests/browser/`

**L6 · Migration tests** — `P1 · Low`
- After G1: CI creates an empty DB, runs all migrations, then runs the suite; and runs migrations twice to prove idempotency.

**L7 · Single source for test schema** — `P2 · Low`
- **Problem:** `tests/TestDatabase.php` hand-copies the schema for SQLite [SRC]; it already differs (e.g. `role VARCHAR` vs `ENUM`).
- **Solution:** Run integration tests against MySQL in CI from the real migrations; keep SQLite only for fast local unit runs, or generate the SQLite schema from a minimal portable DDL.

**L8 · Backup/restore drill as a scheduled check** — `P2 · Low`
- The drill was done once [REPORT]; make `tests/apache_https_verify.php`'s DR portion runnable against staging monthly.

---

## M. Deployment & Operations

### Recommended early-stage architecture

```
            Internet
               │ 443 (Let's Encrypt), 80 → 301
        ┌──────▼───────────────────────────┐
        │ One VM (2 vCPU / 4 GB), Ubuntu LTS│
        │ Apache 2.4 event MPM + PHP-FPM 8.2/8.3
        │ mod_xsendfile (J2)               │
        │ /var/www/pw/releases/<ts> → current (symlink)
        │ /var/lib/pw/storage   (separate volume, snapshots)
        │ /var/log/pw/app.log   (logrotate)
        │ MySQL 8.0 or MariaDB 10.11 (local, bound to 127.0.0.1)
        │ cron: purge, sweep, verify, backup, rate-limit cleanup
        └──────┬───────────────────────────┘
               │ nightly encrypted backup (DB + storage)
               ▼
        Offsite storage (another provider/bucket)
```

Historical fidelity is preserved in code (PHP 7.1-compatible, Bootstrap 4, jQuery 3); the *runtime* is current and supported, as the existing reports already recommend.

**M1 · Release process with rollback** — `P1 · Low`
- **Problem:** Deployment instructions copy files into one directory [SRC `DEPLOYMENT_REPORT.md`]; no rollback path; not a git repo.
- **Solution:** `git archive` → `releases/<timestamp>` → `composer install --no-dev` → run migrations (G1) → switch `current` symlink → reload PHP-FPM. Rollback = re-point symlink (only if the migration was backward-compatible — adopt "expand, then contract" migrations). `.env` and storage live outside releases.
- **Where:** new `deploy/release.sh`, docs

**M2 · PHP runtime configuration file** — `P1 · Low`
- **Problem:** Required php.ini settings are undocumented (H1, F6); `public/.htaccess` relies on mod_php (I6).
- **Solution:** Ship `deploy/php-production.ini` (`upload_max_filesize`, `post_max_size`, `max_execution_time`, `memory_limit`, `expose_php=Off`, `display_errors=Off`, `log_errors=On`, `session.save_path`, `date.timezone=UTC`, `extension=zip`).
- **Where:** `deploy/`

**M3 · Logging and log rotation** — `P0 · Low` (with F1)
- App log + Apache logs under `/var/log/pw/`, `logrotate` daily/14 days, compress.

**M4 · Minimal monitoring** — `P1 · Low`
- **Solution:** `GET /health` (no auth; checks DB `SELECT 1`, storage writable, free disk > threshold; returns 200/503 without details) + an external uptime monitor; cron emails on non-zero exit of purge/backup/verify scripts; disk-usage alert at 80%. (Note F4: monitors using HEAD currently get 404.)
- **Where:** router, new tiny controller, cron wrappers

**M5 · Cron set** — `P1 · Low`
- `purge-deleted.php` (daily), orphan sweep (daily, H8), `verify-storage.php` (weekly, H7), `rate_limits`/audit retention (daily, G5), `backup.sh` (daily). Each logs and exits non-zero on failure.

**M6 · Consistent backups and tested restore** — `P1 · Medium`
- **Problem:** `deploy/backup.sh` dumps the DB, then tars storage later [SRC]: files uploaded in between exist on disk without DB rows (harmless orphans), but files *purged* in between can leave DB rows pointing to missing payloads in the restored set. Backups are local and unencrypted (I10).
- **Solution:** Order: tar storage **after** the dump (payloads are immutable, so any row in the dump has its payload already on disk) — the current order is in fact correct; the risk is only the purge window, so run backup and purge at different times (already 02:00 vs 03:00 [SRC docs]) and make purge skip if a backup lock file exists. Add encryption + offsite copy, `restore.sh` script, and a monthly restore test (L8). Use filesystem snapshots (LVM/ZFS/provider snapshots) of the storage volume when available.
- **Where:** `deploy/backup.sh`, new `deploy/restore.sh`

**M7 · Secrets** — `P1 · Low`
- `.env` mode 600 owned by root:www-data (`DEPLOYMENT_REPORT.md` already says 600); never inside a release directory; rotate DB password on staff change; the local `.env` currently in the project folder uses `DB_USER=root` — fine for a dev box, but any ZIP of this folder now carries it (and there's no git ignore protection without git) [SRC].

**M8 · Staging environment** — `P1 · Low`
- One small staging VM with the same scripts; every release goes there first; this also closes the "production never verified" gap from the reports.

**M9 · Optional dev container** — `P3 · Low`
- `docker-compose.yml` with `php:7.2-apache`, `php:8.2-apache` and `mysql:5.7` services for one-command historical and current runs. Development aid only.

---

## N. Documentation Improvements

**N1 · Correct README inaccuracies** — `P1 · Low`
- [SRC] README says folder renaming "is not included" — it is (`File::rename`). It lists PHPUnit 7.x — 9.6 is locked. The test section describes four helper tests — there are 3 suites and 2 live scripts. The directory tree omits `bin/`, `deploy/`, `tests/Feature`, scripts and reports. The ER diagram omits `rate_limits`. It does not mention migrations, php.ini limits, cron, or `extension=zip`.

**N2 · Consolidate the six report files** — `P2 · Low`
- **Problem:** `INTEGRATION_TEST_REPORT.md`, `INTEGRATION_VERIFICATION_REPORT.md`, `APACHE_HTTPS_VERIFICATION_REPORT.md`, `PHP_COMPATIBILITY_REPORT.md`, `DEPLOYMENT_REPORT.md`, `PRODUCTION_READINESS_CHECKLIST.md` overlap and partly contradict each other; the checklist cites a non-existent `SessionTest` and declares "READY FOR v1.0" [SRC].
- **Solution:** `docs/verification/` with dated reports (history), and one living `docs/STATUS.md` that states what is verified, when, on which commit, and what is not. Remove the "READY" verdict until P0/P1 items here are closed.

**N3 · Add the missing developer docs** — `P2 · Low`
- `docs/ARCHITECTURE.md` (request lifecycle, layers, versioning model, storage layout, transaction rules — one page); `docs/CONFIGURATION.md` (every env var, default, and php.ini dependency); `docs/OPERATIONS.md` (cron, backups, restore, purge, logs, health); `docs/TROUBLESHOOTING.md` ("Invalid security token on upload" → post_max_size; "ZIP fails" → ext-zip; "500 on Apache" → php_flag/FPM); `CONTRIBUTING.md` (how to run tests on PHP 7.1 and 8.x, coding conventions: no PHP 7.3+ syntax).
- **ADR folder** `docs/adr/` — record the decisions you've already made implicitly: string paths vs parent ids, hashed invitation tokens, immutable versions, PHP 7.1 compatibility target, no framework.

**N4 · Route reference** — `P3 · Low`
- A generated table of routes → controller → minimum role → CSRF (the same data L3 uses). There is no public API, so no API docs are needed yet.

---

## O. Future Product Opportunities

Ordered by fit with the product philosophy.

**O1 · Project checkpoints (named snapshots)** — `P2 · Medium` *(the flagship differentiator)*
- **What:** "Save checkpoint" records `(checkpoint_id, file_id, version_id)` for all live files + a name/note. Actions: view, download as ZIP, compare to now (list of changed/added/removed files), restore (creates new versions — never rewrites history).
- **Why:** Gives non-developers Git's most useful idea (a known-good state you can return to) with zero new concepts.
- **Cost:** Two tables, reuse of ZIP and restore logic; storage cost ≈ 0 (versions are immutable).

**O2 · Text diff between versions** — `P3 · Medium`
- Side-by-side line diff for text files (a small PHP diff library such as `sebastian/diff`, already a PHPUnit transitive dependency). High value for code/config/markdown users.

**O3 · Read-only share links** — `P3 · Medium`
- Expiring, revocable, optionally password-protected link to one file or a checkpoint ZIP for external clients — avoids creating viewer accounts for one-off deliveries. Must reuse the hashed-token pattern from `Invitation`.

**O4 · Project templates** — `P3 · Low`
- "Start from template" creating a folder skeleton (e.g., `docs/`, `design/`, `deliverables/`). Low cost; mild value — only if users ask.

**O5 · Team workspaces** — `P3 · High`
- Organisation → projects → members-by-default. Valuable for paying teams; adds a fourth concept. Defer until multiple customers manage >5 projects each.

**O6 · Minimal HTTP API + personal access tokens** — `P3 · Medium`
- Upload a new version / download current via `curl` with a token → enables CI artefact publishing and scripting. Keep it tiny (3–4 endpoints), same permission checks.

**O7 · Optional one-way sync helper** — `P3 · High`
- A small CLI ("push this folder to project X", creating versions only for changed hashes) built on O6. Two-way sync is explicitly out of scope (see P).

**O8 · Storage management for owners** — `P3 · Low`
- "Largest files", "versions older than 1 year", one-click "keep only last N versions of this file" (with confirmation and audit).

---

## P. Features We Should Avoid Building

| Do not build | Why |
|---|---|
| Branching, merging, pull requests, rebasing | That *is* Git; it destroys the product's reason to exist |
| Real-time collaborative editing (OT/CRDT) | Enormous complexity; Google Docs already wins |
| Two-way desktop sync client | Conflict resolution across offline clients is a product of its own (Dropbox spent years on it) |
| Built-in chat / comments everywhere | Teams already have chat; scope creep. (A note per version, E5, is enough) |
| Task boards / issue tracking / Gantt | Different product category |
| Plugin/extension system | Premature abstraction for a small codebase |
| SPA rewrite (React/Vue/Next), microservices, Kubernetes | No user problem requires it; violates the architecture constraint |
| Distributed object storage / CDN before 1,000+ users | Single volume + backups is sufficient |
| Fine-grained per-file ACLs | Three project roles are the product's clarity; per-file permissions make "who can see what" unknowable |
| Git import/export compatibility | Implies a promise of Git semantics you will not keep |
| AI features (summaries, auto-tagging) | Not aligned with the core job; adds cost and privacy questions |

---

## Q. Prioritized Development Roadmap

### P0 — Critical (do first; data loss, integrity, blind operations)

| ID | Item | Complexity |
|---|---|---|
| G1 | Migration system; fix `migrate.php`/`schema.sql`/`002` | Medium |
| G2 | DB-enforced uniqueness of live names | Medium |
| G3/H2 | Verify target folder exists on upload/create-folder | Low |
| H1 | PHP upload limits: document, detect oversized POST, correct messages | Low |
| F1/I5/M3 | Log all exceptions and security events; log rotation | Low |

### P1 — Required for a stable public MVP

| ID | Item | Complexity |
|---|---|---|
| K1 | Invite unregistered emails | Medium |
| K3 | Preserve invitation through registration | Low |
| K2 | Optional email delivery + "Resend invitation" | Medium |
| E1 | Multi-file and folder upload | Medium |
| E2 | Allow extensionless files and dotfiles | Low |
| E4 | Trash: recover deleted files/folders | Medium |
| H3 | Download names follow logical filename | Low |
| H4 | Unified upload-new-version path with conflict check | Low |
| H8 | File-level purge + orphan sweep | Medium |
| H10/I2 | Quotas, disk guard, upload rate limit, registration mode | Low–Medium |
| I1 | Fix login-limiter reset; per-account throttle | Low |
| I4/E8 | Change password, reset password (or admin CLI), session revocation, absolute lifetime | Medium |
| I6 | Remove `php_flag` from `public/.htaccess`; add CSP (report-only first) | Low |
| F6 | Explicit timezone and error-display settings | Low |
| D1/D2/D3 | Fix hidden-required input, upload-zone click, add loading state | Low |
| C1 | Positioning statement | Low |
| L1/L2/L3/L4/L6 | CI (PHP 7.1/7.2 + 8.x), MySQL concurrency tests, route permission matrix, regression tests, migration tests | Low–Medium |
| M1/M2/M4/M5/M6/M7/M8 | Release+rollback script, php.ini, health check/monitoring, cron set, encrypted offsite backups + restore script, secrets, staging | Low–Medium |
| N1 | Correct README | Low |

### P2 — Product quality and maintainability

F2 access helper · F3 versioning service · F4 router (HEAD/405/positional) · F5 single env loader · F8 config validation · F9 dependency hygiene · F10 expired-session POST handling · G4 indexes · G5 audit/rate-limit retention · G6 version note/provenance columns · G7 ownership consistency · H5 idempotency/identical-content skip · H7 integrity verification · E3 bulk operations · E5 version notes · E6 move · E7 ZIP improvements · D4–D7, D9–D12, D15–D17 UI/a11y items · K4 leave project · K5 ownership transfer · K6 role clarity · K7 last-changed-by awareness · I3 enumeration · I7 proxy trust · I9 viewer email visibility · I10 backup hardening · I11 privacy lifecycle · J1 FPM · J2 X-Sendfile · J3 pagination · J5 ZIP guardrails · L5 browser tests · L7 single test schema · L8 scheduled DR drill · N2/N3 docs · O1 checkpoints.

### P3 — Future

D8 modal confirmations · D13/D14 · E10 notifications · F7 audit transaction rule · G8 cached counters · H6 dedup · H11 resumable uploads · I8/I12/I13 · J4 · J5 async ZIP · J6 sessions · K8 · M9 dev container · N4 route reference · O2–O8.

### Suggested release plan

- **0.9 "Trustworthy core" (2–3 weeks):** all P0 + I1, I6, F6, E2, H3, H4, D1–D3, L1, L4, N1.
- **1.0 "Add your people, bring your files" (3–4 weeks):** K1–K3, E1, E4, H8, H10, I4/E8, M1–M8, L2, L3, L6, C1.
- **1.1 "Visible versions" (2–3 weeks):** E5, G6/H9 provenance, D16/D17 history & activity, O1 checkpoints, K4, K6, E6.
- **1.2+:** remaining P2, then P3 by user demand.

---

## Final Product Vision

**1. What is the biggest weakness of the current product?**
The two moments that define it — bringing your people in and bringing your files in — are the hardest parts to do. Invitations only work for people who already registered with the exact email and require manually passing a once-shown link; files come in one at a time and common project files (`Makefile`, `.gitignore`, `LICENSE`) are rejected. The product's slogan is currently its weakest flow.

**2. What is its strongest feature?**
The immutable version history: every upload, replace and restore produces a new, checksummed, attributed version; restore never rewrites history; replace detects stale edits inside a locked transaction. That is correct, simple, and the right foundation for the differentiator (named, visible, restorable versions and checkpoints).

**3. What are we unnecessarily overengineering?**
Not the code — the *paperwork*. Six overlapping verification reports and a "READY FOR v1.0" checklist give a false sense of completion. Minor code examples: four separate `.env` parsers, a fallback autoloader plus phpdotenv, dead AJAX-upload JavaScript, and the PHP 7.1 SameSite cookie-path hack maintained for a runtime that must never be deployed publicly. Keep 7.1 *compatibility* in CI; stop spending effort *proving* it in prose.

**4. What are we underengineering?**
Operations and integrity at the edges: no logging, no migrations, no quotas, no file-level cleanup, no recovery for deleted files, no uniqueness constraint on names, no folder-existence check, no CI, no real-concurrency tests, and undocumented PHP upload limits that make the main feature fail on a default host.

**5. Which five changes would create the biggest improvement?**
1. Invite anyone by email, keep the invite through sign-up, optional email delivery (K1–K3).
2. Multi-file/folder upload with extensionless files allowed and a single conflict-aware "new version" path (E1, E2, H4).
3. Trash for files/folders plus file-level purge (E4, H8).
4. Integrity + operability baseline: migrations, unique live names, folder checks, exception logging, upload-limit handling (G1, G2, G3, F1, H1).
5. Version notes + checkpoints — the reason to choose this over Drive (E5, O1).

**6. What should the next release contain?**
Release 0.9 as defined in Q: every P0 item, the login-throttle fix, `.htaccess` fix, timezone/error settings, extensionless uploads, correct download names, unified conflict-aware upload, the three upload-UI fixes, CI, regression tests for every finding here, and a corrected README. No new user-facing feature beyond those fixes.

**7. What should remain outside the scope of this product?**
Everything in section P — branching/merging, real-time co-editing, two-way sync, chat, task management, per-file ACLs, Git compatibility, framework/SPA rewrites and premature distributed infrastructure.

**8. What would make you confident recommending this product to actual users?**
- Everything in P0 and P1 closed, with regression tests in CI on PHP 7.1/7.2 (compatibility) and 8.2/8.3 (deployment).
- A staging deploy on the recommended stack that has run for two weeks with logs, monitoring, nightly encrypted offsite backups, and **one successful timed restore**.
- Five to ten real small teams having onboarded an existing project (bulk upload) and invited collaborators who weren't registered — without help.
- An honest `STATUS.md` that matches reality.

At that point I would recommend it to small teams who want simple, visible, restorable file history on infrastructure they control — and I would be explicit that it is not a Git replacement for developers.
