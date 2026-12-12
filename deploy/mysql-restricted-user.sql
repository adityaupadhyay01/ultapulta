-- ============================================================
-- Least-Privilege Production Database User Setup
-- Run as MySQL root/admin during initial provisioning.
-- Replace 'REPLACE_WITH_STRONG_RANDOM_PASSWORD' before executing.
-- ============================================================

CREATE DATABASE IF NOT EXISTS project_workspace
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS 'workspace_app'@'127.0.0.1'
    IDENTIFIED BY 'REPLACE_WITH_STRONG_RANDOM_PASSWORD';

GRANT SELECT, INSERT, UPDATE, DELETE
    ON project_workspace.*
    TO 'workspace_app'@'127.0.0.1';

-- Note: Schema migrations and purge-deleted.php should be run either
-- with a separate maintenance account or temporary elevated privileges.
FLUSH PRIVILEGES;
