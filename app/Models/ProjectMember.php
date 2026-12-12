<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * ProjectMember model.
 *
 * Manages project collaborators, roles, and membership status.
 */
class ProjectMember
{
    /**
     * Get all members for a project including user profile information.
     *
     * Ordered by role priority (owner first, then editor, then viewer), then by name.
     *
     * @param int $projectId
     * @return array
     */
    public static function findByProject($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT pm.id, pm.project_id, pm.user_id, pm.role, pm.created_at,
                   u.name, u.email
            FROM project_members pm
            INNER JOIN users u ON u.id = pm.user_id
            WHERE pm.project_id = :project_id
            ORDER BY 
                CASE pm.role 
                    WHEN \'owner\' THEN 1 
                    WHEN \'editor\' THEN 2 
                    WHEN \'viewer\' THEN 3 
                    ELSE 4 
                END ASC,
                u.name ASC
        ');
        $stmt->execute([':project_id' => $projectId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Find a membership record by ID.
     *
     * @param int $id
     * @return array|null
     */
    public static function find($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM project_members WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Find a membership record for a specific user within a project.
     *
     * @param int $projectId
     * @param int $userId
     * @return array|null
     */
    public static function findByProjectAndUser($projectId, $userId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT * FROM project_members 
            WHERE project_id = :project_id AND user_id = :user_id
        ');
        $stmt->execute([
            ':project_id' => $projectId,
            ':user_id'    => $userId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Add a user to a project with a specific role.
     *
     * @param int    $projectId
     * @param int    $userId
     * @param string $role      'owner', 'editor', or 'viewer'
     * @return int The new member ID
     */
    public static function add($projectId, $userId, $role = 'viewer')
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            INSERT INTO project_members (project_id, user_id, role, created_at)
            VALUES (:project_id, :user_id, :role, :created_at)
        ');
        $stmt->execute([
            ':project_id' => $projectId,
            ':user_id'    => $userId,
            ':role'       => $role,
            ':created_at' => date('Y-m-d H:i:s'),
        ]);

        return (int)$db->lastInsertId();
    }

    /**
     * Update a collaborator's role.
     *
     * Note: Changing a role to 'owner' is not allowed through this method
     * to preserve single-ownership guarantees.
     *
     * @param int    $id   Membership ID
     * @param string $role 'editor' or 'viewer'
     * @return void
     */
    public static function updateRole($id, $role)
    {
        if (!in_array($role, ['editor', 'viewer'])) {
            throw new \InvalidArgumentException('Role must be either editor or viewer.');
        }

        $db = Database::connection();
        $stmt = $db->prepare('UPDATE project_members SET role = :role WHERE id = :id');
        $stmt->execute([
            ':role' => $role,
            ':id'   => $id,
        ]);
    }

    /**
     * Remove a collaborator from a project.
     *
     * @param int $id Membership ID
     * @return void
     */
    public static function remove($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('DELETE FROM project_members WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    /**
     * Count active members in a project.
     *
     * @param int $projectId
     * @return int
     */
    public static function countByProject($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT COUNT(*) FROM project_members WHERE project_id = :project_id');
        $stmt->execute([':project_id' => $projectId]);

        return (int)$stmt->fetchColumn();
    }
}
