<?php

namespace App\Controllers;

use App\Core\Access;
use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Logger;
use App\Core\View;
use App\Models\AuditEvent;
use App\Models\Checkpoint;
use App\Services\CheckpointRestore;
use App\Services\FileDelivery;
use App\Services\UploadRejectedException;

/**
 * Project checkpoints: named snapshots users can inspect, download and restore.
 *
 * Permissions: viewers browse and download; editors create; owners restore and delete.
 */
class CheckpointController
{
    /**
     * List checkpoints and show the "save checkpoint" form.
     *
     * @param int $id Project ID
     * @return void
     */
    public function index($id)
    {
        list($project, $userRole) = Access::requireProject($id, 'viewer');

        View::render('checkpoints/index', [
            'project'     => $project,
            'userRole'    => $userRole,
            'checkpoints' => Checkpoint::findForProject($id),
            'pageTitle'   => $project['name'] . ' - Checkpoints',
        ]);
    }

    /**
     * Create a checkpoint (editor or owner).
     *
     * @param int $id Project ID
     * @return void
     */
    public function store($id)
    {
        list($project, $userRole) = Access::requireProject($id, 'editor');
        CSRF::validateOrFail();

        $listUrl = '/projects/' . (int)$id . '/checkpoints';
        $title = trim(preg_replace('/\s+/u', ' ', (string)($_POST['title'] ?? '')));
        $description = trim((string)($_POST['description'] ?? ''));

        if ($title === '' || mb_strlen($title) > 150) {
            flash('error', 'Give the checkpoint a title of up to 150 characters.');
            redirect($listUrl);
        }
        if (mb_strlen($description) > 2000) {
            flash('error', 'The description must be 2000 characters or fewer.');
            redirect($listUrl);
        }

        try {
            $created = Checkpoint::create($id, $title, $description, Auth::id());
            if ($created['file_count'] === 0) {
                // Nothing to snapshot: do not keep an empty checkpoint around
                Checkpoint::delete($created['id'], $id);
                flash('warning', 'The project has no files yet, so there is nothing to save in a checkpoint.');
                redirect($listUrl);
            }

            AuditEvent::log(Auth::id(), $id, 'checkpoint.create', 'checkpoint', $created['id'], [
                'title' => $title,
                'files' => $created['file_count'],
            ]);

            flash('success', 'Checkpoint "' . $title . '" saved with ' . $created['file_count'] . ' file(s).');
            redirect($listUrl . '/' . $created['id']);
        } catch (\Throwable $e) {
            Logger::exception($e, 'checkpoint.create_failed', ['project_id' => (int)$id]);
            flash('error', 'Could not save the checkpoint. Please try again.');
            redirect($listUrl);
        }
    }

    /**
     * Inspect a checkpoint: its files compared with the project now.
     *
     * @param int $id           Project ID
     * @param int $checkpointId Checkpoint ID
     * @return void
     */
    public function show($id, $checkpointId)
    {
        list($project, $userRole) = Access::requireProject($id, 'viewer');

        $checkpoint = Checkpoint::find($checkpointId, $id);
        if (!$checkpoint) {
            Access::deny(404, 'Checkpoint not found.');
        }

        $files = Checkpoint::files($checkpointId);
        $counts = ['unchanged' => 0, 'changed' => 0, 'trashed' => 0, 'moved' => 0];
        foreach ($files as $file) {
            $counts[$file['status']]++;
            $counts['moved'] += (int)$file['moved'];
        }

        View::render('checkpoints/show', [
            'project'    => $project,
            'userRole'   => $userRole,
            'checkpoint' => $checkpoint,
            'files'      => $files,
            'counts'     => $counts,
            'addedSince' => Checkpoint::filesAddedSince($checkpointId, $id),
            'missing'    => max(0, (int)$checkpoint['file_count'] - count($files)),
            'pageTitle'  => $checkpoint['title'] . ' - Checkpoint',
        ]);
    }

