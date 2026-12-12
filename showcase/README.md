<p align="center">
  <img src="brand/ultapulta-wordmark.svg" alt="ULTAPULTA" width="480">
</p>

# ULTAPULTA — Lightweight Project Collaboration & File Versioning Platform

**Your files. Your versions. Your kind of chaos.**

ULTAPULTA is a self-hosted web application for small teams who share project files. Every upload becomes an immutable, checksummed version. When two people change the same file at the same time, the later upload is kept and its owner gets a page to resolve the conflict, so nobody's work is silently overwritten.

> This repository is a **showcase**: screenshots, a demo video and a description. The source code is in a private repository and is available on request (for example for an interview).

**Demo videos:**
- Highlights, 36 s (edit conflict → merge → history → undo): _add your YouTube link here_
- Full walkthrough, 81 s (every feature): _add your YouTube link here_

![File browser](screenshots/02-file-browser.png)

---

## What it does

### Files and versions
- Folders, search, preview of text and images, downloads, ZIP export of a project or a folder.
- Upload many files or a whole folder at once, with a progress bar and a result for every file.
- Every upload of an existing file adds a **new version**; uploading identical content creates nothing.
- **Version history** with author, time, size, SHA-256 checksum and an optional note ("What changed?").
- Restoring an old version **adds a new version**; history is never rewritten.

### Edit conflicts
- If someone saved a newer version while you were working on the same file, your upload is **kept, not lost**.
- The conflict page shows who saved what and a line-by-line comparison.
- Choose: keep their version, save yours, keep both, or **combine both**. Changes to different lines are merged automatically; lines changed on both sides are marked for you to edit.

![Conflict page](screenshots/10-conflict.png)

### Collaboration and access control
- Three roles, checked on the server on every request: **Owner**, **Editor**, **Viewer**.
- Invite anyone by link, even people without an account. Links are single-use, expire and can be revoked.
- **Trash** for files and folders, **checkpoints** (named snapshots of the whole project that can be compared, downloaded and restored), and a readable **activity feed**.

| | |
|---|---|
| ![Upload](screenshots/03-upload-dialog.png) **Upload** with a note | ![History](screenshots/04-version-history.png) **History** with checksums |
| ![Checkpoint](screenshots/05-checkpoint.png) **Checkpoint** compared with now | ![Activity](screenshots/07-activity.png) **Activity** feed |
| ![Trash](screenshots/06-trash.png) **Trash** and recovery | ![Invitation](screenshots/09-invitation.png) **Invitation** for a new user |
| ![Collaborators](screenshots/08-collaborators.png) **Collaborators** and roles | ![Projects](screenshots/01-projects.png) **Projects** |

## Technology

A deliberately conventional stack, with no framework and no build step:

| Layer | Technology |
|---|---|
| Back end | PHP (kept compatible with PHP 7.1; runs on 8.2/8.3) |
| Database | MySQL / MariaDB (InnoDB, foreign keys, migrations) |
| Front end | HTML, CSS, jQuery, Bootstrap 4 (works without JavaScript too) |
| Server | Apache 2.4 |

## Engineering highlights

- **Integrity:** immutable versions with SHA-256; unique file names per folder enforced by the database; row locks so parallel uploads cannot create duplicates; a tool that checks every stored file against its recorded size and checksum.
- **Security:** CSRF tokens on every form, Content-Security-Policy, prepared statements, role checks on every request, login throttling per account and per IP, downloads served as sandboxed attachments.
- **Operations:** health endpoint, maintenance mode, backup script with a tested restore, database migrations that can upgrade older installations.
- **Tests:** a dependency-free test runner (43 cases), PHPUnit (39 tests) and 53 live HTTP checks, all passing locally on both PHP's built-in server and Apache, including truly parallel requests.

## Honest limitations

- Not deployed publicly; there are no users or usage statistics.
- The CI workflow is configured but has not run yet.
- No email delivery, password reset or storage quotas yet.
- It is **not** a Git replacement: no branches or commits, and the merge is a simple line-based three-way merge for the conflict page, not Git-compatible merging.

## License

All rights reserved. The screenshots, logo, video and text in this repository may not be copied or reused without permission, and the private source code is not licensed for any use.
