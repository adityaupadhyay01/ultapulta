<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * Project checkpoints: named snapshots of which version each file was at.
 *
 * A checkpoint stores references to immutable file_versions rows plus each
 * file's folder and name at that moment, so it costs almost no storage.
 */
class Checkpoint
{
    /**
     * Create a checkpoint of every live file's current version.
     *
     * The file list is captured with a single INSERT ... SELECT, so it is a
     * consistent snapshot even while others are uploading.
     *
     * @param int         $projectId
     * @param string      $title
     * @param string|null $description
     * @param int         $userId
     * @param bool        $isAutomatic  true for safety checkpoints made before a restore
     * @return array{id: int, file_count: int, total_bytes: int}
     */
    public static function create($projectId, $title, $description, $userId, $isAutomatic = false)
    {
        $db = Database::connection();
        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $stmt = $db->prepare('
                INSERT INTO project_checkpoints (project_id, title, description, is_automatic, file_count, total_bytes, created_by, created_at)
                VALUES (:project_id, :title, :description, :is_automatic, 0, 0, :created_by, :created_at)
            ');
            $stmt->execute([
                ':project_id'   => (int)$projectId,
                ':title'        => (string)$title,
                ':description'  => ($description !== null && $description !== '') ? (string)$description : null,
                ':is_automatic' => $isAutomatic ? 1 : 0,
                ':created_by'   => (int)$userId,
                ':created_at'   => date('Y-m-d H:i:s'),
            ]);
            $checkpointId = (int)$db->lastInsertId();

            $snapshot = $db->prepare('
                INSERT INTO checkpoint_files (checkpoint_id, file_id, version_id, folder_path, filename)
                SELECT :checkpoint_id, f.id, f.current_version_id, f.folder_path, f.filename
                FROM files f
                WHERE f.project_id = :project_id
                  AND f.is_folder = 0
                  AND f.deleted_at IS NULL
                  AND f.current_version_id IS NOT NULL
            ');
            $snapshot->execute([':checkpoint_id' => $checkpointId, ':project_id' => (int)$projectId]);

            $totals = $db->prepare('
                SELECT COUNT(*) AS file_count, COALESCE(SUM(fv.file_size), 0) AS total_bytes
                FROM checkpoint_files cf
                INNER JOIN file_versions fv ON fv.id = cf.version_id
                WHERE cf.checkpoint_id = :checkpoint_id
            ');
            $totals->execute([':checkpoint_id' => $checkpointId]);
            $row = $totals->fetch(PDO::FETCH_ASSOC);

            $db->prepare('UPDATE project_checkpoints SET file_count = :fc, total_bytes = :tb WHERE id = :id')
               ->execute([':fc' => (int)$row['file_count'], ':tb' => (int)$row['total_bytes'], ':id' => $checkpointId]);

            if ($startedTx) {
                $db->commit();
            }

            return [
                'id'          => $checkpointId,
                'file_count'  => (int)$row['file_count'],
                'total_bytes' => (int)$row['total_bytes'],
            ];
        } catch (\Exception $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Checkpoints of a project, newest first, with how many referenced files still exist.
     *
     * @param int $projectId
     * @return array
     */
    public static function findForProject($projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT c.*, u.name AS creator_name,
                   (SELECT COUNT(*) FROM checkpoint_files cf WHERE cf.checkpoint_id = c.id) AS available_count
            FROM project_checkpoints c
            LEFT JOIN users u ON u.id = c.created_by
            WHERE c.project_id = :project_id
            ORDER BY c.created_at DESC, c.id DESC
        ');
        $stmt->execute([':project_id' => (int)$projectId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param int $id
     * @param int $projectId
     * @return array|null
     */
    public static function find($id, $projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT c.*, u.name AS creator_name
            FROM project_checkpoints c
            LEFT JOIN users u ON u.id = c.created_by
            WHERE c.id = :id AND c.project_id = :project_id
        ');
        $stmt->execute([':id' => (int)$id, ':project_id' => (int)$projectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Files in a checkpoint, compared with the project's current state.
     *
     * status: unchanged | changed | trashed ; moved = 1 when folder/name differ now.
     *
     * @param int $checkpointId
     * @return array
     */
    public static function files($checkpointId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT cf.file_id, cf.version_id, cf.folder_path, cf.filename,
                   fv.version_number, fv.file_size, fv.sha256_hash, fv.storage_path, fv.mime_type, fv.note,
                   f.deleted_at, f.current_version_id, f.folder_path AS current_folder_path, f.filename AS current_filename,
                   cur.version_number AS current_version_number, cur.sha256_hash AS current_sha256
            FROM checkpoint_files cf
            INNER JOIN file_versions fv ON fv.id = cf.version_id
            INNER JOIN files f ON f.id = cf.file_id
            LEFT JOIN file_versions cur ON cur.id = f.current_version_id
            WHERE cf.checkpoint_id = :checkpoint_id
            ORDER BY cf.folder_path ASC, cf.filename ASC
        ');
        $stmt->execute([':checkpoint_id' => (int)$checkpointId]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            if ($row['deleted_at'] !== null) {
                $row['status'] = 'trashed';
            } elseif ((int)$row['current_version_id'] === (int)$row['version_id']
                || (string)$row['current_sha256'] === (string)$row['sha256_hash']) {
                $row['status'] = 'unchanged';
            } else {
                $row['status'] = 'changed';
            }
            $row['moved'] = ($row['current_folder_path'] !== $row['folder_path'] || $row['current_filename'] !== $row['filename']) ? 1 : 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * Live files that are not part of the checkpoint (added since, or re-created).
     *
     * @param int $checkpointId
     * @param int $projectId
     * @return array
     */
    public static function filesAddedSince($checkpointId, $projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT f.id, f.folder_path, f.filename
            FROM files f
            WHERE f.project_id = :project_id
              AND f.is_folder = 0
              AND f.deleted_at IS NULL
              AND NOT EXISTS (
                  SELECT 1 FROM checkpoint_files cf WHERE cf.checkpoint_id = :checkpoint_id AND cf.file_id = f.id
              )
            ORDER BY f.folder_path ASC, f.filename ASC
        ');
        $stmt->execute([':project_id' => (int)$projectId, ':checkpoint_id' => (int)$checkpointId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Delete a checkpoint (never touches files or versions).
     *
     * @param int $id
     * @param int $projectId
     * @return bool
     */
    public static function delete($id, $projectId)
    {
        $stmt = Database::connection()->prepare('DELETE FROM project_checkpoints WHERE id = :id AND project_id = :project_id');
        $stmt->execute([':id' => (int)$id, ':project_id' => (int)$projectId]);
        return $stmt->rowCount() > 0;
    }
}
