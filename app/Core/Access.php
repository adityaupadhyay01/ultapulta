<?php

namespace App\Core;

use App\Models\Project;

/**
 * Project authorization checks shared by all project-scoped controllers.
 *
 * Every protected route calls Access::requireProject() before doing anything
 * else. The member's role is read from the database on every request, so
 * removing a collaborator or changing a role takes effect immediately.
 */
class Access
{
    /** Role hierarchy: a higher level includes everything a lower level may do. */
    const ROLE_LEVELS = [
        'viewer' => 1,
        'editor' => 2,
        'owner'  => 3,
    ];

    /**
     * Require login, an active project, membership, and at least $minRole.
     *
     * Responds 404 (unknown or deleted project) or 403 (not a member / role too low)
     * and stops the request otherwise.
     *
     * @param int    $projectId
     * @param string $minRole 'viewer', 'editor' or 'owner'
     * @return array [project row, role string]
     */
    public static function requireProject($projectId, $minRole = 'viewer')
    {
        Auth::requireLogin();

        $project = Project::find($projectId);
        if (!$project) {
            self::deny(404, 'Project not found or has been removed.');
        }

        $role = Project::getMemberRole($projectId, Auth::id());
        if (!$role) {
            Logger::warning('security.access_denied', ['project_id' => (int)$projectId, 'reason' => 'not_member']);
            self::deny(403, 'You do not have access to this project.');
        }

        if (!self::roleAtLeast($role, $minRole)) {
            Logger::warning('security.access_denied', [
                'project_id' => (int)$projectId,
                'reason'     => 'insufficient_role',
                'role'       => $role,
                'required'   => $minRole,
            ]);
            self::deny(403, $minRole === 'owner'
                ? 'Only the project owner can perform this action.'
                : 'You do not have sufficient permissions to perform this action.');
        }

        return [$project, $role];
    }

    /**
     * @param string $role
     * @param string $minRole
     * @return bool
     */
    public static function roleAtLeast($role, $minRole)
    {
        $have = self::ROLE_LEVELS[$role] ?? 0;
        $need = self::ROLE_LEVELS[$minRole] ?? 1;
        return $have >= $need;
    }

    /**
     * Stop the request with a 403/404 page (or JSON for AJAX callers).
     *
     * @param int    $status
     * @param string $message
     * @return void
     */
    public static function deny($status, $message)
    {
        if (wantsJson()) {
            jsonResponse(['ok' => false, 'error' => $message], $status);
        }

        http_response_code($status);
        View::render($status === 404 ? 'errors/404' : 'errors/403', [
            'message'   => $message,
            'pageTitle' => $status . ($status === 404 ? ' - Not Found' : ' - Forbidden'),
        ]);
        exit;
    }
}
