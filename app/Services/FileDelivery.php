<?php

namespace App\Services;

use ZipArchive;

/**
 * Streams stored files and ZIP archives to the browser with hardened headers.
 * Callers are responsible for authorization before calling these methods.
 */
class FileDelivery
{
    /**
     * Send a file as an attachment and stop.
     *
     * @param string $filePath
     * @param string $filename        Name offered to the browser
     * @param string $mimeType
     * @param bool   $deleteAfterSend Remove $filePath afterwards (temporary ZIPs)
     * @return void
     */
    public static function send($filePath, $filename, $mimeType = 'application/octet-stream', $deleteAfterSend = false)
    {
        if (!is_file($filePath)) {
            throw new \RuntimeException('File payload not found.');
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Sanitize filename and MIME type against HTTP header injection
        $safeFilename = str_replace(["\r", "\n", '"', ';', '/', '\\'], '_', (string)$filename);
        $safeMime = str_replace(["\r", "\n"], '', (string)$mimeType);
        $encodedFilename = rawurlencode($safeFilename);

        header('Content-Description: File Transfer');
        header('Content-Type: ' . $safeMime);
        header("Content-Disposition: attachment; filename=\"{$safeFilename}\"; filename*=UTF-8''{$encodedFilename}");
        header('Expires: 0');
        header('Cache-Control: private, must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($filePath));
        header('X-Content-Type-Options: nosniff');
        // Even if a browser renders a downloaded HTML/SVG file, it gets no script access
        header("Content-Security-Policy: sandbox; default-src 'none'");

        readfile($filePath);

        if ($deleteAfterSend) {
            @unlink($filePath);
        }
        exit;
    }

    /**
     * Refuse an export that is larger than the configured limits, before any work is done.
     *
     * @param array $entries  As for buildZip(); 'size' is the stored size in bytes
     * @param int   $maxBytes 0 = no limit
     * @param int   $maxFiles 0 = no limit
     * @return void
     * @throws UploadRejectedException
     */
    public static function assertZipWithinLimits(array $entries, $maxBytes, $maxFiles)
    {
        $count = count($entries);
        $bytes = 0;
        foreach ($entries as $entry) {
            $bytes += (int)($entry['size'] ?? 0);
        }
        if ($maxFiles > 0 && $count > $maxFiles) {
            throw new UploadRejectedException('This export has ' . $count . ' files; the limit is ' . $maxFiles
                . '. Download a smaller folder instead.');
        }
        if ($maxBytes > 0 && $bytes > $maxBytes) {
            throw new UploadRejectedException('This export is ' . formatFileSize($bytes) . '; the limit is '
                . formatFileSize($maxBytes) . '. Download a smaller folder instead.');
        }
    }

    /**
     * Build a ZIP archive in a temporary file.
     *
     * @param array    $entries   List of ['source' => payload path, 'name' => path inside the ZIP]
     * @param string[] $emptyDirs Directory paths to add (so empty folders survive the export)
     * @return array{path: string, file_count: int}
     * @throws \RuntimeException
     */
    public static function buildZip(array $entries, array $emptyDirs = [])
    {
        if (!class_exists('ZipArchive')) {
            throw new UploadRejectedException('ZIP export is not available: the PHP zip extension is not enabled on this server.');
        }

        $tempZipPath = tempnam(sys_get_temp_dir(), 'proj_zip_');
        if ($tempZipPath === false) {
            throw new \RuntimeException('Failed to allocate temporary storage for ZIP export.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tempZipPath);
            throw new \RuntimeException('Failed to open ZIP archive.');
        }

        $added = 0;
        $usedNames = [];
        foreach ($entries as $entry) {
            if (!Storage::isInside($entry['source']) || !is_file($entry['source'])) {
                continue;
            }
            $name = self::safeEntryName($entry['name']);
            if ($name === '' || isset($usedNames[strtolower($name)])) {
                continue;
            }
            if ($zip->addFile($entry['source'], $name)) {
                $usedNames[strtolower($name)] = true;
                $added++;
            }
        }

        foreach ($emptyDirs as $dir) {
            $dir = self::safeEntryName($dir);
            if ($dir !== '') {
                $zip->addEmptyDir($dir);
            }
        }

        if ($added === 0) {
            $zip->addFromString('README.txt', "This export contains no files.\n");
        }

        if (!$zip->close()) {
            @unlink($tempZipPath);
            throw new \RuntimeException('Failed to write ZIP archive.');
        }

        return ['path' => $tempZipPath, 'file_count' => $added];
    }

    /**
     * Normalize a path for use inside a ZIP: forward slashes, no empty, '.' or '..'
     * segments, and every segment passed through sanitizeFilename() (no ZIP-slip).
     *
     * @param string $path
     * @return string
     */
    public static function safeEntryName($path)
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', (string)$path)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                continue;
            }
            $segments[] = sanitizeFilename($segment);
        }
        return implode('/', $segments);
    }

    /**
     * A filesystem-friendly archive name from a project/checkpoint title.
     *
     * @param string $title
     * @return string
     */
    public static function archiveName($title)
    {
        $name = trim(preg_replace('/[^a-zA-Z0-9_\-]+/', '_', (string)$title), '_');
        return ($name !== '' ? $name : 'project') . '.zip';
    }
}
