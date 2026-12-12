<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * Project model.
 *
 * Handles all database operations for projects including CRUD,
 * membership checks, storage usage, soft-deletion, and recovery.
 */
class Project
{
    /**
     * Find a project by ID (excludes soft-deleted projects).
     *
     * @param int $id
     * @return array|null
     */
    public static function find($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM projects WHERE id = :id AND deleted_at IS NULL');
        $stmt->execute([':id' => (int)$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Find a project by ID including soft-deleted ones.
     *
     * @param int $id
     * @return array|null
     */
    public static function findWithDeleted($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM projects WHERE id = :id');
        $stmt->execute([':id' => (int)$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Get all active projects accessible to a user (owned or member).
     *
     * Returns project data plus the user's role. Only non-deleted projects.
     * Ordered by updated_at DESC.
     *
     * @param int $userId
     * @return array
     */
    public static function findForUser($userId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT p.*, pm.role,
                   (SELECT COUNT(*) FROM project_members WHERE project_id = p.id) AS member_count
            FROM projects p
            INNER JOIN project_members pm ON pm.project_id = p.id AND pm.user_id = :user_id
            WHERE p.deleted_at IS NULL
            ORDER BY p.updated_at DESC
        ');
        $stmt->execute([':user_id' => (int)$userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get soft-deleted projects owned by a user within the retention window.
     *
     * @param int $ownerId
     * @param int $retentionDays
     * @return array
     */
    public static function findDeletedForOwner($ownerId, $retentionDays = 30)
    {
        $db = Database::connection();
        $cutoff = date('Y-m-d H:i:s', strtotime('-' . max(1, (int)$retentionDays) . ' days'));
        $stmt = $db->prepare('
            SELECT *
            FROM projects
            WHERE owner_id = :owner_id
              AND deleted_at IS NOT NULL
              AND deleted_at >= :cutoff
            ORDER BY deleted_at DESC
        ');
        $stmt->execute([
            ':owner_id' => (int)$ownerId,
            ':cutoff'   => $cutoff,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Create a new project and add the owner as a project member.
     *
     * Uses a transaction to ensure both inserts succeed or neither does.
     *
     * @param string $name
     * @param string $description
     * @param int    $ownerId
     * @return int The new project ID
     */
    public static function create($name, $description, $ownerId)
    {
        $db = Database::connection();
        $db->beginTransaction();

        try {
            $now = date('Y-m-d H:i:s');

            $stmt = $db->prepare('
                INSERT INTO projects (name, description, owner_id, created_at, updated_at)
                VALUES (:name, :description, :owner_id, :created_at, :updated_at)
            ');
            $stmt->execute([
                ':name'        => $name,
                ':description' => $description,
                ':owner_id'    => (int)$ownerId,
                ':created_at'  => $now,
                ':updated_at'  => $now,
            ]);

            $projectId = (int) $db->lastInsertId();

            $stmt = $db->prepare('
                INSERT INTO project_members (project_id, user_id, role, created_at)
                VALUES (:project_id, :user_id, :role, :created_at)
            ');
            $stmt->execute([
                ':project_id' => $projectId,
                ':user_id'    => (int)$ownerId,
                ':role'       => 'owner',
                ':created_at' => $now,
            ]);

            $db->commit();

            return $projectId;
        } catch (\Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Update project name and description.
     *
     * @param int    $id
     * @param string $name
     * @param string $description
     * @return void
     */
    public static function update($id, $name, $description)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            UPDATE projects
            SET name = :name, description = :description, updated_at = :updated_at
            WHERE id = :id AND deleted_at IS NULL
        ');
        $stmt->execute([
            ':name'        => $name,
            ':description' => $description,
            ':updated_at'  => date('Y-m-d H:i:s'),
            ':id'          => (int)$id,
        ]);
    }

    /**
     * Soft-delete a project by setting deleted_at.
     *
     * @param int $id
     * @return void
     */
    public static function softDelete($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('UPDATE projects SET deleted_at = :deleted_at WHERE id = :id AND deleted_at IS NULL');
        $stmt->execute([
            ':deleted_at' => date('Y-m-d H:i:s'),
            ':id'         => (int)$id,
        ]);
    }

    /**
     * Restore a soft-deleted project.
     *
     * @param int $id
     * @return void
     */
    public static function restore($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            UPDATE projects
            SET deleted_at = NULL, updated_at = :updated_at
            WHERE id = :id AND deleted_at IS NOT NULL
        ');
        $stmt->execute([
            ':updated_at' => date('Y-m-d H:i:s'),
            ':id'         => (int)$id,
        ]);
    }

    /**
     * Get the role of a user in an active (non-deleted) project.
     *
     * @param int $projectId
     * @param int $userId
     * @return string|null 'owner', 'editor', 'viewer', or null if not a member
     */
    public static function getMemberRole($projectId, $userId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT pm.role
            FROM project_members pm
            INNER JOIN projects p ON p.id = pm.project_id
            WHERE pm.project_id = :project_id
              AND pm.user_id = :user_id
              AND p.deleted_at IS NULL
        ');
        $stmt->execute([
            ':project_id' => (int)$projectId,
            ':user_id'    => (int)$userId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $row['role'] : null;
    }

    /**
     * Check if a user is the owner of an active project.
     *
     * @param int $projectId
     * @param int $userId
     * @return bool
     */
    public static function isOwner($projectId, $userId)
    {
        return self::getMemberRole($projectId, $userId) === 'owner';
    }

    /**
     * Update the updated_at timestamp on a project.
     *
     * @param int $projectId
     * @return void
     */
    public static function touch($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('UPDATE projects SET updated_at = :updated_at WHERE id = :id');
        $stmt->execute([
            ':updated_at' => date('Y-m-d H:i:s'),
            ':id'         => (int)$projectId,
        ]);
    }

    /**
     * Calculate project storage usage across active files and all historical versions.
     *
     * @param int $projectId
     * @return array{active_bytes: int, total_version_bytes: int, file_count: int, version_count: int}
     */
    public static function getStorageUsage($projectId)
    {
        $db = Database::connection();

        $activeStmt = $db->prepare('
            SELECT COUNT(f.id) AS file_count, COALESCE(SUM(fv.file_size), 0) AS active_bytes
            FROM files f
            INNER JOIN file_versions fv ON fv.id = f.current_version_id
            WHERE f.project_id = :project_id
              AND f.is_folder = 0
              AND f.deleted_at IS NULL
        ');
        $activeStmt->execute([':project_id' => (int)$projectId]);
        $active = $activeStmt->fetch(PDO::FETCH_ASSOC);

        $historyStmt = $db->prepare('
            SELECT COUNT(fv.id) AS version_count, COALESCE(SUM(fv.file_size), 0) AS total_version_bytes
            FROM file_versions fv
            INNER JOIN files f ON f.id = fv.file_id
            WHERE f.project_id = :project_id
              AND f.is_folder = 0
        ');
        $historyStmt->execute([':project_id' => (int)$projectId]);
        $history = $historyStmt->fetch(PDO::FETCH_ASSOC);

        // Files in Trash still occupy storage (all their versions are kept)
        $trashStmt = $db->prepare('
            SELECT COUNT(DISTINCT f.id) AS trash_files, COALESCE(SUM(fv.file_size), 0) AS trash_bytes
            FROM files f
            INNER JOIN file_versions fv ON fv.file_id = f.id
            WHERE f.project_id = :project_id
              AND f.is_folder = 0
              AND f.deleted_at IS NOT NULL
        ');
        $trashStmt->execute([':project_id' => (int)$projectId]);
        $trash = $trashStmt->fetch(PDO::FETCH_ASSOC);

        $totalBytes = (int)($history['total_version_bytes'] ?? 0);
        $activeBytes = (int)($active['active_bytes'] ?? 0);
        $trashBytes = (int)($trash['trash_bytes'] ?? 0);

        return [
            'active_bytes'        => $activeBytes,
            'file_count'          => (int)($active['file_count'] ?? 0),
            'total_version_bytes' => $totalBytes,
            'version_count'       => (int)($history['version_count'] ?? 0),
            // Older versions of live files (total minus current versions minus Trash)
            'history_bytes'       => max(0, $totalBytes - $activeBytes - $trashBytes),
            'trash_bytes'         => $trashBytes,
            'trash_file_count'    => (int)($trash['trash_files'] ?? 0),
        ];
    }
}
