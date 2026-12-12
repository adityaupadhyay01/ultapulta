<?php

namespace App\Services;

use App\Core\Database;
use App\Models\AuditEvent;
use App\Models\Checkpoint;
use App\Models\File;
use App\Models\FileVersion;
use App\Models\Project;

/**
 * Restores a project to a checkpoint without destroying anything.
 *
 * Steps:
 *  1. Save an automatic "Before restoring ..." checkpoint (so the restore can be undone).
 *  2. In one transaction, for every file in the checkpoint:
 *       - bring it back from Trash if it was deleted;
 *       - move it back to its checkpoint folder/name if that spot is free;
 *       - if its content differs, copy the checkpoint version in as a NEW version.
 *  3. Optionally move files added since the checkpoint to Trash (recoverable).
 *
 * Files deleted permanently since the checkpoint cannot be brought back (their
 * versions no longer exist); the result reports how many are missing.
 */
class CheckpointRestore
{
    /**
     * @param int   $projectId
     * @param array $checkpoint      project_checkpoints row
     * @param int   $userId
     * @param bool  $trashAddedFiles Move files that are not in the checkpoint to Trash
     * @return array Summary counts and the safety checkpoint id
     * @throws UploadRejectedException|\Throwable
     */
    public static function restore($projectId, array $checkpoint, $userId, $trashAddedFiles = false)
    {
        $projectId = (int)$projectId;
        $checkpointId = (int)$checkpoint['id'];
        $title = (string)$checkpoint['title'];

        // 1. Safety net, committed on its own before anything changes
        $safety = Checkpoint::create(
            $projectId,
            mb_substr('Before restoring "' . $title . '"', 0, 150),
            'Saved automatically before the project was restored to the checkpoint "' . $title . '".',
            $userId,
            true
        );

        $summary = [
            'restored_versions' => 0,
            'unchanged'         => 0,
            'recovered_trash'   => 0,
            'moved_back'        => 0,
            'kept_in_place'     => 0,
            'renamed'           => 0,
            'trashed_added'     => 0,
            'missing'           => max(0, (int)$checkpoint['file_count'] - count(Checkpoint::files($checkpointId))),
            'safety_checkpoint' => $safety['id'],
        ];

        $createdPaths = [];
        $note = mb_substr('Restored from checkpoint "' . $title . '"', 0, 500);

        Database::beginTransaction();
        try {
            foreach (Checkpoint::files($checkpointId) as $entry) {
                $fileId = (int)$entry['file_id'];
                $file = File::findAnyByIdForUpdate($fileId, $projectId);
                $version = FileVersion::findForFile($entry['version_id'], $fileId);
                if (!$file || !$version) {
                    $summary['missing']++;
                    continue;
                }

                $targetFolder = (string)$entry['folder_path'];
                $targetName = (string)$entry['filename'];

                if ($file['deleted_at'] !== null) {
                    // Back from Trash, at its checkpoint location (or a free variant of its name)
                    FileVersioning::ensureFolderPath($projectId, $targetFolder, $userId);
                    $name = File::freeName($projectId, $targetFolder, $targetName, false);
                    File::undeleteFileAt($fileId, $projectId, $targetFolder, $name);
                    $summary['recovered_trash']++;
                    if ($name !== $targetName) {
                        $summary['renamed']++;
                    }
                } elseif ($file['folder_path'] !== $targetFolder || $file['filename'] !== $targetName) {
                    // Renamed or moved since: put it back if nobody else uses that spot now
                    FileVersioning::ensureFolderPath($projectId, $targetFolder, $userId);
                    if (!File::existsAnyInFolder($projectId, $targetFolder, $targetName)) {
                        File::moveFile($fileId, $projectId, $targetFolder, $targetName);
                        $summary['moved_back']++;
                    } else {
                        $summary['kept_in_place']++;
                    }
                }

                // Re-read the locked row (location/deletion may have changed above)
                $locked = File::findAnyByIdForUpdate($fileId, $projectId);
                $result = FileVersioning::copyVersionAsCurrent(
                    $projectId,
                    $locked,
                    $version,
                    $userId,
                    $note,
                    'checkpoint.file_restore',
                    ['checkpoint' => $title],
                    $createdPaths
                );

                if ($result['result'] === FileVersioning::UNCHANGED) {
                    $summary['unchanged']++;
                } else {
                    $summary['restored_versions']++;
                }
            }

            if ($trashAddedFiles) {
                foreach (Checkpoint::filesAddedSince($checkpointId, $projectId) as $added) {
                    File::softDeleteRecursive((int)$added['id'], $projectId, $userId);
                    $summary['trashed_added']++;
                }
            }

            Project::touch($projectId);
            AuditEvent::log($userId, $projectId, 'checkpoint.restore', 'checkpoint', $checkpointId, [
                'title'   => $title,
                'changed' => $summary['restored_versions'] + $summary['recovered_trash'] + $summary['moved_back'] + $summary['trashed_added'],
                'safety_checkpoint' => $safety['id'],
            ]);

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBackIfActive();
            foreach ($createdPaths as $path) {
                Storage::discard($path);
            }
            throw $e;
        }

        return $summary;
    }
}
