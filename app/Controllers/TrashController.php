<?php

namespace App\Controllers;

use App\Core\Access;
use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Logger;
use App\Core\View;
use App\Models\AuditEvent;
use App\Models\File;
use App\Models\Project;
use App\Services\Storage;

/**
 * Trash: deleted files and folders, kept with their full version history.
 *
 * - Editors and owners can see Trash and restore items.
 * - Only the owner can delete an item permanently; that is the only action
 *   that removes file versions from disk (besides purging a deleted project).
 * - Items are NOT removed automatically unless TRASH_RETENTION_DAYS is set
 *   (see bin/purge-deleted.php).
 */
class TrashController
{
    /**
     * List Trash items.
     *
     * @param int $id Project ID
     * @return void
     */
    public function index($id)
    {
        list($project, $userRole) = Access::requireProject($id, 'editor');

        View::render('files/trash', [
            'project'       => $project,
            'userRole'      => $userRole,
            'items'         => File::findTrash($id),
            'retentionDays' => (int)config('trash_retention_days', 0),
            'pageTitle'     => $project['name'] . ' - Trash',
        ]);
    }

    /**
     * Restore a Trash item (and everything that was deleted with it).
     *
     * @param int $id     Project ID
     * @param int $fileId Trash item ID
     * @return void
     */
    public function restore($id, $fileId)
    {
        list($project, $userRole) = Access::requireProject($id, 'editor');
        CSRF::validateOrFail();

        $trashUrl = '/projects/' . (int)$id . '/trash';

        try {
            $result = File::restoreFromTrash($fileId, $id);
            Project::touch($id);

            AuditEvent::log(Auth::id(), $id, $result['is_folder'] ? 'folder.restore_trash' : 'file.restore_trash', 'file', (int)$fileId, [
                'filename'       => $result['filename'],
                'path'           => $result['folder_path'],
                'restored_count' => $result['restored_count'],
            ]);

            $where = $result['folder_path'] === '' ? 'the project root' : '"' . $result['folder_path'] . '"';
            $message = 'Restored "' . $result['filename'] . '" to ' . $where . '.';
            if ($result['is_folder'] && $result['restored_count'] > 1) {
                $message .= ' ' . ($result['restored_count'] - 1) . ' item(s) inside it were restored too.';
            }
            if ($result['renamed']) {
                $message .= ' It was renamed because "' . $result['original_name'] . '" is already in use.';
            }
            if ($result['relocated']) {
                $message .= ' Its original folder no longer exists, so it was placed in the project root.';
            }

            flash('success', $message);
            redirect('/projects/' . (int)$id . '/files' . ($result['folder_path'] !== '' ? '?path=' . urlencode($result['folder_path']) : ''));
        } catch (\PDOException $e) {
            Logger::exception($e, 'trash.restore_failed', ['project_id' => (int)$id, 'file_id' => (int)$fileId]);
            flash('error', 'Could not restore the item. Please try again.');
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }

        redirect($trashUrl);
    }

    /**
     * Permanently delete a Trash item and all of its versions (owner only).
     *
     * @param int $id     Project ID
     * @param int $fileId Trash item ID
     * @return void
     */
    public function purge($id, $fileId)
    {
        list($project, $userRole) = Access::requireProject($id, 'owner');
        CSRF::validateOrFail();

        $trashUrl = '/projects/' . (int)$id . '/trash';

        // Explicit confirmation field, in addition to the browser confirm dialog
        if (($_POST['confirm'] ?? '') !== 'delete') {
            flash('error', 'Permanent deletion was not confirmed.');
            redirect($trashUrl);
        }

        try {
            $result = File::purgeFromTrash($fileId, $id);

            // Payloads are removed only after the database commit succeeded
            $removed = 0;
            foreach ($result['storage_paths'] as $path) {
                if (Storage::discard($path)) {
                    $removed++;
                }
            }

            AuditEvent::log(Auth::id(), $id, 'file.purge', 'file', (int)$fileId, [
                'filename'      => $result['filename'],
                'items'         => $result['deleted_count'],
                'versions'      => $result['version_count'],
                'payloads'      => $removed,
            ]);

            flash('success', 'Permanently deleted "' . $result['filename'] . '" (' . $result['deleted_count'] . ' item(s), '
                . $result['version_count'] . ' version(s)). This cannot be undone.');
        } catch (\PDOException $e) {
            Logger::exception($e, 'trash.purge_failed', ['project_id' => (int)$id, 'file_id' => (int)$fileId]);
            flash('error', 'Could not delete the item permanently. Nothing was removed.');
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }

        redirect($trashUrl);
    }
}
