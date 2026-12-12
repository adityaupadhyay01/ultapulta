<?php

namespace App\Controllers;

use App\Core\Access;
use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Logger;
use App\Core\View;
use App\Models\AuditEvent;
use App\Models\Project;

/**
 * ProjectController handles project CRUD, activity timeline, and recovery operations.
 *
 * All actions require authentication. Project settings and
 * mutation actions (update, delete, restore) require owner role.
 */
class ProjectController
{
    /**
     * List all active projects and recoverable deleted projects for the current user.
     *
     * @return void
     */
    public function index()
    {
        Auth::requireLogin();

        $userId = Auth::id();
        $projects = Project::findForUser($userId);
        $retentionDays = config('deleted_retention_days', 30);
        $deletedProjects = Project::findDeletedForOwner($userId, $retentionDays);

        View::render('projects/index', [
            'projects'        => $projects,
            'deletedProjects' => $deletedProjects,
            'retentionDays'   => $retentionDays,
            'pageTitle'       => 'Your Projects',
        ]);
    }

    /**
     * Show the create project form.
     *
     * @return void
     */
    public function create()
    {
        Auth::requireLogin();

        View::render('projects/create', [
            'pageTitle' => 'New Project',
        ]);
    }

    /**
     * Handle project creation (POST).
     *
     * @return void
     */
    public function store()
    {
        Auth::requireLogin();
        CSRF::validateOrFail();

        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');

        // Validate name
        if ($name === '' || mb_strlen($name) > 255) {
            flash('error', 'Project name is required and must be under 255 characters.');
            redirect('/projects/create');
            return;
        }

        // Validate description
        if (mb_strlen($description) > 2000) {
            flash('error', 'Description must be under 2000 characters.');
            redirect('/projects/create');
            return;
        }

        $projectId = Project::create($name, $description, Auth::id());

        AuditEvent::log(Auth::id(), $projectId, 'project.create', 'project', $projectId, [
            'name' => $name,
        ]);

        flash('success', 'Project created successfully.');
        redirect('/projects/' . $projectId . '/files');
    }

    /**
     * Show project activity timeline (any project member).
     *
     * @param int $id Project ID
     * @return void
     */
    public function activity($id)
    {
        list($project, $userRole) = Access::requireProject($id, 'viewer');

        $filters = \App\Helpers\ActivityPresenter::FILTERS;
        $filter = (string)($_GET['type'] ?? '');
        if (!isset($filters[$filter])) {
            $filter = '';
        }
        $beforeId = (int)($_GET['before'] ?? 0);
        $pageSize = 50;

        // Fetch one extra row to know whether an "Older" page exists
        $events = AuditEvent::getForProject($id, $pageSize + 1, $beforeId ?: null, $filters[$filter][1]);
        $hasMore = count($events) > $pageSize;
        $events = array_slice($events, 0, $pageSize);

        View::render('projects/activity', [
            'project'      => $project,
            'events'       => $events,
            'userRole'     => $userRole,
            'storageUsage' => Project::getStorageUsage($id),
            'filters'      => $filters,
            'filter'       => $filter,
            'beforeId'     => $beforeId,
            'nextBefore'   => $hasMore ? (int)end($events)['id'] : null,
            'pageTitle'    => 'Activity - ' . $project['name'],
        ]);
    }

    /**
     * Show project settings (owner only).
     *
     * @param int $id Project ID
     * @return void
     */
    public function settings($id)
    {
        list($project) = Access::requireProject($id, 'owner');

        $storageUsage = Project::getStorageUsage($id);
        $retentionDays = config('deleted_retention_days', 30);

        View::render('projects/settings', [
            'project'       => $project,
            'storageUsage'  => $storageUsage,
            'retentionDays' => $retentionDays,
            'pageTitle'     => 'Settings - ' . $project['name'],
        ]);
    }

    /**
     * Handle project update (POST, owner only).
     *
     * @param int $id Project ID
     * @return void
     */
    public function update($id)
    {
        Auth::requireLogin();
        CSRF::validateOrFail();

        list($project) = Access::requireProject($id, 'owner');

        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');

        // Validate name
        if ($name === '' || mb_strlen($name) > 255) {
            flash('error', 'Project name is required and must be under 255 characters.');
            redirect('/projects/' . $id . '/settings');
            return;
        }

        // Validate description
        if (mb_strlen($description) > 2000) {
            flash('error', 'Description must be under 2000 characters.');
            redirect('/projects/' . $id . '/settings');
            return;
        }

        Project::update($id, $name, $description);

        AuditEvent::log(Auth::id(), $id, 'project.update', 'project', $id, [
            'name' => $name,
        ]);

        flash('success', 'Project settings updated.');
        redirect('/projects/' . $id . '/settings');
    }

    /**
     * Handle project soft-deletion (POST, owner only).
     *
     * @param int $id Project ID
     * @return void
     */
    public function delete($id)
    {
        Auth::requireLogin();
        CSRF::validateOrFail();

        list($project) = Access::requireProject($id, 'owner');

        Project::softDelete($id);

        AuditEvent::log(Auth::id(), $id, 'project.delete', 'project', $id, [
            'name' => $project['name'],
        ]);

        $retentionDays = config('deleted_retention_days', 30);
        flash('success', 'Project deleted. It can be recovered within ' . $retentionDays . ' days before permanent removal.');
        redirect('/projects');
    }

    /**
     * Restore a soft-deleted project within the retention period (POST, owner only).
     *
     * @param int $id Project ID
     * @return void
     */
    public function restore($id)
    {
        Auth::requireLogin();
        CSRF::validateOrFail();

        $project = Project::findWithDeleted($id);
        if (!$project || empty($project['deleted_at'])) {
            http_response_code(404);
            View::render('errors/404', ['pageTitle' => 'Not Found']);
            return;
        }

        if ((int)$project['owner_id'] !== (int)Auth::id()) {
            Logger::warning('security.access_denied', ['project_id' => (int)$id]);
            http_response_code(403);
            View::render('errors/403', ['pageTitle' => 'Forbidden']);
            return;
        }

        $retentionDays = config('deleted_retention_days', 30);
        $cutoff = strtotime('-' . max(1, (int)$retentionDays) . ' days');
        if (strtotime($project['deleted_at']) < $cutoff) {
            flash('error', 'Retention window expired; this project can no longer be recovered.');
            redirect('/projects');
            return;
        }

        Project::restore($id);

        AuditEvent::log(Auth::id(), $id, 'project.restore', 'project', $id, [
            'name' => $project['name'],
        ]);

        flash('success', 'Project "' . $project['name'] . '" has been restored.');
        redirect('/projects/' . $id . '/files');
    }
}
