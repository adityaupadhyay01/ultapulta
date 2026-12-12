<?php

namespace App\Services;

use App\Core\Database;
use App\Models\AuditEvent;
use App\Models\DuplicateNameException;
use App\Models\File;
use App\Models\FileConflict;
use App\Models\FileVersion;
use App\Models\Project;

/**
 * The single implementation of "add a version to a file".
 *
 * Every path that creates a version — upload, replace, restore, checkpoint
 * restore — goes through here, so the rules are applied once:
 *
 *  1. The payload is written into private storage inside the database
 *     transaction, and its SHA-256 is verified after the write.
 *  2. Versions are immutable: a restore copies the old payload into a NEW
 *     version; history is never rewritten.
 *  3. If anything fails, the transaction is rolled back and the new payload is
 *     deleted, so there are no orphan payloads and no rows without payloads.
 *  4. Uploading bytes identical to the current version creates nothing
 *     (protects against double submits and no-op re-uploads).
 */
class FileVersioning
{
    const CREATED   = 'created';    // a new file was added
    const VERSIONED = 'versioned';  // a new version of an existing file
    const UNCHANGED = 'unchanged';  // identical to the current version; nothing stored
    const CONFLICT  = 'conflict';   // someone saved a newer version first; upload kept for resolution

    /**
     * Store a validated upload as a new file, or as a new version of the
     * same-named file in that folder.
     *
     * @param int         $projectId
     * @param string      $folderPath           Normalized destination folder ('' = root)
     * @param array       $upload               From FileController::validateUploadedFile()
     *                                          (filename, mime, tmp_path)
     * @param int         $userId
     * @param string|null $note                 Optional version note
     * @param bool        $createMissingFolders Create the destination folder chain if needed
     *                                          (folder uploads)
     * @param bool        $isHttpUpload         false in CLI/tests
     * @return array{result: string, file_id: int, version_number: int, filename: string, folder_path: string}
     * @throws UploadRejectedException|DuplicateNameException|\Throwable
     */
    public static function storeUpload($projectId, $folderPath, array $upload, $userId, $note = null, $createMissingFolders = false, $isHttpUpload = true)
    {
        $projectId = (int)$projectId;
        $folderPath = (string)$folderPath;
        $name = (string)$upload['filename'];
        $sha256 = self::hashSource($upload['tmp_path']);
        $payloadPath = null;

        Database::beginTransaction();
        try {
            if ($createMissingFolders) {
                self::ensureFolderPath($projectId, $folderPath, $userId);
            }

            // Destination must be a live folder; it stays locked until commit
            if (!File::lockFolderPath($projectId, $folderPath)) {
                throw new UploadRejectedException('The destination folder no longer exists. Nothing was uploaded.');
            }

            if (File::existsInFolder($projectId, $folderPath, $name, true)) {
                throw new UploadRejectedException('A folder named "' . $name . '" already exists here, so a file with that name cannot be added.');
            }

            // Lock an existing same-named file so concurrent uploads queue up
            $existing = File::findByNameInFolderForUpdate($projectId, $folderPath, $name);
            if ($existing) {
                $current = !empty($existing['current_version_id']) ? FileVersion::find($existing['current_version_id']) : null;
                if ($current && hash_equals((string)$current['sha256_hash'], $sha256)) {
                    Database::rollBack();
                    return [
                        'result'         => self::UNCHANGED,
                        'file_id'        => (int)$existing['id'],
                        'version_number' => (int)$current['version_number'],
                        'filename'       => $existing['filename'],
                        'folder_path'    => $folderPath,
                    ];
                }
            }

            $payloadPath = Storage::newPayloadPath($projectId);
            Storage::storeIncoming($upload['tmp_path'], $payloadPath, $isHttpUpload);
            self::verifyStoredPayload($payloadPath, $sha256);
            $size = (int)filesize($payloadPath);

            if ($existing) {
                $fileId = (int)$existing['id'];
                $displayName = $existing['filename'];
                $versionNumber = FileVersion::getLatestVersionNumber($fileId) + 1;
            } else {
                $fileId = File::createFile($projectId, $folderPath, $name, $userId);
                $displayName = $name;
                $versionNumber = 1;
            }

            $versionId = FileVersion::create($fileId, $versionNumber, $payloadPath, $name, $upload['mime'], $size, $sha256, $userId, $note);
            File::updateCurrentVersion($fileId, $versionId);
            Project::touch($projectId);

            AuditEvent::log($userId, $projectId, $existing ? 'file.replace' : 'file.upload', 'file', $fileId, self::auditMeta([
                'filename' => $displayName,
                'path'     => $folderPath,
                'version'  => $versionNumber,
                'size'     => $size,
                'note'     => FileVersion::normalizeNote($note),
            ]));

            Database::commit();

            return [
                'result'         => $existing ? self::VERSIONED : self::CREATED,
                'file_id'        => $fileId,
                'version_number' => $versionNumber,
                'filename'       => $displayName,
                'folder_path'    => $folderPath,
            ];
        } catch (\Throwable $e) {
            Database::rollBackIfActive();
            Storage::discard($payloadPath);
            throw $e;
        }
    }

