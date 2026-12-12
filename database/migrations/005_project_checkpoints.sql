-- ============================================================
-- Migration 005: Project checkpoints
-- MySQL 5.7+ / MariaDB 10.2+ compatible
--
-- A checkpoint is a named snapshot of which version each file was at,
-- plus where it lived (folder + name) at that moment. It stores
-- references to immutable file_versions rows, so it costs almost no
-- storage. Restoring a checkpoint never rewrites history: it creates
-- new versions that copy the referenced payloads.
--
-- If a file is later deleted permanently from Trash, its rows here are
-- removed by cascade; the checkpoint keeps file_count so the UI can say
-- how many files are no longer available.
-- ============================================================

CREATE TABLE project_checkpoints (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    project_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT DEFAULT NULL,
    is_automatic TINYINT(1) NOT NULL DEFAULT 0,
    file_count INT UNSIGNED NOT NULL DEFAULT 0,
    total_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY fk_checkpoints_project (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY fk_checkpoints_creator (created_by) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_checkpoints_project (project_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE checkpoint_files (
    checkpoint_id INT UNSIGNED NOT NULL,
    file_id INT UNSIGNED NOT NULL,
    version_id INT UNSIGNED NOT NULL,
    folder_path VARCHAR(1000) NOT NULL DEFAULT '',
    filename VARCHAR(255) NOT NULL,
    PRIMARY KEY (checkpoint_id, file_id),
    FOREIGN KEY fk_cpfiles_checkpoint (checkpoint_id) REFERENCES project_checkpoints(id) ON DELETE CASCADE,
    FOREIGN KEY fk_cpfiles_file (file_id) REFERENCES files(id) ON DELETE CASCADE,
    FOREIGN KEY fk_cpfiles_version (version_id) REFERENCES file_versions(id) ON DELETE CASCADE,
    INDEX idx_cpfiles_version (version_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
