-- ============================================================
-- Migration 002: Unique live file/folder names per folder
-- MySQL 5.7+ / MariaDB 10.2+ compatible
--
-- Guarantees at the database level that a folder cannot contain two
-- live (non-deleted) items with the same name, even when two requests
-- race. Soft-deleted rows are excluded (their key is NULL, and NULLs
-- never collide in a UNIQUE index).
--
-- Names are compared case-insensitively (LOWER), matching how the
-- utf8mb4_unicode_ci collation already compares names in queries.
-- The key is a SHA-256 hash so long folder paths fit in an index.
--
-- This is a single ALTER statement: if existing data already contains
-- duplicate live names, the whole statement fails and nothing changes.
-- To find duplicates before (re)running:
--
--   SELECT project_id, LOWER(folder_path) AS folder_path, LOWER(filename) AS name,
--          COUNT(*) AS copies, GROUP_CONCAT(id) AS file_ids
--   FROM files
--   WHERE deleted_at IS NULL
--   GROUP BY project_id, LOWER(folder_path), LOWER(filename)
--   HAVING COUNT(*) > 1;
--
-- Resolve each group (e.g. rename one item), then run
-- php database/migrate.php again.
-- ============================================================

-- Pre-check: fail with a clear "Duplicate entry" (1062) error if duplicates
-- exist. Without this, MariaDB reports a misleading foreign-key error (1834)
-- when the ALTER below meets duplicate rows. The temporary table only exists
-- for this connection and changes nothing in the schema.
CREATE TEMPORARY TABLE tmp_live_name_check (
    live_name_key CHAR(64) NOT NULL PRIMARY KEY
) ENGINE=InnoDB;

INSERT INTO tmp_live_name_check (live_name_key)
SELECT SHA2(CONCAT(project_id, '/', LOWER(folder_path), '/', LOWER(filename)), 256)
FROM files
WHERE deleted_at IS NULL;

DROP TEMPORARY TABLE tmp_live_name_check;

ALTER TABLE files
    ADD COLUMN live_name_key CHAR(64)
        AS (IF(deleted_at IS NULL,
               SHA2(CONCAT(project_id, '/', LOWER(folder_path), '/', LOWER(filename)), 256),
               NULL)) STORED,
    ADD UNIQUE KEY uk_files_live_name (live_name_key);