    /**
     * Download the files exactly as they were in the checkpoint, as a ZIP.
     *
     * @param int $id           Project ID
     * @param int $checkpointId Checkpoint ID
     * @return void
     */
    public function download($id, $checkpointId)
    {
        list($project, $userRole) = Access::requireProject($id, 'viewer');

        $checkpoint = Checkpoint::find($checkpointId, $id);
        if (!$checkpoint) {
            Access::deny(404, 'Checkpoint not found.');
        }

        $entries = [];
        foreach (Checkpoint::files($checkpointId) as $file) {
            $entries[] = [
                'source' => $file['storage_path'],
                'name'   => ($file['folder_path'] !== '' ? $file['folder_path'] . '/' : '') . $file['filename'],
                'size'   => (int)$file['file_size'],
            ];
        }

        try {
            FileDelivery::assertZipWithinLimits($entries, (int)config('export.max_zip_bytes', 1073741824), (int)config('export.max_zip_files', 10000));
            $zip = FileDelivery::buildZip($entries);
        } catch (UploadRejectedException $e) {
            flash('error', $e->getMessage());
            redirect('/projects/' . (int)$id . '/checkpoints/' . (int)$checkpointId);
        } catch (\Throwable $e) {
            Logger::exception($e, 'checkpoint.zip_failed', ['project_id' => (int)$id, 'checkpoint_id' => (int)$checkpointId]);
            flash('error', 'Failed to generate the ZIP archive.');
            redirect('/projects/' . (int)$id . '/checkpoints/' . (int)$checkpointId);
        }

        AuditEvent::log(Auth::id(), $id, 'project.export_zip', 'checkpoint', (int)$checkpointId, ['checkpoint' => $checkpoint['title']]);
        FileDelivery::send($zip['path'], FileDelivery::archiveName($project['name'] . '-' . $checkpoint['title']), 'application/zip', true);
    }

    /**
     * Restore the project to a checkpoint (owner only). Non-destructive; see CheckpointRestore.
     *
     * @param int $id           Project ID
     * @param int $checkpointId Checkpoint ID
     * @return void
     */
    public function restore($id, $checkpointId)
    {
        list($project, $userRole) = Access::requireProject($id, 'owner');
        CSRF::validateOrFail();

        $showUrl = '/projects/' . (int)$id . '/checkpoints/' . (int)$checkpointId;
        $checkpoint = Checkpoint::find($checkpointId, $id);
        if (!$checkpoint) {
            Access::deny(404, 'Checkpoint not found.');
        }

        $trashAdded = !empty($_POST['trash_added']);

        try {
            $s = CheckpointRestore::restore($id, $checkpoint, Auth::id(), $trashAdded);

            $parts = [];
            $parts[] = $s['restored_versions'] . ' file(s) set back to their checkpoint version';
            if ($s['unchanged'] > 0) {
                $parts[] = $s['unchanged'] . ' already matched';
            }
            if ($s['recovered_trash'] > 0) {
                $parts[] = $s['recovered_trash'] . ' brought back from Trash';
            }
            if ($s['moved_back'] > 0) {
                $parts[] = $s['moved_back'] . ' moved back to their original location';
            }
            if ($s['kept_in_place'] > 0) {
                $parts[] = $s['kept_in_place'] . ' kept at their current location because the original name is in use';
            }
            if ($s['trashed_added'] > 0) {
                $parts[] = $s['trashed_added'] . ' file(s) added since were moved to Trash';
            }
            if ($s['missing'] > 0) {
                $parts[] = $s['missing'] . ' could not be restored because they were deleted permanently';
            }

            flash('success', 'Restored "' . $checkpoint['title'] . '": ' . implode('; ', $parts)
                . '. A checkpoint of the previous state was saved automatically, so you can undo this.');
            redirect('/projects/' . (int)$id . '/files');
        } catch (UploadRejectedException $e) {
            flash('error', 'Restore stopped: ' . $e->getMessage() . ' Nothing was changed.');
        } catch (\Throwable $e) {
            Logger::exception($e, 'checkpoint.restore_failed', ['project_id' => (int)$id, 'checkpoint_id' => (int)$checkpointId]);
            flash('error', 'The checkpoint could not be restored. Nothing was changed. Please try again.');
        }

        redirect($showUrl);
    }

    /**
     * Delete a checkpoint (owner only). Files and versions are not affected.
     *
     * @param int $id           Project ID
     * @param int $checkpointId Checkpoint ID
     * @return void
     */
    public function delete($id, $checkpointId)
    {
        list($project, $userRole) = Access::requireProject($id, 'owner');
        CSRF::validateOrFail();

        $checkpoint = Checkpoint::find($checkpointId, $id);
        if ($checkpoint && Checkpoint::delete($checkpointId, $id)) {
            AuditEvent::log(Auth::id(), $id, 'checkpoint.delete', 'checkpoint', (int)$checkpointId, ['title' => $checkpoint['title']]);
            flash('success', 'Checkpoint "' . $checkpoint['title'] . '" deleted. Files and their versions were not changed.');
        } else {
            flash('error', 'Checkpoint not found.');
        }

        redirect('/projects/' . (int)$id . '/checkpoints');
    }
}
