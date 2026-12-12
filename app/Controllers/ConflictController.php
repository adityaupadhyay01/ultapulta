<?php

namespace App\Controllers;

use App\Core\Access;
use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Logger;
use App\Core\View;
use App\Models\File;
use App\Models\FileConflict;
use App\Models\FileVersion;
use App\Models\User;
use App\Services\ConflictResolution;
use App\Services\FileDelivery;
use App\Services\TextMerge;
use App\Services\UploadRejectedException;

/**
 * Edit-conflict page: shown when someone replaced a file while another person
 * was working on it. Only the person whose upload conflicted can see and
 * resolve it, and only while they are still an editor or owner.
 */
class ConflictController
{
    /**
     * @param int $id
     * @param int $conflictId
     * @return array [project, role, conflict]
     */
    private function requireConflict($id, $conflictId)
    {
        list($project, $role) = Access::requireProject($id, 'editor');
        $conflict = FileConflict::findOpen($conflictId, $id, Auth::id());
        if (!$conflict) {
            Access::deny(404, 'This conflict does not exist or was already resolved.');
        }
        return [$project, $role, $conflict];
    }

    /**
     * Show the conflict, a comparison and the ways to resolve it.
     *
     * @param int $id         Project ID
     * @param int $conflictId Conflict ID
     * @return void
     */
    public function show($id, $conflictId)
    {
        list($project, $userRole, $conflict) = $this->requireConflict($id, $conflictId);

        $file = File::findById($conflict['file_id'], $id);
        $base = $conflict['base_version_id'] ? FileVersion::find($conflict['base_version_id']) : null;
        // "Theirs" is always the file's newest version (it may have moved on again)
        $theirs = $file && $file['current_version_id'] ? FileVersion::find($file['current_version_id']) : null;
        $theirsAuthor = $theirs ? User::find($theirs['uploaded_by']) : null;

        $filename = $file ? $file['filename'] : $conflict['original_filename'];
        $mine = [
            'mime_type' => $conflict['mime_type'],
            'file_size' => $conflict['file_size'],
        ];

        $diff = null;
        $merge = null;
        if ($theirs && $base && ConflictResolution::isMergeable([$base, $theirs, $mine], $filename)) {
            $baseText = ConflictResolution::readText($base['storage_path']);
            $theirsText = ConflictResolution::readText($theirs['storage_path']);
            $mineText = ConflictResolution::readText($conflict['storage_path']);
            if ($baseText !== null && $theirsText !== null && $mineText !== null) {
                $diff = TextMerge::diffRows($theirsText, $mineText);
                $merge = TextMerge::merge3(
                    $baseText,
                    $theirsText,
                    $mineText,
                    'their version (v' . (int)$theirs['version_number'] . ')',
                    'your version'
                );
            }
        }

        View::render('files/conflict', [
            'project'      => $project,
            'userRole'     => $userRole,
            'conflict'     => $conflict,
            'file'         => $file,
            'filename'     => $filename,
            'base'         => $base,
            'theirs'       => $theirs,
            'theirsAuthor' => $theirsAuthor,
            'diff'         => $diff,
            'merge'        => $merge,
            'pageTitle'    => 'Resolve conflict - ' . $filename,
        ]);
    }

    /**
     * Download the upload that is waiting in the conflict.
     *
     * @param int $id         Project ID
     * @param int $conflictId Conflict ID
     * @return void
     */
    public function download($id, $conflictId)
    {
        list($project, $userRole, $conflict) = $this->requireConflict($id, $conflictId);

        $ext = fileExtension($conflict['original_filename']);
        $stem = ($ext !== '') ? substr($conflict['original_filename'], 0, -(strlen($ext) + 1)) : $conflict['original_filename'];

        try {
            FileDelivery::send($conflict['storage_path'], $stem . '-your-version' . ($ext !== '' ? '.' . $ext : ''), $conflict['mime_type']);
        } catch (\RuntimeException $e) {
            Access::deny(404, 'Your uploaded file could not be found.');
        }
    }

    /**
     * Apply the chosen resolution.
     *
     * @param int $id         Project ID
     * @param int $conflictId Conflict ID
     * @return void
     */
    public function resolve($id, $conflictId)
    {
        list($project, $userRole, $conflict) = $this->requireConflict($id, $conflictId);
        CSRF::validateOrFail();

        $pageUrl = '/projects/' . (int)$id . '/conflicts/' . (int)$conflictId;
        $action = (string)($_POST['action'] ?? '');

        try {
            $result = ConflictResolution::resolve(
                $id,
                $conflictId,
                Auth::id(),
                $action,
                (int)($_POST['expected_current_version_id'] ?? 0),
                isset($_POST['merged_text']) ? (string)$_POST['merged_text'] : null,
                $_POST['note'] ?? null
            );
        } catch (UploadRejectedException $e) {
            flash('error', $e->getMessage());
            redirect($pageUrl);
        } catch (\Throwable $e) {
            Logger::exception($e, 'conflict.resolve_failed', ['project_id' => (int)$id, 'conflict_id' => (int)$conflictId]);
            flash('error', 'The conflict could not be resolved. Nothing was changed. Please try again.');
            redirect($pageUrl);
        }

        $fileUrl = '/projects/' . (int)$id . '/files/' . (int)$result['file_id'];
        switch ($result['action']) {
            case 'moved':
                flash('warning', 'Another new version of "' . $result['filename'] . '" was saved while you were deciding. Nothing was saved yet: review the newest version below.');
                redirect($pageUrl);
                break;
            case 'theirs':
                flash('success', 'Kept the newer version of "' . $result['filename'] . '". Your upload was discarded.');
                redirect($fileUrl . '/history');
                break;
            case 'both':
                flash('success', 'Kept both: your version was saved as "' . $result['filename'] . '".');
                redirect($fileUrl . '/preview');
                break;
            case 'merged':
                flash('success', 'Saved the combined text as version ' . $result['version_number'] . ' of "' . $result['filename'] . '".');
                redirect($fileUrl . '/history');
                break;
            default:
                flash('success', 'Saved your version as version ' . $result['version_number'] . ' of "' . $result['filename'] . '". The other version is still in the history.');
                redirect($fileUrl . '/history');
        }
    }
}
