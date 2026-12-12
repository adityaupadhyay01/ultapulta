<?php

namespace App\Services;

use App\Core\Database;
use App\Models\AuditEvent;
use App\Models\File;
use App\Models\FileConflict;
use App\Models\FileVersion;
use App\Models\Project;
use App\Models\User;

/**
 * Resolves an edit conflict (see FileConflict and FileVersioning::replace()).
 *
 *   theirs - keep the newer version; the pending upload is deleted
 *   mine   - the pending upload becomes the next version
 *   both   - the pending upload becomes a new file next to the original
 *   merged - a combined text becomes the next version (text files only)
 *
 * "mine" and "merged" are only applied if nobody saved yet another version
 * while the user was deciding; otherwise the conflict is pointed at that newer
 * version and the user is asked to look again (result 'moved').
 * As everywhere else, nothing is overwritten: every outcome is a new version.
 */
class ConflictResolution
{
    /** Text files up to this size can be compared and merged in the browser */
    const MAX_MERGE_BYTES = 524288;

    /**
     * @param int         $projectId
     * @param int         $conflictId
     * @param int         $userId
     * @param string      $action             theirs | mine | both | merged
     * @param int         $expectedCurrentId  The "their version" id the page showed
     * @param string|null $mergedText         For 'merged'
     * @param string|null $note               Version note for mine/both/merged
     * @return array{action: string, file_id: int, filename: string, version_number?: int}
     * @throws UploadRejectedException|\Throwable
     */
    public static function resolve($projectId, $conflictId, $userId, $action, $expectedCurrentId, $mergedText = null, $note = null)
    {
        if (!in_array($action, FileConflict::RESOLUTIONS, true)) {
            throw new UploadRejectedException('Choose how to resolve the conflict.');
        }

        $note = FileVersion::normalizeNote($note);
        $deleteAfterCommit = [];
        $createdPaths = [];

        Database::beginTransaction();
        try {
            // Lock order is file row, then conflict row - the same order as uploads
            // (FileVersioning::replace) and Trash purges use - so they cannot deadlock.
            $peek = FileConflict::findOpen($conflictId, $projectId, $userId, false);
            if (!$peek) {
                throw new UploadRejectedException('This conflict was already resolved.');
            }
            $file = File::findAnyByIdForUpdate($peek['file_id'], $projectId);
            $conflict = FileConflict::findOpen($conflictId, $projectId, $userId, true);
            if (!$conflict) {
                // Resolved by a parallel request while we waited for the file lock
                throw new UploadRejectedException('This conflict was already resolved.');
            }

            if ($action === 'theirs') {
                FileConflict::markResolved($conflict['id'], 'theirs');
                $deleteAfterCommit[] = $conflict['storage_path'];
                AuditEvent::log($userId, $projectId, 'file.conflict_resolved', 'file', (int)$conflict['file_id'], [
                    'filename'   => $file ? $file['filename'] : $conflict['original_filename'],
                    'resolution' => 'theirs',
                ]);
                $result = ['action' => 'theirs', 'file_id' => (int)$conflict['file_id'],
                    'filename' => $file ? $file['filename'] : $conflict['original_filename']];

            } elseif ($action === 'both') {
                $result = self::keepBoth($projectId, $conflict, $file, $userId, $note);

            } else {
                if (!$file || $file['deleted_at'] !== null) {
                    throw new UploadRejectedException('The file was moved to Trash in the meantime. Keep your version as a separate copy instead, or discard it.');
                }

                // Someone saved yet another version while this user was deciding
                if ((int)$file['current_version_id'] !== (int)$expectedCurrentId) {
                    FileConflict::updateTheirs($conflict['id'], $file['current_version_id']);
                    Database::commit();
                    return ['action' => 'moved', 'file_id' => (int)$file['id'], 'filename' => $file['filename']];
                }

                $theirs = FileVersion::find($file['current_version_id']);
                $versionNumber = FileVersion::getLatestVersionNumber($file['id']) + 1;

                if ($action === 'mine') {
                    self::assertPendingIntact($conflict);
                    $versionId = FileVersion::create(
                        $file['id'], $versionNumber, $conflict['storage_path'], $conflict['original_filename'],
                        $conflict['mime_type'], (int)$conflict['file_size'], $conflict['sha256_hash'], $userId,
                        $note ?: ($conflict['note'] ?: 'Kept my version over v' . (int)$theirs['version_number'])
                    );
                } else {
                    // Keep the line endings of the current version (browsers submit CRLF, TextMerge works in LF)
                    $theirsText = $theirs ? self::readText($theirs['storage_path']) : null;
                    $eol = $theirsText !== null ? TextMerge::lineEnding($theirsText) : "
";
                    $text = self::validateMergedText($mergedText, $eol);
                    $payloadPath = Storage::newPayloadPath($projectId);
                    $createdPaths[] = $payloadPath;
                    if (@file_put_contents($payloadPath, $text) === false) {
                        throw new \RuntimeException('Failed to write the merged file.');
                    }
                    @chmod($payloadPath, 0640);
                    $versionId = FileVersion::create(
                        $file['id'], $versionNumber, $payloadPath, $file['filename'],
                        $theirs ? $theirs['mime_type'] : $conflict['mime_type'], strlen($text),
                        hash_file('sha256', $payloadPath), $userId,
                        $note ?: 'Merged my changes with v' . (int)$theirs['version_number']
                    );
                    $deleteAfterCommit[] = $conflict['storage_path'];
                }

                File::updateCurrentVersion($file['id'], $versionId);
                Project::touch($projectId);
                FileConflict::markResolved($conflict['id'], $action);
                AuditEvent::log($userId, $projectId, 'file.conflict_resolved', 'file', (int)$file['id'], array_filter([
                    'filename'   => $file['filename'],
                    'resolution' => $action,
                    'version'    => $versionNumber,
                    'note'       => $note,
                ], function ($v) { return $v !== null; }));

                $result = ['action' => $action, 'file_id' => (int)$file['id'], 'filename' => $file['filename'],
                    'version_number' => $versionNumber];
            }

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBackIfActive();
            foreach ($createdPaths as $path) {
                Storage::discard($path);
            }
            throw $e;
        }

        // Only after the commit: the discarded upload / replaced pending payload
        foreach ($deleteAfterCommit as $path) {
            Storage::discard($path);
        }

        return $result;
    }

