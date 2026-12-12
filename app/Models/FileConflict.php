<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * An upload that could not be applied because someone else saved a newer
 * version first. It waits here until its uploader resolves it.
 */
class FileConflict
{
    /** Allowed resolutions */
    const RESOLUTIONS = ['theirs', 'mine', 'both', 'merged'];

    /**
     * @param array $data project_id, file_id, user_id, base_version_id, theirs_version_id,
     *                    storage_path, original_filename, mime_type, file_size, sha256_hash, note
     * @return int New conflict id
     */
    public static function create(array $data)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            INSERT INTO file_conflicts
                (project_id, file_id, user_id, base_version_id, theirs_version_id, storage_path,
                 original_filename, mime_type, file_size, sha256_hash, note, created_at)
            VALUES
                (:project_id, :file_id, :user_id, :base_version_id, :theirs_version_id, :storage_path,
                 :original_filename, :mime_type, :file_size, :sha256_hash, :note, :created_at)
        ');
        $stmt->execute([
            ':project_id'        => (int)$data['project_id'],
            ':file_id'           => (int)$data['file_id'],
            ':user_id'           => (int)$data['user_id'],
            ':base_version_id'   => $data['base_version_id'] !== null ? (int)$data['base_version_id'] : null,
            ':theirs_version_id' => $data['theirs_version_id'] !== null ? (int)$data['theirs_version_id'] : null,
            ':storage_path'      => (string)$data['storage_path'],
            ':original_filename' => (string)$data['original_filename'],
            ':mime_type'         => (string)$data['mime_type'],
            ':file_size'         => (int)$data['file_size'],
            ':sha256_hash'       => (string)$data['sha256_hash'],
            ':note'              => $data['note'] ?? null,
            ':created_at'        => date('Y-m-d H:i:s'),
        ]);

        return (int)$db->lastInsertId();
    }

    /**
     * An unresolved conflict that belongs to this user in this project.
     *
     * @param int  $id
     * @param int  $projectId
     * @param int  $userId
     * @param bool $forUpdate Lock the row (inside a transaction)
     * @return array|null
     */
    public static function findOpen($id, $projectId, $userId, $forUpdate = false)
    {
        $stmt = Database::connection()->prepare('
            SELECT * FROM file_conflicts
            WHERE id = :id AND project_id = :project_id AND user_id = :user_id AND resolved_at IS NULL
        ' . ($forUpdate ? Database::forUpdateClause() : ''));
        $stmt->execute([':id' => (int)$id, ':project_id' => (int)$projectId, ':user_id' => (int)$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * This user's unresolved conflicts in a project (optionally for one file), newest first.
     *
     * @param int      $projectId
     * @param int      $userId
     * @param int|null $fileId
     * @return array
     */
    public static function openForUser($projectId, $userId, $fileId = null)
    {
        $sql = '
            SELECT c.*, f.filename, f.folder_path
            FROM file_conflicts c
            INNER JOIN files f ON f.id = c.file_id
            WHERE c.project_id = :project_id AND c.user_id = :user_id AND c.resolved_at IS NULL
        ';
        $params = [':project_id' => (int)$projectId, ':user_id' => (int)$userId];
        if ($fileId !== null) {
            $sql .= ' AND c.file_id = :file_id';
            $params[':file_id'] = (int)$fileId;
        }
        $stmt = Database::connection()->prepare($sql . ' ORDER BY c.created_at DESC, c.id DESC');
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param int    $id
     * @param string $resolution One of RESOLUTIONS
     * @return void
     */
    public static function markResolved($id, $resolution)
    {
        Database::connection()->prepare('
            UPDATE file_conflicts SET resolved_at = :resolved_at, resolution = :resolution WHERE id = :id
        ')->execute([
            ':resolved_at' => date('Y-m-d H:i:s'),
            ':resolution'  => (string)$resolution,
            ':id'          => (int)$id,
        ]);
    }

    /**
     * Point an open conflict at the file's newest version (after yet another
     * version arrived while the user was deciding).
     *
     * @param int $id
     * @param int $theirsVersionId
     * @return void
     */
    public static function updateTheirs($id, $theirsVersionId)
    {
        Database::connection()->prepare('UPDATE file_conflicts SET theirs_version_id = :v WHERE id = :id')
            ->execute([':v' => (int)$theirsVersionId, ':id' => (int)$id]);
    }

    /**
     * Payload paths of unresolved conflicts for these files (to delete when the files are purged).
     *
     * @param int[] $fileIds
     * @return string[]
     */
    public static function openPayloadsForFiles(array $fileIds)
    {
        if (empty($fileIds)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($fileIds), '?'));
        $stmt = Database::connection()->prepare("SELECT storage_path FROM file_conflicts WHERE resolved_at IS NULL AND file_id IN ({$in})");
        $stmt->execute(array_map('intval', $fileIds));
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
