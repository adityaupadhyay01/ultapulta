<?php

namespace App\Services;

/**
 * Private payload storage on the local filesystem.
 *
 * Layout: STORAGE_PATH/{project_id}/{32 random hex chars}
 * Payload names are never derived from user input, and every read checks that
 * the resolved path is inside STORAGE_PATH.
 */
class Storage
{
    /**
     * @return string Configured storage root without trailing separator
     */
    public static function baseDir()
    {
        return rtrim((string)config('storage.path'), '/\\');
    }

    /**
     * Directory for a project's payloads, created on demand.
     *
     * @param int $projectId
     * @return string
     */
    public static function projectDir($projectId)
    {
        $dir = self::baseDir() . DIRECTORY_SEPARATOR . (int)$projectId;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the project storage directory.');
        }
        return $dir;
    }

    /**
     * A fresh, unguessable payload path for a project (the file does not exist yet).
     *
     * @param int $projectId
     * @return string
     */
    public static function newPayloadPath($projectId)
    {
        return self::projectDir($projectId) . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
    }

    /**
     * Whether an existing path resolves to somewhere inside the storage root.
     *
     * @param string $path
     * @return bool
     */
    public static function isInside($path)
    {
        $base = realpath(self::baseDir());
        $target = realpath((string)$path);
        if ($base === false || $target === false) {
            return false;
        }
        $base = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return strpos($target, $base) === 0;
    }

    /**
     * Move an incoming upload into storage.
     *
     * @param string $source       Temporary upload path
     * @param string $target       Path from newPayloadPath()
     * @param bool   $isHttpUpload true: must be a PHP upload (move_uploaded_file);
     *                             false: CLI/tests (rename, falling back to copy)
     * @return void
     */
    public static function storeIncoming($source, $target, $isHttpUpload = true)
    {
        if ($isHttpUpload) {
            $ok = move_uploaded_file($source, $target);
        } else {
            $ok = @rename($source, $target);
            if (!$ok && @copy($source, $target)) {
                @unlink($source);
                $ok = true;
            }
        }

        if (!$ok) {
            throw new \RuntimeException('Failed to move the uploaded file into storage.');
        }
        @chmod($target, 0640);
    }

    /**
     * Copy an existing payload to a new payload path (used by restores).
     *
     * @param string $source
     * @param string $target
     * @return void
     */
    public static function copyPayload($source, $target)
    {
        if (!@copy($source, $target)) {
            throw new \RuntimeException('Failed to copy the stored file.');
        }
        @chmod($target, 0640);
    }

    /**
     * Delete a payload if it exists inside storage. Never throws.
     *
     * @param string|null $path
     * @return bool True if a file was removed
     */
    public static function discard($path)
    {
        if ($path === null || $path === '' || !is_file($path) || !self::isInside($path)) {
            return false;
        }
        return @unlink($path);
    }
}