    /**
     * Replace a specific file's content with a new version (optimistic concurrency).
     *
     * @param int         $projectId
     * @param int         $fileId
     * @param array       $upload            Validated upload
     * @param int         $expectedVersionId The version the user was looking at
     * @param int         $userId
     * @param string|null $note
     * @param bool        $isHttpUpload
     * @return array{result: string, file_id: int, version_number: int, filename: string}
     * @throws UploadRejectedException|\Throwable
     */
    public static function replace($projectId, $fileId, array $upload, $expectedVersionId, $userId, $note = null, $isHttpUpload = true)
    {
        $projectId = (int)$projectId;
        $fileId = (int)$fileId;
        $sha256 = self::hashSource($upload['tmp_path']);
        $payloadPath = null;

        Database::beginTransaction();
        try {
            $locked = File::findByIdForUpdate($fileId, $projectId);
            if (!$locked || (int)$locked['is_folder'] === 1) {
                throw new UploadRejectedException('File no longer exists.');
            }

            // A replacement keeps the file's identity, so it must keep its type.
            // (Different types become inconsistent: name says .docx, bytes are a PDF.)
            $currentExt = fileExtension($locked['filename']);
            $newExt = fileExtension($upload['filename']);
            if (!extensionsEquivalent($currentExt, $newExt)) {
                throw new UploadRejectedException('The replacement must be the same type as "' . $locked['filename'] . '"'
                    . ($currentExt !== '' ? ' (.' . $currentExt . ')' : ' (no extension)')
                    . '. To store a different type, upload it as a new file.');
            }

            if ((int)$locked['current_version_id'] !== (int)$expectedVersionId) {
                $current = FileVersion::find($locked['current_version_id']);

                // Same bytes as the newer version: nothing to resolve
                if ($current && hash_equals((string)$current['sha256_hash'], $sha256)) {
                    Database::rollBack();
                    return [
                        'result'         => self::UNCHANGED,
                        'file_id'        => $fileId,
                        'version_number' => (int)$current['version_number'],
                        'filename'       => $locked['filename'],
                    ];
                }

                // The version the user started from must belong to this file
                if (!FileVersion::findForFile($expectedVersionId, $fileId)) {
                    throw new UploadRejectedException('Conflict detected: this file was modified by another collaborator. Please refresh and review before replacing.');
                }

                // Keep the upload as a pending conflict instead of discarding it
                $payloadPath = Storage::newPayloadPath($projectId);
                Storage::storeIncoming($upload['tmp_path'], $payloadPath, $isHttpUpload);
                self::verifyStoredPayload($payloadPath, $sha256);

                $conflictId = FileConflict::create([
                    'project_id'        => $projectId,
                    'file_id'           => $fileId,
                    'user_id'           => $userId,
                    'base_version_id'   => (int)$expectedVersionId,
                    'theirs_version_id' => (int)$locked['current_version_id'],
                    'storage_path'      => $payloadPath,
                    'original_filename' => $upload['filename'],
                    'mime_type'         => $upload['mime'],
                    'file_size'         => (int)filesize($payloadPath),
                    'sha256_hash'       => $sha256,
                    'note'              => FileVersion::normalizeNote($note),
                ]);

                AuditEvent::log($userId, $projectId, 'file.conflict', 'file', $fileId, self::auditMeta([
                    'filename'       => $locked['filename'],
                    'base_version'   => FileVersion::find($expectedVersionId)['version_number'] ?? null,
                    'theirs_version' => $current ? (int)$current['version_number'] : null,
                ]));

                Database::commit();

                return [
                    'result'         => self::CONFLICT,
                    'file_id'        => $fileId,
                    'conflict_id'    => $conflictId,
                    'version_number' => $current ? (int)$current['version_number'] : 0,
                    'filename'       => $locked['filename'],
                ];
            }

            $current = FileVersion::find($locked['current_version_id']);
            if ($current && hash_equals((string)$current['sha256_hash'], $sha256)) {
                Database::rollBack();
                return [
                    'result'         => self::UNCHANGED,
                    'file_id'        => $fileId,
                    'version_number' => (int)$current['version_number'],
                    'filename'       => $locked['filename'],
                ];
            }

            $payloadPath = Storage::newPayloadPath($projectId);
            Storage::storeIncoming($upload['tmp_path'], $payloadPath, $isHttpUpload);
            self::verifyStoredPayload($payloadPath, $sha256);
            $size = (int)filesize($payloadPath);

            $versionNumber = FileVersion::getLatestVersionNumber($fileId) + 1;
            $versionId = FileVersion::create($fileId, $versionNumber, $payloadPath, $upload['filename'], $upload['mime'], $size, $sha256, $userId, $note);
            File::updateCurrentVersion($fileId, $versionId);
            Project::touch($projectId);

            AuditEvent::log($userId, $projectId, 'file.replace', 'file', $fileId, self::auditMeta([
                'filename' => $locked['filename'],
                'version'  => $versionNumber,
                'size'     => $size,
                'note'     => FileVersion::normalizeNote($note),
            ]));

            Database::commit();

            return [
                'result'         => self::VERSIONED,
                'file_id'        => $fileId,
                'version_number' => $versionNumber,
                'filename'       => $locked['filename'],
            ];
        } catch (\Throwable $e) {
            Database::rollBackIfActive();
            Storage::discard($payloadPath);
            throw $e;
        }
    }