    /**
     * Save the pending upload as a new file next to the original:
     * "report (conflicted copy, Asha).docx".
     *
     * @param int        $projectId
     * @param array      $conflict
     * @param array|null $file
     * @param int        $userId
     * @param string|null $note
     * @return array
     */
    private static function keepBoth($projectId, array $conflict, $file, $userId, $note)
    {
        self::assertPendingIntact($conflict);

        $folder = ($file && File::lockFolderPath($projectId, $file['folder_path'])) ? $file['folder_path'] : '';
        $baseName = $file ? $file['filename'] : $conflict['original_filename'];
        $user = User::find($userId);
        $who = $user ? preg_replace('/[^\w\s.-]/', '', $user['name']) : 'copy';
        $ext = fileExtension($baseName);
        $stem = ($ext !== '') ? substr($baseName, 0, -(strlen($ext) + 1)) : $baseName;

        $name = null;
        for ($n = 1; $n < 100 && $name === null; $n++) {
            $candidate = $stem . ' (conflicted copy, ' . $who . ($n > 1 ? ' ' . $n : '') . ')' . ($ext !== '' ? '.' . $ext : '');
            if (!File::existsAnyInFolder($projectId, $folder, $candidate)) {
                $name = $candidate;
            }
        }
        if ($name === null) {
            throw new UploadRejectedException('Could not find a free name for the copy.');
        }

        $fileId = File::createFile($projectId, $folder, $name, $userId);
        $versionId = FileVersion::create(
            $fileId, 1, $conflict['storage_path'], $conflict['original_filename'], $conflict['mime_type'],
            (int)$conflict['file_size'], $conflict['sha256_hash'], $userId,
            $note ?: ($conflict['note'] ?: 'Kept as a separate copy after an edit conflict')
        );
        File::updateCurrentVersion($fileId, $versionId);
        Project::touch($projectId);
        FileConflict::markResolved($conflict['id'], 'both');

        AuditEvent::log($userId, $projectId, 'file.conflict_resolved', 'file', $fileId, [
            'filename'   => $baseName,
            'resolution' => 'both',
            'copy'       => $name,
        ]);

        return ['action' => 'both', 'file_id' => $fileId, 'filename' => $name, 'version_number' => 1,
            'folder_path' => $folder];
    }

    /**
     * @param array $conflict
     * @return void
     */
    private static function assertPendingIntact(array $conflict)
    {
        $path = (string)$conflict['storage_path'];
        if (!Storage::isInside($path) || !is_file($path)
            || !hash_equals((string)$conflict['sha256_hash'], (string)hash_file('sha256', $path))) {
            throw new UploadRejectedException('Your uploaded file could not be found or failed its integrity check. Please upload it again.');
        }
    }

    /**
     * @param string|null $text
     * @param string      $eol  Line ending to store ("\n" or "\r\n")
     * @return string
     */
    private static function validateMergedText($text, $eol = "\n")
    {
        $text = TextMerge::withLineEnding((string)$text, $eol);
        if (!mb_check_encoding($text, 'UTF-8') || strpos($text, "\0") !== false) {
            throw new UploadRejectedException('The combined text is not valid UTF-8 text.');
        }
        if (trim($text) === '') {
            throw new UploadRejectedException('The combined text is empty.');
        }
        if (TextMerge::hasConflictMarkers($text)) {
            throw new UploadRejectedException('The combined text still contains conflict markers (<<<<<<< or >>>>>>>). Edit those parts, then save again.');
        }
        if (strlen($text) > (int)config('upload.max_size', 52428800)) {
            throw new UploadRejectedException('The combined text is larger than the maximum file size.');
        }
        return $text;
    }

    /**
     * Whether both versions are text small enough to compare and merge in the browser.
     *
     * @param array[] $versions file_versions rows (or a conflict row)
     * @param string  $filename
     * @return bool
     */
    public static function isMergeable(array $versions, $filename)
    {
        $ext = fileExtension($filename);
        foreach ($versions as $v) {
            if (!$v) {
                return false;
            }
            $mime = (string)$v['mime_type'];
            $textual = strpos($mime, 'text/') === 0 || in_array($mime, ['application/json', 'application/xml'], true)
                || isTextPreviewable($ext);
            if (!$textual || (int)$v['file_size'] > self::MAX_MERGE_BYTES) {
                return false;
            }
        }
        return true;
    }

    /**
     * Read a payload as UTF-8 text (null if it is not valid text).
     *
     * @param string $path
     * @return string|null
     */
    public static function readText($path)
    {
        if (!Storage::isInside($path) || !is_file($path)) {
            return null;
        }
        $content = (string)file_get_contents($path, false, null, 0, self::MAX_MERGE_BYTES + 1);
        if (strpos($content, "\0") !== false || !mb_check_encoding($content, 'UTF-8')) {
            return null;
        }
        return $content;
    }
}
