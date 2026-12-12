-- ============================================================
-- Migration 006: Edit conflicts
-- MySQL 5.7+ / MariaDB 10.2+ compatible
--
-- When someone replaces a file but another person saved a newer
-- version after they opened it, the upload is no longer thrown away.
-- It is kept here (payload in private storage) until the uploader
-- resolves the conflict on the conflict page:
--   theirs  - keep the newer version, discard the upload
--   mine    - save the upload as the next version
--   both    - keep the upload as a separate copy of the file
--   merged  - save a combined text (text files only)
--
-- base_version_id   the version the uploader started from
-- theirs_version_id the newer version found when the conflict happened
-- ============================================================

CREATE TABLE file_conflicts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    base_version_id INT UNSIGNED DEFAULT NULL,
    theirs_version_id INT UNSIGNED DEFAULT NULL,
    storage_path VARCHAR(500) NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    sha256_hash VARCHAR(64) NOT NULL,
    note VARCHAR(500) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME DEFAULT NULL,
    resolution VARCHAR(20) DEFAULT NULL,
    FOREIGN KEY fk_conflicts_project (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY fk_conflicts_file (file_id) REFERENCES files(id) ON DELETE CASCADE,
    FOREIGN KEY fk_conflicts_user (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY fk_conflicts_base (base_version_id) REFERENCES file_versions(id) ON DELETE SET NULL,
    FOREIGN KEY fk_conflicts_theirs (theirs_version_id) REFERENCES file_versions(id) ON DELETE SET NULL,
    INDEX idx_conflicts_user_open (user_id, resolved_at),
    INDEX idx_conflicts_file (file_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
