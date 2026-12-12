<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * FileVersion model.
 *
 * Handles all database operations for immutable file version records
 * including creation, lookup, and version number management.
 */
class FileVersion
{
    /**
     * Find a version by ID.
     *
     * @param int $id
     * @return array|null
     */
    public static function find($id)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM file_versions WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Insert a new version record.
     *
     * @param int    $fileId
     * @param int    $versionNumber
     * @param string $storagePath
     * @param string $originalFilename
     * @param string $mimeType
     * @param int    $fileSize
     * @param string $sha256Hash
     * @param int    $uploadedBy
     * @param string|null $note                  Optional "what changed" text (max 500 chars)
     * @param int|null    $restoredFromVersionId Version this one copies, for restores
     * @return int The new version ID
     */
    public static function create($fileId, $versionNumber, $storagePath, $originalFilename, $mimeType, $fileSize, $sha256Hash, $uploadedBy, $note = null, $restoredFromVersionId = null)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            INSERT INTO file_versions (file_id, version_number, storage_path, original_filename, mime_type, file_size, sha256_hash, note, restored_from_version_id, uploaded_by, created_at)
            VALUES (:file_id, :version_number, :storage_path, :original_filename, :mime_type, :file_size, :sha256_hash, :note, :restored_from, :uploaded_by, :created_at)
        ');
        $stmt->execute([
            ':file_id'           => $fileId,
            ':version_number'    => $versionNumber,
            ':storage_path'      => $storagePath,
            ':original_filename' => $originalFilename,
            ':mime_type'         => $mimeType,
            ':file_size'         => $fileSize,
            ':sha256_hash'       => $sha256Hash,
            ':note'              => self::normalizeNote($note),
            ':restored_from'     => $restoredFromVersionId !== null ? (int)$restoredFromVersionId : null,
            ':uploaded_by'       => $uploadedBy,
            ':created_at'        => date('Y-m-d H:i:s'),
        ]);

        return (int) $db->lastInsertId();
    }

    /**
     * Trim a version note to a single tidy line of at most 500 characters (null if empty).
     *
     * @param string|null $note
     * @return string|null
     */
    public static function normalizeNote($note)
    {
        if ($note === null) {
            return null;
        }
        $note = trim(preg_replace('/\s+/u', ' ', (string)$note));
        if ($note === '') {
            return null;
        }
        return mb_substr($note, 0, 500);
    }

    /**
     * Get all versions for a file, ordered by version_number DESC.
     *
     * Includes uploader name via JOIN on users table.
     *
     * @param int $fileId
     * @return array
     */
    public static function getForFile($fileId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT fv.*, u.name AS uploader_name, src.version_number AS restored_from_version_number
            FROM file_versions fv
            INNER JOIN users u ON u.id = fv.uploaded_by
            LEFT JOIN file_versions src ON src.id = fv.restored_from_version_id
            WHERE fv.file_id = :file_id
            ORDER BY fv.version_number DESC
        ');
        $stmt->execute([':file_id' => $fileId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get the highest version_number for a file.
     *
     * Returns 0 if no versions exist.
     *
     * @param int $fileId
     * @return int
     */
    public static function getLatestVersionNumber($fileId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT COALESCE(MAX(version_number), 0) FROM file_versions WHERE file_id = :file_id
        ');
        $stmt->execute([':file_id' => $fileId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Find a specific version that belongs to a specific file (security check).
     *
     * @param int $versionId
     * @param int $fileId
     * @return array|null
     */
    public static function findForFile($versionId, $fileId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT fv.*, u.name AS uploader_name
            FROM file_versions fv
            INNER JOIN users u ON u.id = fv.uploaded_by
            WHERE fv.id = :id AND fv.file_id = :file_id
        ');
        $stmt->execute([
            ':id'      => $versionId,
            ':file_id' => $fileId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }
}
