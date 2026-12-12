-- ============================================================
-- Migration 004: Version notes, restore provenance, and Trash
-- MySQL 5.7+ / MariaDB 10.2+ compatible
--
-- file_versions.note                     optional "what changed" text
-- file_versions.restored_from_version_id which version a restore copied
-- files.deleted_by                       who moved the item to Trash
-- files.deleted_root_id                  the item the user actually deleted;
--                                        descendants of a deleted folder point
--                                        to the folder so it restores as a unit.
--                                        NULL for rows deleted before this
--                                        migration (shown individually in Trash).
-- ============================================================

ALTER TABLE file_versions
    ADD COLUMN note VARCHAR(500) DEFAULT NULL AFTER sha256_hash,
    ADD COLUMN restored_from_version_id INT UNSIGNED DEFAULT NULL AFTER note,
    ADD CONSTRAINT fk_versions_restored_from
        FOREIGN KEY (restored_from_version_id) REFERENCES file_versions(id) ON DELETE SET NULL;

ALTER TABLE files
    ADD COLUMN deleted_by INT UNSIGNED DEFAULT NULL AFTER deleted_at,
    ADD COLUMN deleted_root_id INT UNSIGNED DEFAULT NULL AFTER deleted_by,
    ADD INDEX idx_trash (project_id, deleted_root_id),
    ADD CONSTRAINT fk_files_deleted_by
        FOREIGN KEY (deleted_by) REFERENCES users(id) ON DELETE SET NULL;