    /**
     * Restore an earlier version as a new current version.
     *
     * @param int         $projectId
     * @param int         $fileId
     * @param int         $versionId Version to restore
     * @param int         $userId
     * @param string|null $note      Defaults to "Restored from version N"
     * @return array{result: string, version_number: int, restored_from: int}
     * @throws UploadRejectedException|\Throwable
     */
    public static function restoreVersion($projectId, $fileId, $versionId, $userId, $note = null)
    {
        $projectId = (int)$projectId;
        $fileId = (int)$fileId;

        $target = FileVersion::findForFile($versionId, $fileId);
        if (!$target) {
            throw new UploadRejectedException('Historical version data could not be located.');
        }
        self::assertPayloadIntact($target);

        $createdPaths = [];
        Database::beginTransaction();
        try {
            $locked = File::findByIdForUpdate($fileId, $projectId);
            if (!$locked || (int)$locked['is_folder'] === 1) {
                throw new UploadRejectedException('File no longer exists.');
            }

            $result = self::copyVersionAsCurrent(
                $projectId,
                $locked,
                $target,
                $userId,
                $note !== null ? $note : 'Restored from version ' . (int)$target['version_number'],
                'file.restore',
                [],
                $createdPaths
            );

            Database::commit();
            return $result;
        } catch (\Throwable $e) {
            Database::rollBackIfActive();
            foreach ($createdPaths as $path) {
                Storage::discard($path);
            }
            throw $e;
        }
    }

