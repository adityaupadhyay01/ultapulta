# Roadmap

Priorities follow the product idea: *visible, named, restorable versions for small teams, without Git*. Items are ordered by value; none are scheduled or promised.

## Next

| Item | Why |
|---|---|
| Optional email delivery (SMTP via PHPMailer) for invitations and password resets | Removes the manual "copy the link" step and the admin-only password recovery |
| Account settings: change password, change name, sign out other sessions | Baseline account hygiene |
| Per-project storage quotas, free-disk guard, upload rate limit | Required before any public, open-registration deployment |
| Monitoring/alerting on `/health` and `health.failed` log lines | Operability (the endpoint itself exists) |

## Later

| Item | Why |
|---|---|
| Move files and folders between folders (keeping history) | Reorganise without re-uploading |
| Bulk select: delete, download selected as ZIP | Fewer clicks on large projects |
| Text diff between any two versions in the history | The diff engine already exists for the conflict page |
| Markdown and CSV rendering in preview | Fewer downloads |
| Pagination for very large folders | Performance beyond a few thousand files per folder |
| Content-addressed payload deduplication | Storage savings when the same bytes are restored or re-uploaded |
| Asynchronous ZIP export for large projects | Avoid PHP time limits |
| Read-only, expiring share links for a file or checkpoint | Deliver to clients without creating accounts |
| Ownership transfer, "leave project" | Collaboration edge cases |

## Will not be built

| Not building | Reason |
|---|---|
| Branches, branch merges, commits, pull requests | That is Git; it would remove the reason this product exists. (Conflicts between two people editing the same file are resolved on the conflict page.) |
| Real-time collaborative editing | Huge complexity; other tools do it well |
| Two-way desktop sync | Offline conflict resolution is a product of its own |
| Per-file permissions | Three project roles keep access understandable |
| Framework or SPA rewrite | No user problem requires it; the constrained stack is the point |
| Chat, tasks, boards | Different product category |
