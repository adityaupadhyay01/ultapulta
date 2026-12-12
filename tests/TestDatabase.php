<?php

namespace Tests;

use App\Core\Database;
use PDO;

/**
 * Provides an isolated in-memory SQLite database mirroring database/migrations/*.sql
 * and an isolated temporary storage directory for integration tests.
 */
class TestDatabase
{
    /** @var string|null */
    public static $storageDir = null;

    /**
     * Initialize fresh in-memory schema and temp storage directory.
     *
     * @return PDO
     */
    public static function boot()
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');

        $pdo->exec("
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name VARCHAR(100) NOT NULL,
                email VARCHAR(255) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL
            );

            CREATE TABLE projects (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name VARCHAR(255) NOT NULL,
                description TEXT,
                owner_id INTEGER NOT NULL,
                deleted_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
            );

            CREATE TABLE project_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                role VARCHAR(20) NOT NULL DEFAULT 'viewer',
                created_at DATETIME NOT NULL,
                UNIQUE (project_id, user_id),
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            );

            CREATE TABLE invitations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_id INTEGER NOT NULL,
                email VARCHAR(255) NOT NULL,
                role VARCHAR(20) NOT NULL DEFAULT 'viewer',
                token VARCHAR(64) NOT NULL UNIQUE,
                invited_by INTEGER NOT NULL,
                expires_at DATETIME NOT NULL,
                accepted_at DATETIME DEFAULT NULL,
                declined_at DATETIME DEFAULT NULL,
                revoked_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (invited_by) REFERENCES users(id) ON DELETE CASCADE
            );

            CREATE TABLE files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_id INTEGER NOT NULL,
                folder_path VARCHAR(1000) NOT NULL DEFAULT '',
                filename VARCHAR(255) NOT NULL,
                is_folder INTEGER NOT NULL DEFAULT 0,
                current_version_id INTEGER DEFAULT NULL,
                created_by INTEGER NOT NULL,
                deleted_at DATETIME DEFAULT NULL,
                deleted_by INTEGER DEFAULT NULL,
                deleted_root_id INTEGER DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id),
                FOREIGN KEY (deleted_by) REFERENCES users(id) ON DELETE SET NULL
            );

            -- Mirrors migration 002 (uk_files_live_name): live names are unique per folder,
            -- case-insensitively; soft-deleted rows do not count.
            CREATE UNIQUE INDEX uk_files_live_name
                ON files (project_id, folder_path COLLATE NOCASE, filename COLLATE NOCASE)
                WHERE deleted_at IS NULL;

            CREATE TABLE file_versions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_id INTEGER NOT NULL,
                version_number INTEGER NOT NULL DEFAULT 1,
                storage_path VARCHAR(500) NOT NULL,
                original_filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
                file_size INTEGER NOT NULL DEFAULT 0,
                sha256_hash VARCHAR(64) NOT NULL,
                note VARCHAR(500) DEFAULT NULL,
                restored_from_version_id INTEGER DEFAULT NULL,
                uploaded_by INTEGER NOT NULL,
                created_at DATETIME NOT NULL,
                UNIQUE (file_id, version_number),
                FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE,
                FOREIGN KEY (uploaded_by) REFERENCES users(id),
                FOREIGN KEY (restored_from_version_id) REFERENCES file_versions(id) ON DELETE SET NULL
            );

            -- Mirrors migration 005
            CREATE TABLE project_checkpoints (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_id INTEGER NOT NULL,
                title VARCHAR(150) NOT NULL,
                description TEXT DEFAULT NULL,
                is_automatic INTEGER NOT NULL DEFAULT 0,
                file_count INTEGER NOT NULL DEFAULT 0,
                total_bytes INTEGER NOT NULL DEFAULT 0,
                created_by INTEGER DEFAULT NULL,
                created_at DATETIME NOT NULL,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
            );

            -- Mirrors migration 006
            CREATE TABLE file_conflicts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_id INTEGER NOT NULL,
                file_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                base_version_id INTEGER DEFAULT NULL,
                theirs_version_id INTEGER DEFAULT NULL,
                storage_path VARCHAR(500) NOT NULL,
                original_filename VARCHAR(255) NOT NULL,
                mime_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
                file_size INTEGER NOT NULL DEFAULT 0,
                sha256_hash VARCHAR(64) NOT NULL,
                note VARCHAR(500) DEFAULT NULL,
                created_at DATETIME NOT NULL,
                resolved_at DATETIME DEFAULT NULL,
                resolution VARCHAR(20) DEFAULT NULL,
                FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
                FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (base_version_id) REFERENCES file_versions(id) ON DELETE SET NULL,
                FOREIGN KEY (theirs_version_id) REFERENCES file_versions(id) ON DELETE SET NULL
            );

            CREATE TABLE checkpoint_files (
                checkpoint_id INTEGER NOT NULL,
                file_id INTEGER NOT NULL,
                version_id INTEGER NOT NULL,
                folder_path VARCHAR(1000) NOT NULL DEFAULT '',
                filename VARCHAR(255) NOT NULL,
                PRIMARY KEY (checkpoint_id, file_id),
                FOREIGN KEY (checkpoint_id) REFERENCES project_checkpoints(id) ON DELETE CASCADE,
                FOREIGN KEY (file_id) REFERENCES files(id) ON DELETE CASCADE,
                FOREIGN KEY (version_id) REFERENCES file_versions(id) ON DELETE CASCADE
            );

            CREATE TABLE audit_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER DEFAULT NULL,
                project_id INTEGER DEFAULT NULL,
                action VARCHAR(100) NOT NULL,
                target_type VARCHAR(50) DEFAULT NULL,
                target_id INTEGER DEFAULT NULL,
                metadata TEXT DEFAULT NULL,
                ip_address VARCHAR(45) DEFAULT NULL,
                created_at DATETIME NOT NULL,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            );

            CREATE TABLE rate_limits (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ip_address VARCHAR(45) NOT NULL,
                subject VARCHAR(64) NOT NULL DEFAULT '',
                action VARCHAR(50) NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 1,
                window_start DATETIME NOT NULL
            );
        ");

        Database::setConnection($pdo);

        self::cleanupStorage();
        self::$storageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_test_storage_' . bin2hex(random_bytes(4));
        mkdir(self::$storageDir, 0750, true);

        $GLOBALS['app_config'] = [
            'name' => 'ULTAPULTA Test',
            'url'  => 'http://localhost',
            'debug' => false,
            'storage' => ['path' => self::$storageDir],
            'upload' => [
                'max_size' => 1048576,
                'allowed_extensions' => ['txt', 'md', 'php', 'json', 'png', 'jpg', 'pdf', 'zip'],
            ],
            'rate_limit' => [
                'login_attempts' => 5,
                'login_window' => 900,
                'register_attempts' => 5,
                'register_window' => 3600,
                'invite_attempts' => 10,
                'invite_window' => 3600,
            ],
            'invitations' => ['expiry_hours' => 168],
            'deleted_retention_days' => 30,
        ];

        return $pdo;
    }

    /**
     * Remove temporary test storage directory recursively.
     *
     * @return void
     */
    public static function cleanupStorage()
    {
        if (self::$storageDir !== null && is_dir(self::$storageDir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::$storageDir, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                if ($item->isDir()) {
                    @rmdir($item->getRealPath());
                } else {
                    @unlink($item->getRealPath());
                }
            }
            @rmdir(self::$storageDir);
            self::$storageDir = null;
        }
    }
}
