<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * File model.
 *
 * Handles all database operations for file and folder entries
 * within projects, including creation, lookup, rename, search,
 * soft-deletion, and existence checks.
 */
class File
{
    /** Most search results shown at once */
    const SEARCH_LIMIT = 200;

    /**
     * Escape LIKE pattern wildcards for safe substring matching.
     *
     * @param string $value
     * @return string
     */
    private static function escapeLike($value)
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * Get all non-deleted files and folders in a project at a given folder path.
     *
     * Results are ordered with folders first, then alphabetically by filename.
     *
     * @param int    $projectId
     * @param string $folderPath
     * @return array
     */
    public static function findInProject($projectId, $folderPath, $limit = null, $offset = 0)
    {
        $db = Database::connection();
        $page = $limit !== null ? ' LIMIT ' . max(1, (int)$limit) . ' OFFSET ' . max(0, (int)$offset) : '';
        $stmt = $db->prepare('
            SELECT f.*, fv.file_size, fv.mime_type, fv.original_filename, fv.version_number, u.name AS uploader_name
            FROM files f
            LEFT JOIN file_versions fv ON fv.id = f.current_version_id
            LEFT JOIN users u ON u.id = fv.uploaded_by
            WHERE f.project_id = :project_id
              AND f.folder_path = :folder_path
              AND f.deleted_at IS NULL
            ORDER BY f.is_folder DESC, f.filename ASC, f.id ASC
        ' . $page);
        $stmt->execute([
            ':project_id'  => (int)$projectId,
            ':folder_path' => $folderPath,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Number of live items (files and folders) directly in a folder.
     *
     * @param int    $projectId
     * @param string $folderPath
     * @return int
     */
    public static function countInFolder($projectId, $folderPath)
    {
        $stmt = Database::connection()->prepare('
            SELECT COUNT(*) FROM files
            WHERE project_id = :project_id AND folder_path = :folder_path AND deleted_at IS NULL
        ');
        $stmt->execute([':project_id' => (int)$projectId, ':folder_path' => $folderPath]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Search non-deleted files and folders in a project by name or path.
     *
     * @param int    $projectId
     * @param string $query
     * @param int    $limit     Most rows returned (ask for one more to learn whether results were cut off)
     * @return array
     */
    public static function searchInProject($projectId, $query, $limit = self::SEARCH_LIMIT)
    {
        $db = Database::connection();
        $pattern = '%' . self::escapeLike($query) . '%';
        $stmt = $db->prepare("
            SELECT f.*, fv.file_size, fv.mime_type, fv.original_filename, fv.version_number, u.name AS uploader_name
            FROM files f
            LEFT JOIN file_versions fv ON fv.id = f.current_version_id
            LEFT JOIN users u ON u.id = fv.uploaded_by
            WHERE f.project_id = :project_id
              AND f.deleted_at IS NULL
              AND (f.filename LIKE :pattern1 ESCAPE '!' OR f.folder_path LIKE :pattern2 ESCAPE '!')
            ORDER BY f.is_folder DESC, f.folder_path ASC, f.filename ASC, f.id ASC
            LIMIT " . max(1, (int)$limit) . "
        ");
        $stmt->execute([
            ':project_id' => (int)$projectId,
            ':pattern1'   => $pattern,
            ':pattern2'   => $pattern,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Find a specific file in a project (validates project scoping and non-deleted).
     *
     * @param int $id        File ID
     * @param int $projectId
     * @return array|null
     */
    public static function findById($id, $projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT * FROM files
            WHERE id = :id
              AND project_id = :project_id
              AND deleted_at IS NULL
        ');
        $stmt->execute([
            ':id'         => (int)$id,
            ':project_id' => (int)$projectId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Find a specific file in a project with a row lock (must be called inside a transaction).
     *
     * @param int $id
     * @param int $projectId
     * @return array|null
     */
    public static function findByIdForUpdate($id, $projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT * FROM files
            WHERE id = :id
              AND project_id = :project_id
              AND deleted_at IS NULL
        ' . Database::forUpdateClause());
        $stmt->execute([
            ':id'         => (int)$id,
            ':project_id' => (int)$projectId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Create a folder entry.
     *
     * Validates that a file or folder with the same name does not already exist
     * at the given path in the project.
     *
     * @param int    $projectId
     * @param string $folderPath  Parent folder path
     * @param string $folderName  Name of the new folder
     * @param int    $userId      Creating user ID
     * @return int The new folder (file) ID
     * @throws \RuntimeException If an entry with that name already exists
     */
    public static function createFolder($projectId, $folderPath, $folderName, $userId)
    {
        if (self::existsAnyInFolder($projectId, $folderPath, $folderName)) {
            throw new DuplicateNameException('A file or folder with that name already exists at this location.');
        }

        $db = Database::connection();
        $now = date('Y-m-d H:i:s');

        $stmt = $db->prepare('
            INSERT INTO files (project_id, folder_path, filename, is_folder, current_version_id, created_by, created_at, updated_at)
            VALUES (:project_id, :folder_path, :filename, 1, NULL, :created_by, :created_at, :updated_at)
        ');
        self::executeGuardingDuplicates($stmt, [
            ':project_id'  => (int)$projectId,
            ':folder_path' => $folderPath,
            ':filename'    => $folderName,
            ':created_by'  => (int)$userId,
            ':created_at'  => $now,
            ':updated_at'  => $now,
        ], 'A file or folder with that name already exists at this location.');

        return (int) $db->lastInsertId();
    }

    /**
     * Check that a folder path refers to a live folder, locking that folder row
     * (MySQL) so it cannot be deleted or renamed until the caller's transaction ends.
     *
     * The project root ('') always exists. Must be called inside a transaction
     * for the lock to have any effect.
     *
     * @param int    $projectId
     * @param string $folderPath Normalized path such as 'docs/specs'
     * @return bool
     */
    public static function lockFolderPath($projectId, $folderPath)
    {
        $folderPath = (string)$folderPath;
        if ($folderPath === '') {
            return true;
        }

        $lastSlash = strrpos($folderPath, '/');
        $parentPath = ($lastSlash === false) ? '' : substr($folderPath, 0, $lastSlash);
        $folderName = ($lastSlash === false) ? $folderPath : substr($folderPath, $lastSlash + 1);

        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT id FROM files
            WHERE project_id = :project_id
              AND folder_path = :folder_path
              AND filename = :filename
              AND is_folder = 1
              AND deleted_at IS NULL
        ' . Database::forUpdateClause());
        $stmt->execute([
            ':project_id'  => (int)$projectId,
            ':folder_path' => $parentPath,
            ':filename'    => $folderName,
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Execute a statement, translating a duplicate-name unique-key violation
     * into a DuplicateNameException with a user-facing message.
     *
     * @param \PDOStatement $stmt
     * @param array         $params
     * @param string        $message
     * @return void
     * @throws DuplicateNameException
     */
    private static function executeGuardingDuplicates(\PDOStatement $stmt, array $params, $message)
    {
        try {
            $stmt->execute($params);
        } catch (\PDOException $e) {
            if (Database::isUniqueViolation($e)) {
                throw new DuplicateNameException($message, 0, $e);
            }
            throw $e;
        }
    }

    /**
     * Create a file entry (is_folder=0).
     *
     * @param int    $projectId
     * @param string $folderPath
     * @param string $filename
     * @param int    $userId
     * @return int The new file ID
     */
    public static function createFile($projectId, $folderPath, $filename, $userId)
    {
        $db = Database::connection();
        $now = date('Y-m-d H:i:s');

        $stmt = $db->prepare('
            INSERT INTO files (project_id, folder_path, filename, is_folder, created_by, created_at, updated_at)
            VALUES (:project_id, :folder_path, :filename, 0, :created_by, :created_at, :updated_at)
        ');
        self::executeGuardingDuplicates($stmt, [
            ':project_id'  => (int)$projectId,
            ':folder_path' => $folderPath,
            ':filename'    => $filename,
            ':created_by'  => (int)$userId,
            ':created_at'  => $now,
            ':updated_at'  => $now,
        ], 'A file or folder with that name already exists at this location.');

        return (int) $db->lastInsertId();
    }

    /**
     * Update the current_version_id of a file and touch updated_at.
     *
     * @param int $fileId
     * @param int $versionId
     * @return void
     */
    public static function updateCurrentVersion($fileId, $versionId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            UPDATE files
            SET current_version_id = :version_id, updated_at = :updated_at
            WHERE id = :id
        ');
        $stmt->execute([
            ':version_id' => (int)$versionId,
            ':updated_at' => date('Y-m-d H:i:s'),
            ':id'         => (int)$fileId,
        ]);
    }

    /**
     * Rename a file or folder (and cascade folder_path updates to descendants).
     *
     * @param int    $id
     * @param int    $projectId
     * @param string $newName
     * @return array{old_name: string, new_name: string, is_folder: int, folder_path: string}
     * @throws \RuntimeException
     */
    public static function rename($id, $projectId, $newName)
    {
        $db = Database::connection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $item = self::findByIdForUpdate($id, $projectId);
            if (!$item) {
                throw new \RuntimeException('File or folder not found.');
            }

            $oldName = $item['filename'];
            if ($oldName === $newName) {
                if ($startedTx) {
                    $db->commit();
                }
                return [
                    'old_name'    => $oldName,
                    'new_name'    => $newName,
                    'is_folder'   => (int)$item['is_folder'],
                    'folder_path' => $item['folder_path'],
                ];
            }

            if (self::existsAnyInFolder($projectId, $item['folder_path'], $newName)) {
                throw new DuplicateNameException('Another file or folder with that name already exists in this folder.');
            }

            $now = date('Y-m-d H:i:s');
            $stmt = $db->prepare('
                UPDATE files
                SET filename = :filename, updated_at = :updated_at
                WHERE id = :id AND project_id = :project_id AND deleted_at IS NULL
            ');
            self::executeGuardingDuplicates($stmt, [
                ':filename'   => $newName,
                ':updated_at' => $now,
                ':id'         => (int)$id,
                ':project_id' => (int)$projectId,
            ], 'Another file or folder with that name already exists in this folder.');

            if ((int)$item['is_folder'] === 1) {
                $parentPath = $item['folder_path'];
                $oldPrefix = ($parentPath !== '' ? $parentPath . '/' : '') . $oldName;
                $newPrefix = ($parentPath !== '' ? $parentPath . '/' : '') . $newName;
                $oldPrefixLen = strlen($oldPrefix);

                $descStmt = $db->prepare("
                    SELECT id, folder_path
                    FROM files
                    WHERE project_id = :project_id
                      AND deleted_at IS NULL
                      AND (folder_path = :exact_prefix OR folder_path LIKE :like_prefix ESCAPE '!')
                ");
                $descStmt->execute([
                    ':project_id'   => (int)$projectId,
                    ':exact_prefix' => $oldPrefix,
                    ':like_prefix'  => self::escapeLike($oldPrefix) . '/%',
                ]);
                $descendants = $descStmt->fetchAll(PDO::FETCH_ASSOC);

                $updDesc = $db->prepare('UPDATE files SET folder_path = :new_path, updated_at = :updated_at WHERE id = :id');
                foreach ($descendants as $desc) {
                    $updatedPath = $newPrefix . substr($desc['folder_path'], $oldPrefixLen);
                    $updDesc->execute([
                        ':new_path'   => $updatedPath,
                        ':updated_at' => $now,
                        ':id'         => (int)$desc['id'],
                    ]);
                }
            }

            if ($startedTx) {
                $db->commit();
            }

            return [
                'old_name'    => $oldName,
                'new_name'    => $newName,
                'is_folder'   => (int)$item['is_folder'],
                'folder_path' => $item['folder_path'],
            ];
        } catch (\Exception $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Soft-delete a file or folder (recursively soft-deleting descendants for folders).
     *
     * @param int $id
     * @param int $projectId
     * @return array{filename: string, is_folder: int, folder_path: string, affected_count: int}
     * @throws \RuntimeException
     */
    public static function softDeleteRecursive($id, $projectId, $userId = null)
    {
        $db = Database::connection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $item = self::findByIdForUpdate($id, $projectId);
            if (!$item) {
                throw new \RuntimeException('File or folder not found.');
            }

            // Every row deleted by this action points at the item the user chose
            // (deleted_root_id), so Trash can show and restore it as one unit.
            $now = date('Y-m-d H:i:s');
            $stmt = $db->prepare('
                UPDATE files
                SET deleted_at = :deleted_at, deleted_by = :deleted_by, deleted_root_id = :root_id
                WHERE id = :id AND project_id = :project_id AND deleted_at IS NULL
            ');
            $stmt->execute([
                ':deleted_at' => $now,
                ':deleted_by' => $userId !== null ? (int)$userId : null,
                ':root_id'    => (int)$id,
                ':id'         => (int)$id,
                ':project_id' => (int)$projectId,
            ]);
            $affected = $stmt->rowCount();

            if ((int)$item['is_folder'] === 1) {
                $folderFullPath = ($item['folder_path'] !== '' ? $item['folder_path'] . '/' : '') . $item['filename'];
                $descStmt = $db->prepare("
                    UPDATE files
                    SET deleted_at = :deleted_at, deleted_by = :deleted_by, deleted_root_id = :root_id
                    WHERE project_id = :project_id
                      AND deleted_at IS NULL
                      AND (folder_path = :exact_prefix OR folder_path LIKE :like_prefix ESCAPE '!')
                ");
                $descStmt->execute([
                    ':deleted_at'   => $now,
                    ':deleted_by'   => $userId !== null ? (int)$userId : null,
                    ':root_id'      => (int)$id,
                    ':project_id'   => (int)$projectId,
                    ':exact_prefix' => $folderFullPath,
                    ':like_prefix'  => self::escapeLike($folderFullPath) . '/%',
                ]);
                $affected += $descStmt->rowCount();
            }

            if ($startedTx) {
                $db->commit();
            }

            return [
                'filename'       => $item['filename'],
                'is_folder'      => (int)$item['is_folder'],
                'folder_path'    => $item['folder_path'],
                'affected_count' => $affected,
            ];
        } catch (\Exception $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Trash
    // ------------------------------------------------------------------

    /**
     * Items in a project's Trash: what users actually deleted (one row per delete
     * action), with how many items each contains and their current size.
     * Rows soft-deleted before migration 004 have no deleted_root_id and are
     * listed individually.
     *
     * @param int $projectId
     * @return array
     */
    public static function findTrash($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT f.*, u.name AS deleted_by_name,
                   (SELECT COUNT(*) FROM files d
                     WHERE d.project_id = f.project_id AND d.deleted_root_id = f.id AND d.id <> f.id) AS contained_count,
                   (SELECT COALESCE(SUM(fv.file_size), 0) FROM files d
                     INNER JOIN file_versions fv ON fv.id = d.current_version_id
                     WHERE d.project_id = f.project_id
                       AND (d.id = f.id OR d.deleted_root_id = f.id)) AS total_bytes
            FROM files f
            LEFT JOIN users u ON u.id = f.deleted_by
            WHERE f.project_id = :project_id
              AND f.deleted_at IS NOT NULL
              AND (f.deleted_root_id = f.id OR f.deleted_root_id IS NULL)
            ORDER BY f.deleted_at DESC, f.id DESC
        ');
        $stmt->execute([':project_id' => (int)$projectId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Number of top-level items in Trash.
     *
     * @param int $projectId
     * @return int
     */
    public static function countTrash($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT COUNT(*) FROM files
            WHERE project_id = :project_id
              AND deleted_at IS NOT NULL
              AND (deleted_root_id = id OR deleted_root_id IS NULL)
        ');
        $stmt->execute([':project_id' => (int)$projectId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Lock a Trash item (top-level deleted row) and return it with its member ids.
     * Must be called inside a transaction.
     *
     * @param int $id
     * @param int $projectId
     * @return array|null ['item' => row, 'member_ids' => int[]] (members include the item)
     */
    private static function lockTrashItem($id, $projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT * FROM files
            WHERE id = :id AND project_id = :project_id
              AND deleted_at IS NOT NULL
              AND (deleted_root_id = id OR deleted_root_id IS NULL)
        ' . Database::forUpdateClause());
        $stmt->execute([':id' => (int)$id, ':project_id' => (int)$projectId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item) {
            return null;
        }

        $memberIds = [(int)$item['id']];
        if ($item['deleted_root_id'] !== null) {
            $members = $db->prepare('
                SELECT id FROM files
                WHERE project_id = :project_id AND deleted_root_id = :root_id AND id <> :root_id2 AND deleted_at IS NOT NULL
            ' . Database::forUpdateClause());
            $members->execute([':project_id' => (int)$projectId, ':root_id' => (int)$id, ':root_id2' => (int)$id]);
            foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $memberId) {
                $memberIds[] = (int)$memberId;
            }
        }

        return ['item' => $item, 'member_ids' => $memberIds];
    }

    /**
     * Restore a Trash item (and everything deleted with it) to its original folder.
     *
     * - If the original folder is itself in Trash, the user is asked to restore that first.
     * - If the original folder no longer exists at all, the item is restored to the project root.
     * - If the name is taken by a live item, the restored item is renamed "name (restored).ext".
     * File histories are untouched: rows are un-deleted, nothing is copied.
     *
     * @param int $id
     * @param int $projectId
     * @return array{filename: string, original_name: string, folder_path: string, is_folder: int, restored_count: int, renamed: bool, relocated: bool}
     * @throws \RuntimeException With a user-facing message
     */
    public static function restoreFromTrash($id, $projectId)
    {
        $db = Database::connection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $locked = self::lockTrashItem($id, $projectId);
            if ($locked === null) {
                throw new \RuntimeException('That item is no longer in Trash.');
            }
            $item = $locked['item'];

            $targetFolder = $item['folder_path'];
            $relocated = false;
            if (!self::lockFolderPath($projectId, $targetFolder)) {
                if (self::deletedFolderExists($projectId, $targetFolder)) {
                    throw new \RuntimeException('The folder "' . $targetFolder . '" that contained this item is also in Trash. Restore that folder first.');
                }
                // The original folder is gone for good: restore to the project root
                $targetFolder = '';
                $relocated = true;
            }

            $newName = self::freeName($projectId, $targetFolder, $item['filename'], (int)$item['is_folder'] === 1);
            $now = date('Y-m-d H:i:s');

            // Members of a deleted folder move with it if its path changes
            if ((int)$item['is_folder'] === 1 && ($newName !== $item['filename'] || $targetFolder !== $item['folder_path'])) {
                $oldPrefix = ($item['folder_path'] !== '' ? $item['folder_path'] . '/' : '') . $item['filename'];
                $newPrefix = ($targetFolder !== '' ? $targetFolder . '/' : '') . $newName;
                $memberRows = $db->prepare('SELECT id, folder_path FROM files WHERE id = :id');
                $updatePath = $db->prepare('UPDATE files SET folder_path = :path WHERE id = :id');
                foreach ($locked['member_ids'] as $memberId) {
                    if ($memberId === (int)$item['id']) {
                        continue;
                    }
                    $memberRows->execute([':id' => $memberId]);
                    $member = $memberRows->fetch(PDO::FETCH_ASSOC);
                    if ($member && ($member['folder_path'] === $oldPrefix || strpos($member['folder_path'], $oldPrefix . '/') === 0)) {
                        $updatePath->execute([
                            ':path' => $newPrefix . substr($member['folder_path'], strlen($oldPrefix)),
                            ':id'   => $memberId,
                        ]);
                    }
                }
            }

            // The item itself first (so its children's folder exists), then its members
            $restoreRoot = $db->prepare('
                UPDATE files
                SET deleted_at = NULL, deleted_by = NULL, deleted_root_id = NULL,
                    filename = :filename, folder_path = :folder_path, updated_at = :updated_at
                WHERE id = :id
            ');
            self::executeGuardingDuplicates($restoreRoot, [
                ':filename'    => $newName,
                ':folder_path' => $targetFolder,
                ':updated_at'  => $now,
                ':id'          => (int)$item['id'],
            ], 'An item with the same name already exists in that folder.');

            $restoreMember = $db->prepare('
                UPDATE files SET deleted_at = NULL, deleted_by = NULL, deleted_root_id = NULL, updated_at = :updated_at
                WHERE id = :id
            ');
            foreach ($locked['member_ids'] as $memberId) {
                if ($memberId === (int)$item['id']) {
                    continue;
                }
                self::executeGuardingDuplicates($restoreMember, [':updated_at' => $now, ':id' => $memberId],
                    'Part of this folder conflicts with an item that already exists. Nothing was restored.');
            }

            if ($startedTx) {
                $db->commit();
            }

            return [
                'filename'       => $newName,
                'original_name'  => $item['filename'],
                'folder_path'    => $targetFolder,
                'is_folder'      => (int)$item['is_folder'],
                'restored_count' => count($locked['member_ids']),
                'renamed'        => $newName !== $item['filename'],
                'relocated'      => $relocated,
            ];
        } catch (\Exception $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Permanently delete a Trash item, everything deleted with it, and all their versions.
     *
     * Returns the payload paths so the caller can delete them from disk AFTER commit
     * (if the commit fails, the payloads must still exist).
     *
     * @param int $id
     * @param int $projectId
     * @return array{filename: string, is_folder: int, deleted_count: int, version_count: int, storage_paths: string[]}
     * @throws \RuntimeException
     */
    public static function purgeFromTrash($id, $projectId)
    {
        $db = Database::connection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $locked = self::lockTrashItem($id, $projectId);
            if ($locked === null) {
                throw new \RuntimeException('That item is no longer in Trash.');
            }
            $ids = $locked['member_ids'];
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            $paths = $db->prepare("SELECT storage_path FROM file_versions WHERE file_id IN ({$placeholders})");
            $paths->execute($ids);
            $storagePaths = $paths->fetchAll(PDO::FETCH_COLUMN);
            // Uploads still waiting in an edit conflict for these files go too
            $versionCount = count($storagePaths);
            $storagePaths = array_merge($storagePaths, FileConflict::openPayloadsForFiles($ids));

            // Break the files -> current version reference first, then delete rows;
            // versions and checkpoint references go with them (ON DELETE CASCADE).
            $db->prepare("UPDATE files SET current_version_id = NULL WHERE id IN ({$placeholders})")->execute($ids);
            $db->prepare("DELETE FROM files WHERE id IN ({$placeholders}) AND project_id = ?")
               ->execute(array_merge($ids, [(int)$projectId]));

            if ($startedTx) {
                $db->commit();
            }

            return [
                'filename'      => $locked['item']['filename'],
                'is_folder'     => (int)$locked['item']['is_folder'],
                'deleted_count' => count($ids),
                'version_count' => $versionCount,
                'storage_paths' => $storagePaths,
            ];
        } catch (\Exception $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Whether a folder at this path exists but is in Trash.
     *
     * @param int    $projectId
     * @param string $folderPath
     * @return bool
     */
    private static function deletedFolderExists($projectId, $folderPath)
    {
        if ($folderPath === '') {
            return false;
        }
        $lastSlash = strrpos($folderPath, '/');
        $parent = ($lastSlash === false) ? '' : substr($folderPath, 0, $lastSlash);
        $name = ($lastSlash === false) ? $folderPath : substr($folderPath, $lastSlash + 1);

        $stmt = Database::connection()->prepare('
            SELECT COUNT(*) FROM files
            WHERE project_id = :project_id AND folder_path = :folder_path AND filename = :filename
              AND is_folder = 1 AND deleted_at IS NOT NULL
        ');
        $stmt->execute([':project_id' => (int)$projectId, ':folder_path' => $parent, ':filename' => $name]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * A name not used by any live item in the folder: "x.txt", "x (restored).txt", "x (restored 2).txt", ...
     *
     * @param int    $projectId
     * @param string $folderPath
     * @param string $name
     * @param bool   $isFolder
     * @return string
     */
    public static function freeName($projectId, $folderPath, $name, $isFolder)
    {
        if (!self::existsAnyInFolder($projectId, $folderPath, $name)) {
            return $name;
        }

        $ext = $isFolder ? '' : fileExtension($name);
        $base = ($ext !== '') ? substr($name, 0, -(strlen($ext) + 1)) : $name;

        for ($n = 1; $n < 100; $n++) {
            $suffix = $n === 1 ? ' (restored)' : ' (restored ' . $n . ')';
            $candidate = $base . $suffix . ($ext !== '' ? '.' . $ext : '');
            if (!self::existsAnyInFolder($projectId, $folderPath, $candidate)) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Could not find a free name to restore "' . $name . '".');
    }

    /**
     * Move a live file (not a folder) to another folder and/or name.
     * Used by checkpoint restore to put files back where they were.
     * Must be called inside a transaction that locked the row.
     *
     * @param int    $id
     * @param int    $projectId
     * @param string $folderPath Target folder (must exist)
     * @param string $filename   Target name
     * @return void
     * @throws DuplicateNameException
     */
    public static function moveFile($id, $projectId, $folderPath, $filename)
    {
        $stmt = Database::connection()->prepare('
            UPDATE files SET folder_path = :folder_path, filename = :filename, updated_at = :updated_at
            WHERE id = :id AND project_id = :project_id AND is_folder = 0 AND deleted_at IS NULL
        ');
        self::executeGuardingDuplicates($stmt, [
            ':folder_path' => (string)$folderPath,
            ':filename'    => (string)$filename,
            ':updated_at'  => date('Y-m-d H:i:s'),
            ':id'          => (int)$id,
            ':project_id'  => (int)$projectId,
        ], 'Another item already uses that name.');
    }

    /**
     * Un-delete a single soft-deleted file row (used by checkpoint restore).
     * The caller must have ensured its folder exists. Must run inside a transaction.
     *
     * @param int    $id
     * @param int    $projectId
     * @param string $folderPath
     * @param string $filename
     * @return void
     * @throws DuplicateNameException
     */
    public static function undeleteFileAt($id, $projectId, $folderPath, $filename)
    {
        $stmt = Database::connection()->prepare('
            UPDATE files
            SET deleted_at = NULL, deleted_by = NULL, deleted_root_id = NULL,
                folder_path = :folder_path, filename = :filename, updated_at = :updated_at
            WHERE id = :id AND project_id = :project_id AND is_folder = 0 AND deleted_at IS NOT NULL
        ');
        self::executeGuardingDuplicates($stmt, [
            ':folder_path' => (string)$folderPath,
            ':filename'    => (string)$filename,
            ':updated_at'  => date('Y-m-d H:i:s'),
            ':id'          => (int)$id,
            ':project_id'  => (int)$projectId,
        ], 'Another item already uses that name.');
    }

    /**
     * Find a file row by id in a project, including soft-deleted rows, with a lock.
     *
     * @param int $id
     * @param int $projectId
     * @return array|null
     */
    public static function findAnyByIdForUpdate($id, $projectId)
    {
        $stmt = Database::connection()->prepare('
            SELECT * FROM files WHERE id = :id AND project_id = :project_id
        ' . Database::forUpdateClause());
        $stmt->execute([':id' => (int)$id, ':project_id' => (int)$projectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Get all non-deleted files (not folders) in a project with their current version info.
     *
     * Used for ZIP export. Joins file_versions to get storage_path, original_filename, etc.
     *
     * @param int $projectId
     * @return array
     */
    public static function getAllInProject($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT f.*, fv.storage_path, fv.original_filename, fv.mime_type, fv.file_size
            FROM files f
            INNER JOIN file_versions fv ON fv.id = f.current_version_id
            WHERE f.project_id = :project_id
              AND f.is_folder = 0
              AND f.deleted_at IS NULL
            ORDER BY f.folder_path ASC, f.filename ASC
        ');
        $stmt->execute([':project_id' => (int)$projectId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * All live folder paths in a project (e.g. 'docs', 'docs/specs'), for ZIP exports.
     *
     * @param int $projectId
     * @return string[]
     */
    public static function getFolderPaths($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT folder_path, filename FROM files
            WHERE project_id = :project_id AND is_folder = 1 AND deleted_at IS NULL
            ORDER BY folder_path ASC, filename ASC
        ');
        $stmt->execute([':project_id' => (int)$projectId]);

        $paths = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $paths[] = ($row['folder_path'] !== '' ? $row['folder_path'] . '/' : '') . $row['filename'];
        }
        return $paths;
    }

    /**
     * Check if a file or folder with the given name exists at a specific path.
     *
     * @param int    $projectId
     * @param string $folderPath
     * @param string $filename
     * @param bool   $isFolder
     * @return bool
     */
    public static function existsInFolder($projectId, $folderPath, $filename, $isFolder)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT COUNT(*) FROM files
            WHERE project_id = :project_id
              AND folder_path = :folder_path
              AND filename = :filename
              AND is_folder = :is_folder
              AND deleted_at IS NULL
        ');
        $stmt->execute([
            ':project_id'  => (int)$projectId,
            ':folder_path' => $folderPath,
            ':filename'    => $filename,
            ':is_folder'   => $isFolder ? 1 : 0,
        ]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Check if ANY file or folder with the given name exists at a specific path.
     *
     * @param int    $projectId
     * @param string $folderPath
     * @param string $filename
     * @return bool
     */
    public static function existsAnyInFolder($projectId, $folderPath, $filename)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT COUNT(*) FROM files
            WHERE project_id = :project_id
              AND folder_path = :folder_path
              AND filename = :filename
              AND deleted_at IS NULL
        ');
        $stmt->execute([
            ':project_id'  => (int)$projectId,
            ':folder_path' => $folderPath,
            ':filename'    => $filename,
        ]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Find an existing file (not folder) by name in a folder.
     *
     * @param int    $projectId
     * @param string $folderPath
     * @param string $filename
     * @return array|null
     */
    public static function findByNameInFolder($projectId, $folderPath, $filename)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT * FROM files
            WHERE project_id = :project_id
              AND folder_path = :folder_path
              AND filename = :filename
              AND is_folder = 0
              AND deleted_at IS NULL
        ');
        $stmt->execute([
            ':project_id'  => (int)$projectId,
            ':folder_path' => $folderPath,
            ':filename'    => $filename,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Find an existing file (not folder) by name in a folder with a row lock.
     *
     * @param int    $projectId
     * @param string $folderPath
     * @param string $filename
     * @return array|null
     */
    public static function findByNameInFolderForUpdate($projectId, $folderPath, $filename)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT * FROM files
            WHERE project_id = :project_id
              AND folder_path = :folder_path
              AND filename = :filename
              AND is_folder = 0
              AND deleted_at IS NULL
        ' . Database::forUpdateClause());
        $stmt->execute([
            ':project_id'  => (int)$projectId,
            ':folder_path' => $folderPath,
            ':filename'    => $filename,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }
}