    /**
     * Make $source the current content of $lockedFile by copying its payload
     * into a new version. MUST be called inside a transaction that holds a
     * row lock on the file (File::findByIdForUpdate).
     *
     * @param int         $projectId
     * @param array       $lockedFile    Locked files row
     * @param array       $source        file_versions row to copy (must belong to the file)
     * @param int         $userId
     * @param string|null $note
     * @param string      $auditAction   e.g. 'file.restore', 'checkpoint.file_restore'
     * @param array       $auditExtra    Extra audit metadata
     * @param array       $createdPaths  Receives payload paths created (for cleanup on rollback)
     * @return array{result: string, version_number: int, restored_from: int}
     */
    public static function copyVersionAsCurrent($projectId, array $lockedFile, array $source, $userId, $note, $auditAction, array $auditExtra, array &$createdPaths)
    {
        $fileId = (int)$lockedFile['id'];
        $current = !empty($lockedFile['current_version_id']) ? FileVersion::find($lockedFile['current_version_id']) : null;

        // Already identical to the requested content: nothing to do
        if ($current && hash_equals((string)$current['sha256_hash'], (string)$source['sha256_hash'])) {
            return [
                'result'         => self::UNCHANGED,
                'version_number' => (int)$current['version_number'],
                'restored_from'  => (int)$source['version_number'],
            ];
        }

        self::assertPayloadIntact($source);

        $payloadPath = Storage::newPayloadPath($projectId);
        $createdPaths[] = $payloadPath;
        Storage::copyPayload($source['storage_path'], $payloadPath);
        self::verifyStoredPayload($payloadPath, $source['sha256_hash']);

        $versionNumber = FileVersion::getLatestVersionNumber($fileId) + 1;
        $versionId = FileVersion::create(
            $fileId,
            $versionNumber,
            $payloadPath,
            $source['original_filename'],
            $source['mime_type'],
            (int)filesize($payloadPath),
            $source['sha256_hash'],
            $userId,
            $note,
            (int)$source['id']
        );
        File::updateCurrentVersion($fileId, $versionId);
        Project::touch($projectId);

        AuditEvent::log($userId, $projectId, $auditAction, 'file', $fileId, self::auditMeta(array_merge([
            'filename'              => $lockedFile['filename'],
            'restored_from_version' => (int)$source['version_number'],
            'new_version'           => $versionNumber,
            'note'                  => FileVersion::normalizeNote($note),
        ], $auditExtra)));

        return [
            'result'         => self::VERSIONED,
            'version_number' => $versionNumber,
            'restored_from'  => (int)$source['version_number'],
        ];
    }

    /**
     * Create any missing folders along $folderPath. Must run inside a transaction.
     *
     * @param int    $projectId
     * @param string $folderPath e.g. 'site/assets/img'
     * @param int    $userId
     * @return int Number of folders created
     * @throws UploadRejectedException If a path segment is an existing file
     */
    public static function ensureFolderPath($projectId, $folderPath, $userId)
    {
        $created = 0;
        $parent = '';

        foreach (explode('/', (string)$folderPath) as $segment) {
            if ($segment === '') {
                continue;
            }
            $path = ($parent === '') ? $segment : $parent . '/' . $segment;

            if (!File::lockFolderPath($projectId, $path)) {
                if (File::existsInFolder($projectId, $parent, $segment, false)) {
                    throw new UploadRejectedException('"' . $path . '" is a file, so a folder with that name cannot be created.');
                }
                if (strlen($segment) > 100) {
                    throw new UploadRejectedException('Folder name "' . $segment . '" is longer than 100 characters.');
                }

                try {
                    $folderId = File::createFolder($projectId, $parent, $segment, $userId);
                    AuditEvent::log($userId, $projectId, 'folder.create', 'file', $folderId, ['folder' => $segment, 'path' => $parent]);
                    $created++;
                } catch (DuplicateNameException $e) {
                    // Another request created it a moment ago; fine if it is a folder now
                    if (!File::lockFolderPath($projectId, $path)) {
                        throw $e;
                    }
                }
            }

            $parent = $path;
        }

        return $created;
    }

    /**
     * Confirm a version's payload is present, inside storage, and unmodified.
     *
     * @param array $version file_versions row
     * @return void
     * @throws UploadRejectedException
     */
    public static function assertPayloadIntact(array $version)
    {
        $path = (string)$version['storage_path'];
        if (!Storage::isInside($path) || !is_file($path)) {
            throw new UploadRejectedException('Historical version data could not be located.');
        }
        $actual = hash_file('sha256', $path);
        if (!empty($version['sha256_hash']) && ($actual === false || !hash_equals((string)$version['sha256_hash'], $actual))) {
            throw new UploadRejectedException('Integrity check failed on historical version payload.');
        }
    }

    /**
     * @param string $path
     * @return string
     */
    private static function hashSource($path)
    {
        $hash = is_file($path) ? hash_file('sha256', $path) : false;
        if ($hash === false) {
            throw new UploadRejectedException('The uploaded file could not be read. Please try again.');
        }
        return $hash;
    }

    /**
     * @param string $path
     * @param string $expectedSha256
     * @return void
     */
    private static function verifyStoredPayload($path, $expectedSha256)
    {
        $actual = hash_file('sha256', $path);
        if ($actual === false || !hash_equals((string)$expectedSha256, $actual)) {
            throw new \RuntimeException('Stored payload failed SHA-256 verification.');
        }
    }

    /**
     * Drop null values so audit metadata stays compact.
     *
     * @param array $meta
     * @return array
     */
    private static function auditMeta(array $meta)
    {
        return array_filter($meta, function ($value) {
            return $value !== null;
        });
    }
}
