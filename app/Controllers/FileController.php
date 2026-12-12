<?php

namespace App\Controllers;

use App\Core\Access;
use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Database;
use App\Core\Logger;
use App\Core\View;
use App\Models\AuditEvent;
use App\Models\DuplicateNameException;
use App\Models\File;
use App\Models\FileConflict;
use App\Models\FileVersion;
use App\Models\Project;
use App\Services\FileDelivery;
use App\Services\FileVersioning;
use App\Services\Storage;
use App\Services\UploadRejectedException;

/**
 * FileController handles file and folder operations within a project.
 *
 * Version-creating work (upload, replace, restore) is delegated to
 * App\Services\FileVersioning; this class handles HTTP input and responses.
 * Upload/replace/restore answer with JSON when called via AJAX (wantsJson())
 * and with flash message + redirect otherwise, so they work without JavaScript.
 */
class FileController
{
    /**
     * Extensions that must never be uploaded regardless of environment config.
     */
    private const DANGEROUS_EXTENSIONS = [
        'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'phps',
        'cgi', 'pl', 'asp', 'aspx', 'jsp', 'exe', 'dll', 'msi', 'htaccess',
    ];

    /**
     * Exact file names that are never accepted (web-server / PHP configuration files).
     */
    private const BLOCKED_FILENAMES = ['.htaccess', '.htpasswd', '.user.ini', 'web.config'];

    /**
     * Enforce authentication and project authorization.
     *
     * @param int    $projectId
     * @param string $minRole   'viewer', 'editor', or 'owner'
     * @return array [project, role]
     */
    private function requireProjectAccess($projectId, $minRole = 'viewer')
    {
        return Access::requireProject($projectId, $minRole);
    }

    /**
     * Whether a failure was caused by a concurrent request touching the same name:
     * a duplicate-name unique-key violation, or a deadlock/serialization failure
     * (SQLSTATE 40001) that InnoDB can raise when two inserts race on the same index gap.
     *
     * @param \Throwable $e
     * @return bool
     */
    private static function isConcurrentConflict($e)
    {
        if ($e instanceof DuplicateNameException) {
            return true;
        }
        if ($e instanceof \PDOException) {
            if (Database::isUniqueViolation($e)) {
                return true;
            }
            $sqlState = is_array($e->errorInfo) ? ($e->errorInfo[0] ?? '') : '';
            return $sqlState === '40001';
        }
        return false;
    }

    /**
     * Finish a mutating request: JSON for AJAX callers, flash + redirect otherwise.
     *
     * @param bool   $ok
     * @param string $message
     * @param string $redirectUrl
     * @param array  $extra Extra JSON fields
     * @return void
     */
    private function finish($ok, $message, $redirectUrl, array $extra = [])
    {
        if (wantsJson()) {
            // Single-result actions also set a flash so the page the browser
            // navigates to next shows the outcome.
            if (empty($extra['no_flash'])) {
                flash($ok ? 'success' : 'error', $message);
            }
            unset($extra['no_flash']);
            jsonResponse(array_merge(['ok' => (bool)$ok, 'message' => $message, 'redirect' => $redirectUrl], $extra), $ok ? 200 : 422);
        }

        flash($ok ? 'success' : 'error', $message);
        redirect($redirectUrl);
    }

    /**
     * @param int    $projectId
     * @param string $folderPath
     * @return string
     */
    private static function filesUrl($projectId, $folderPath = '')
    {
        return '/projects/' . (int)$projectId . '/files' . ($folderPath !== '' ? '?path=' . urlencode($folderPath) : '');
    }

    /**
     * Sanitize folder path (normalize slashes, prevent traversal).
     *
     * @param string $path
     * @return string
     */
    private function sanitizePath($path)
    {
        if (empty($path)) {
            return '';
        }

        $path = str_replace('\\', '/', (string)$path);
        $segments = explode('/', $path);
        $safeSegments = [];

        foreach ($segments as $segment) {
            $segment = trim($segment);
            if ($segment === '' || $segment === '.' || $segment === '..') {
                continue;
            }
            // Strip any null bytes or illegal characters
            $segment = str_replace(["\0", '<', '>', ':', '"', '|', '?', '*'], '', $segment);
            while (strpos($segment, '..') !== false) {
                $segment = str_replace('..', '', $segment);
            }
            if ($segment !== '') {
                $safeSegments[] = $segment;
            }
        }

        return implode('/', $safeSegments);
    }

    /**
     * Folder part of a browser-supplied relative path ("site/img/logo.png" -> "site/img"),
     * with every segment sanitized exactly like a folder created in the UI.
     *
     * @param string $relativePath
     * @return string
     */
    private function relativeDir($relativePath)
    {
        $relativePath = str_replace('\\', '/', (string)$relativePath);
        $lastSlash = strrpos($relativePath, '/');
        if ($lastSlash === false) {
            return '';
        }

        $segments = [];
        foreach (explode('/', $this->sanitizePath(substr($relativePath, 0, $lastSlash))) as $segment) {
            if ($segment !== '') {
                $segments[] = sanitizeFilename($segment);
            }
        }
        return implode('/', $segments);
    }

    /**
     * Verify a storage path resides strictly inside the configured private storage directory.
     *
     * @param string $storagePath
     * @return bool
     */
    private function isPathInsideStorage($storagePath)
    {
        return Storage::isInside($storagePath);
    }

    /**
     * Why a file name is not allowed (null if it is allowed).
     *
     * @param string $filename Sanitized name
     * @return string|null
     */
    private static function filenamePolicyError($filename)
    {
        if (in_array(strtolower($filename), self::BLOCKED_FILENAMES, true)) {
            return 'Server configuration files (' . $filename . ') are not permitted.';
        }

        $extension = fileExtension($filename);
        if ($extension === '') {
            return config('upload.allow_extensionless', true)
                ? null
                : 'Files without an extension are not permitted.';
        }

        if (in_array($extension, self::DANGEROUS_EXTENSIONS, true)) {
            return 'File type is not permitted.';
        }

        $allowedExtensions = array_map('strtolower', config('upload.allowed_extensions', []));
        if (!empty($allowedExtensions) && !in_array($extension, $allowedExtensions, true)) {
            return 'File type (.' . $extension . ') is not permitted.';
        }

        return null;
    }

    /**
     * Validate an uploaded file (PHP upload error, size, name/extension policy, and MIME type).
     *
     * @param array $uploadedFile     Entry from $_FILES
     * @param bool  $verifyHttpUpload Enforce is_uploaded_file() check (true in HTTP requests)
     * @return array{filename: string, extension: string, size: int, mime: string, tmp_path: string}|array{error: string}
     */
    private function validateUploadedFile(array $uploadedFile, $verifyHttpUpload = true)
    {
        $errorCode = (int)($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errorCode !== UPLOAD_ERR_OK) {
            if ($errorCode !== UPLOAD_ERR_NO_FILE) {
                Logger::warning('upload.php_error', ['upload_error' => $errorCode]);
            }
            return ['error' => uploadErrorMessage($errorCode)];
        }

        $tmpPath = $uploadedFile['tmp_path'] ?? ($uploadedFile['tmp_name'] ?? '');
        if ($tmpPath === '' || !file_exists($tmpPath) || ($verifyHttpUpload && !is_uploaded_file($tmpPath))) {
            return ['error' => 'Invalid upload source.'];
        }

        $originalFilename = sanitizeFilename(basename(str_replace('\\', '/', (string)($uploadedFile['name'] ?? ''))));
        if ($originalFilename === '' || strlen($originalFilename) > 255) {
            return ['error' => 'Invalid filename.'];
        }

        $fileSize = (int)filesize($tmpPath);
        $maxSize = (int)config('upload.max_size', 52428800);
        if ($fileSize <= 0) {
            return ['error' => 'Empty files cannot be uploaded.'];
        }
        if ($fileSize > $maxSize) {
            return ['error' => 'File exceeds the maximum allowed size of ' . formatFileSize($maxSize) . '.'];
        }

        $policyError = self::filenamePolicyError($originalFilename);
        if ($policyError !== null) {
            return ['error' => $policyError];
        }
        $extension = fileExtension($originalFilename);

        // Inspect content MIME type via finfo
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = ($finfo ? finfo_file($finfo, $tmpPath) : false) ?: 'application/octet-stream';
        if ($finfo) {
            finfo_close($finfo);
        }

        // Reject binary executables unconditionally
        $executableMimes = [
            'application/x-dosexec',
            'application/x-executable',
            'application/x-sharedlib',
            'application/x-msdownload',
            'application/x-httpd-php',
        ];
        if (in_array($mimeType, $executableMimes, true)) {
            return ['error' => 'Executable file content is not permitted.'];
        }

        // Reject PHP code masquerading under any other extension (including none)
        $phpMimes = ['application/x-php', 'text/x-php'];
        if (in_array($mimeType, $phpMimes, true) && $extension !== 'php') {
            return ['error' => 'Security violation: file content does not match its extension.'];
        }

        // Validate MIME consistency for raster images and PDF
        if (in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) && strpos($mimeType, 'image/') !== 0) {
            return ['error' => 'Uploaded file does not match the claimed image format.'];
        }
        if ($extension === 'pdf' && $mimeType !== 'application/pdf') {
            return ['error' => 'Uploaded file does not match the PDF format.'];
        }

        return [
            'filename'  => $originalFilename,
            'extension' => $extension,
            'size'      => $fileSize,
            'mime'      => $mimeType,
            'tmp_path'  => $tmpPath,
        ];
    }

    /**
     * Build breadcrumbs array from a normalized folder path.
     *
     * @param string $folderPath
     * @return array
     */
    private function buildBreadcrumbs($folderPath)
    {
        $breadcrumbs = [];
        if ($folderPath !== '') {
            $parts = explode('/', $folderPath);
            $cumulative = '';
            foreach ($parts as $part) {
                $cumulative = ($cumulative === '') ? $part : $cumulative . '/' . $part;
                $breadcrumbs[] = [
                    'name' => $part,
                    'path' => $cumulative,
                ];
            }
        }
        return $breadcrumbs;
    }

    /**
     * Browse or search files and folders in a project.
     *
     * @param int $id Project ID
     * @return void
     */
    public function browse($id)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'viewer');

        $searchQuery = trim($_GET['q'] ?? '');
        $currentPath = $this->sanitizePath($_GET['path'] ?? '');
        $page = 1;
        $pageCount = 1;
        $totalItems = null;
        $searchTruncated = false;

        if ($searchQuery !== '') {
            // One extra row tells whether there are more matches than are shown
            $files = File::searchInProject($id, $searchQuery, File::SEARCH_LIMIT + 1);
            $searchTruncated = count($files) > File::SEARCH_LIMIT;
            $files = array_slice($files, 0, File::SEARCH_LIMIT);
            $breadcrumbs = [];
            $parentPath = null;
        } else {
            if ($currentPath !== '' && !File::lockFolderPath($id, $currentPath)) {
                flash('warning', 'That folder no longer exists.');
                redirect(self::filesUrl($id));
            }

            // Large folders are shown in pages (folders first, then files, by name)
            $perPage = max(1, (int)config('ui.files_per_page', 200));
            $totalItems = File::countInFolder($id, $currentPath);
            $pageCount = max(1, (int)ceil($totalItems / $perPage));
            $page = min($pageCount, max(1, (int)($_GET['page'] ?? 1)));
            $files = File::findInProject($id, $currentPath, $perPage, ($page - 1) * $perPage);
            $breadcrumbs = $this->buildBreadcrumbs($currentPath);

            $parentPath = null;
            if ($currentPath !== '') {
                $lastSlash = strrpos($currentPath, '/');
                $parentPath = ($lastSlash !== false) ? substr($currentPath, 0, $lastSlash) : '';
            }
        }

        View::render('files/browse', [
            'project'      => $project,
            'files'        => $files,
            'currentPath'  => $currentPath,
            'breadcrumbs'  => $breadcrumbs,
            'parentPath'   => $parentPath,
            'searchQuery'  => $searchQuery,
            'page'         => $page,
            'pageCount'    => $pageCount,
            'totalItems'   => $totalItems,
            'searchTruncated' => $searchTruncated,
            'storageUsage' => Project::getStorageUsage($id),
            'userRole'     => $userRole,
            'trashCount'   => Access::roleAtLeast($userRole, 'editor') ? File::countTrash($id) : 0,
            'openConflicts' => Access::roleAtLeast($userRole, 'editor') ? FileConflict::openForUser($id, Auth::id()) : [],
            'pageTitle'    => $project['name'] . ' - Files',
        ]);
    }

    /**
     * Normalize $_FILES into a list of single-file entries.
     *
     * Accepts the multi-file field files[] (with optional parallel paths[] holding
     * each file's relative path for folder uploads) and the legacy single field `file`.
     * Relative paths are sent separately because PHP 7.x keeps only the base name.
     *
     * @return array List of ['file' => $_FILES-style array, 'relative_dir' => string, 'display' => string]
     */
    private function collectUploadedFiles()
    {
        $entries = [];
        $paths = (isset($_POST['paths']) && is_array($_POST['paths'])) ? array_values($_POST['paths']) : [];

        if (isset($_FILES['files']) && is_array($_FILES['files']['name'] ?? null)) {
            $index = 0;
            foreach ($_FILES['files']['name'] as $key => $name) {
                $error = (int)($_FILES['files']['error'][$key] ?? UPLOAD_ERR_NO_FILE);
                $relativePath = isset($paths[$index]) ? (string)$paths[$index] : '';
                $index++;
                if ($error === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $entries[] = [
                    'file' => [
                        'name'     => $name,
                        'type'     => $_FILES['files']['type'][$key] ?? '',
                        'tmp_name' => $_FILES['files']['tmp_name'][$key] ?? '',
                        'error'    => $error,
                        'size'     => $_FILES['files']['size'][$key] ?? 0,
                    ],
                    'relative_dir' => $this->relativeDir($relativePath),
                    'display'      => $relativePath !== '' ? $relativePath : (string)$name,
                ];
            }
        }

        if (isset($_FILES['file']) && !is_array($_FILES['file']['name'] ?? null)
            && (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $entries[] = [
                'file'         => $_FILES['file'],
                'relative_dir' => '',
                'display'      => (string)$_FILES['file']['name'],
            ];
        }

        return $entries;
    }

    /**
     * Upload one or more files (or a folder) into the current folder.
     *
     * Each file is stored in its own transaction, so one rejected file does not
     * undo the others. A file whose name already exists becomes a new version;
     * identical content creates nothing.
     *
     * @param int $id Project ID
     * @return void
     */
    public function upload($id)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'editor');
        CSRF::validateOrFail();

        $folderPath = $this->sanitizePath($_POST['folder_path'] ?? '');
        $redirectUrl = self::filesUrl($id, $folderPath);
        $note = FileVersion::normalizeNote($_POST['note'] ?? null);

        $entries = $this->collectUploadedFiles();
        if (empty($entries)) {
            $this->finish(false, 'Please select a file to upload.', $redirectUrl);
        }

        if (!File::lockFolderPath($id, $folderPath)) {
            $this->finish(false, 'The destination folder no longer exists. Nothing was uploaded.', self::filesUrl($id));
        }

        // PHP silently drops files beyond max_file_uploads; tell the user instead of losing them
        $sentCount = (isset($_POST['paths']) && is_array($_POST['paths'])) ? count($_POST['paths']) : 0;
        $notReceived = max(0, $sentCount - count($entries));
        $limit = maxFilesPerUpload();

        $results = [];
        foreach ($entries as $index => $entry) {
            if ($index >= $limit) {
                $results[] = ['name' => $entry['display'], 'status' => 'failed',
                    'message' => 'Too many files in one request (limit ' . $limit . ').'];
                continue;
            }
            $results[] = $this->storeOneUpload($id, $folderPath, $entry, $note);
        }
        for ($i = 0; $i < $notReceived; $i++) {
            $results[] = ['name' => '(file not received)', 'status' => 'failed',
                'message' => 'The server accepts at most ' . (int)ini_get('max_file_uploads') . ' files per request.'];
        }

        list($ok, $summary, $failures) = $this->summarizeUploads($results);

        if (wantsJson()) {
            jsonResponse([
                'ok'       => $ok,
                'message'  => $summary,
                'results'  => $results,
                'redirect' => $redirectUrl,
            ], 200);
        }

        $stored = count($results) - count($failures);
        if ($stored > 0) {
            flash('success', $summary);
        }
        if (!empty($failures)) {
            flash('error', count($results) === 1 ? $failures[0]['message'] : $this->failureList($failures));
        }
        redirect($redirectUrl);
    }

    /**
     * Validate and store a single uploaded file. Never throws.
     *
     * @param int    $projectId
     * @param string $baseFolder
     * @param array  $entry From collectUploadedFiles()
     * @param string|null $note
     * @return array{name: string, status: string, message: string, version?: int, file_id?: int}
     */
    private function storeOneUpload($projectId, $baseFolder, array $entry, $note)
    {
        $target = $baseFolder;
        if ($entry['relative_dir'] !== '') {
            $target = ($baseFolder !== '' ? $baseFolder . '/' : '') . $entry['relative_dir'];
        }

        $validated = $this->validateUploadedFile($entry['file']);
        if (isset($validated['error'])) {
            return ['name' => $entry['display'], 'status' => 'failed', 'message' => $validated['error']];
        }

        try {
            $stored = FileVersioning::storeUpload(
                $projectId,
                $target,
                $validated,
                Auth::id(),
                $note,
                $entry['relative_dir'] !== ''
            );

            if ($stored['result'] === FileVersioning::UNCHANGED) {
                $message = '"' . $stored['filename'] . '" is identical to the current version (v'
                    . $stored['version_number'] . '), so no new version was created.';
            } else {
                $message = 'File "' . $stored['filename'] . '" uploaded successfully (v' . $stored['version_number'] . ').';
            }

            return [
                'name'    => $entry['display'],
                'status'  => $stored['result'],
                'message' => $message,
                'version' => $stored['version_number'],
                'file_id' => $stored['file_id'],
            ];
        } catch (UploadRejectedException $e) {
            return ['name' => $entry['display'], 'status' => 'failed', 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            if (self::isConcurrentConflict($e)) {
                Logger::info('upload.concurrent_name_conflict', ['project_id' => (int)$projectId, 'filename' => $validated['filename']]);
                return ['name' => $entry['display'], 'status' => 'failed',
                    'message' => 'Someone else created "' . $validated['filename'] . '" at the same moment. '
                        . 'Nothing was saved - upload again to add your file as a new version.'];
            }

            Logger::exception($e, 'upload.failed', ['project_id' => (int)$projectId, 'filename' => $validated['filename']]);
            return ['name' => $entry['display'], 'status' => 'failed',
                'message' => config('debug', false) ? 'Failed to upload file: ' . $e->getMessage() : 'Failed to upload file. Please try again.'];
        }
    }

    /**
     * @param array $results
     * @return array [bool $ok, string $summary, array $failures]
     */
    private function summarizeUploads(array $results)
    {
        $counts = ['created' => 0, 'versioned' => 0, 'unchanged' => 0, 'failed' => 0];
        $failures = [];
        foreach ($results as $result) {
            $counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
            if ($result['status'] === 'failed') {
                $failures[] = $result;
            }
        }

        if (count($results) === 1) {
            return [empty($failures), $results[0]['message'], $failures];
        }

        $parts = [];
        if ($counts['created'] > 0) {
            $parts[] = $counts['created'] . ' new file' . ($counts['created'] === 1 ? '' : 's');
        }
        if ($counts['versioned'] > 0) {
            $parts[] = $counts['versioned'] . ' new version' . ($counts['versioned'] === 1 ? '' : 's');
        }
        if ($counts['unchanged'] > 0) {
            $parts[] = $counts['unchanged'] . ' unchanged';
        }
        if ($counts['failed'] > 0) {
            $parts[] = $counts['failed'] . ' failed';
        }

        $stored = count($results) - $counts['failed'];
        $summary = 'Uploaded ' . $stored . ' of ' . count($results) . ' files (' . implode(', ', $parts) . ').';

        return [empty($failures), $summary, $failures];
    }

    /**
     * @param array $failures
     * @return string
     */
    private function failureList(array $failures)
    {
        $lines = [];
        foreach (array_slice($failures, 0, 5) as $failure) {
            $lines[] = $failure['name'] . ': ' . $failure['message'];
        }
        if (count($failures) > 5) {
            $lines[] = 'and ' . (count($failures) - 5) . ' more';
        }
        return count($failures) . ' file(s) could not be uploaded - ' . implode('; ', $lines);
    }

    /**
     * Create a new folder.
     *
     * @param int $id Project ID
     * @return void
     */
    public function createFolder($id)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'editor');
        CSRF::validateOrFail();

        $parentPath = $this->sanitizePath($_POST['parent_path'] ?? '');
        $rawName = trim($_POST['folder_name'] ?? '');
        $folderName = sanitizeFilename($rawName);
        $redirectUrl = self::filesUrl($id, $parentPath);

        if ($rawName === '' || $folderName === 'unnamed_file') {
            flash('error', 'Folder name cannot be empty.');
            redirect($redirectUrl);
        }

        if (strlen($folderName) > 100) {
            flash('error', 'Folder name must be 100 characters or fewer.');
            redirect($redirectUrl);
        }

        Database::beginTransaction();
        try {
            // Parent folder must exist and stay locked until commit
            if (!File::lockFolderPath($id, $parentPath)) {
                Database::rollBack();
                flash('error', 'The parent folder no longer exists. The folder was not created.');
                redirect(self::filesUrl($id));
            }

            $folderId = File::createFolder($id, $parentPath, $folderName, Auth::id());
            Project::touch($id);

            AuditEvent::log(Auth::id(), $id, 'folder.create', 'file', $folderId, ['folder' => $folderName, 'path' => $parentPath]);

            Database::commit();
            flash('success', 'Folder "' . $folderName . '" created.');
        } catch (DuplicateNameException $e) {
            Database::rollBackIfActive();
            flash('error', $e->getMessage());
        } catch (\Throwable $e) {
            Database::rollBackIfActive();
            if (self::isConcurrentConflict($e)) {
                flash('error', 'A file or folder with that name already exists at this location.');
            } else {
                Logger::exception($e, 'folder.create_failed', ['project_id' => (int)$id, 'folder' => $folderName]);
                flash('error', 'Failed to create folder. Please try again.');
            }
        }

        redirect($redirectUrl);
    }

    /**
     * Rename a file or folder (editor or owner).
     *
     * @param int $id     Project ID
     * @param int $fileId File or folder ID
     * @return void
     */
    public function rename($id, $fileId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'editor');
        CSRF::validateOrFail();

        $file = File::findById($fileId, $id);
        if (!$file) {
            Access::deny(404, 'File or folder not found.');
        }

        $redirectUrl = self::filesUrl($id, $file['folder_path']);

        $rawNewName = trim($_POST['new_name'] ?? '');
        if ($rawNewName === '') {
            flash('error', 'New name cannot be empty.');
            redirect($redirectUrl);
        }

        $newName = sanitizeFilename($rawNewName);
        if (strlen($newName) > 255 || ((int)$file['is_folder'] === 1 && strlen($newName) > 100)) {
            flash('error', 'Name exceeds maximum allowed length.');
            redirect($redirectUrl);
        }

        if ((int)$file['is_folder'] === 0) {
            $policyError = self::filenamePolicyError($newName);
            if ($policyError !== null) {
                flash('error', $policyError);
                redirect($redirectUrl);
            }
        }

        try {
            $result = File::rename($fileId, $id, $newName);
            Project::touch($id);

            AuditEvent::log(
                Auth::id(),
                $id,
                $result['is_folder'] ? 'folder.rename' : 'file.rename',
                'file',
                (int)$fileId,
                ['old_name' => $result['old_name'], 'new_name' => $result['new_name']]
            );

            flash('success', 'Renamed "' . $result['old_name'] . '" to "' . $result['new_name'] . '".');
        } catch (\PDOException $e) {
            Logger::exception($e, 'rename.failed', ['project_id' => (int)$id, 'file_id' => (int)$fileId]);
            flash('error', config('debug', false) ? $e->getMessage() : 'Database error while renaming item.');
        } catch (\RuntimeException $e) {
            // DuplicateNameException and "not found" carry user-facing messages
            flash('error', $e->getMessage());
        }

        redirect($redirectUrl);
    }

    /**
     * Move a file or folder (and everything inside it) to Trash (editor or owner).
     * Nothing is destroyed: all versions are kept and the item can be restored from Trash.
     *
     * @param int $id     Project ID
     * @param int $fileId File or folder ID
     * @return void
     */
    public function delete($id, $fileId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'editor');
        CSRF::validateOrFail();

        $file = File::findById($fileId, $id);
        if (!$file) {
            Access::deny(404, 'File or folder not found.');
        }

        $redirectUrl = self::filesUrl($id, $file['folder_path']);

        try {
            $result = File::softDeleteRecursive($fileId, $id, Auth::id());
            Project::touch($id);

            AuditEvent::log(
                Auth::id(),
                $id,
                $result['is_folder'] ? 'folder.delete' : 'file.delete',
                'file',
                (int)$fileId,
                ['filename' => $result['filename'], 'affected_count' => $result['affected_count']]
            );

            if ($result['is_folder']) {
                $inside = $result['affected_count'] - 1;
                flash('success', 'Moved folder "' . $result['filename'] . '"'
                    . ($inside > 0 ? ' and ' . $inside . ' item' . ($inside === 1 ? '' : 's') . ' inside it' : '')
                    . ' to Trash. You can restore it from Trash.');
            } else {
                flash('success', 'Moved "' . $result['filename'] . '" to Trash. You can restore it from Trash.');
            }
        } catch (\Throwable $e) {
            Logger::exception($e, 'delete.failed', ['project_id' => (int)$id, 'file_id' => (int)$fileId]);
            flash('error', 'Failed to delete item.');
        }

        redirect($redirectUrl);
    }

    /**
     * Download the current version of a file under its current (logical) name.
     *
     * @param int $id     Project ID
     * @param int $fileId File ID
     * @return void
     */
    public function download($id, $fileId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'viewer');

        $file = File::findById($fileId, $id);
        if (!$file || $file['is_folder'] || empty($file['current_version_id'])) {
            Access::deny(404, 'File not found.');
        }

        $version = FileVersion::find($file['current_version_id']);
        if (!$version || !$this->isPathInsideStorage($version['storage_path']) || !file_exists($version['storage_path'])) {
            Access::deny(404, 'File storage payload not found on disk.');
        }

        // The file's current name, not the name it had when this version was uploaded
        FileDelivery::send($version['storage_path'], $file['filename'], $version['mime_type']);
    }

    /**
     * Preview file contents (text, code, or images).
     *
     * @param int $id     Project ID
     * @param int $fileId File ID
     * @return void
     */
    public function preview($id, $fileId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'viewer');

        $file = File::findById($fileId, $id);
        if (!$file || $file['is_folder'] || empty($file['current_version_id'])) {
            Access::deny(404, 'File not found.');
        }

        $version = FileVersion::find($file['current_version_id']);
        if (!$version) {
            Access::deny(404, 'File version not found.');
        }

        // Decide by the file's current name; fall back to the detected content type
        // for extensionless files such as Makefile or LICENSE
        $extension = fileExtension($file['filename']);
        $mime = (string)$version['mime_type'];
        $isImage = isImagePreviewable($extension) && strpos($mime, 'image/') === 0;
        $isText = !$isImage && (isTextPreviewable($extension) || ($extension === '' && strpos($mime, 'text/') === 0));

        $content = null;
        $truncated = false;
        $previewLimit = 1048576; // 1 MB
        if ($isText && $this->isPathInsideStorage($version['storage_path']) && file_exists($version['storage_path'])) {
            $content = file_get_contents($version['storage_path'], false, null, 0, $previewLimit);
            $truncated = (int)$version['file_size'] > $previewLimit;
        }

        View::render('files/preview', [
            'project'      => $project,
            'file'         => $file,
            'version'      => $version,
            'isText'       => $isText,
            'isImage'      => $isImage,
            'content'      => $content,
            'truncated'    => $truncated,
            'previewLimit' => $previewLimit,
            'openConflicts' => Access::roleAtLeast($userRole, 'editor') ? FileConflict::openForUser($id, Auth::id(), $fileId) : [],
            'extension'    => $extension,
            'breadcrumbs'  => $this->buildBreadcrumbs($file['folder_path'] ?? ''),
            'userRole'     => $userRole,
            'pageTitle'    => $file['filename'] . ' - Preview',
        ]);
    }

    /**
     * View version history of a file.
     *
     * @param int $id     Project ID
     * @param int $fileId File ID
     * @return void
     */
    public function history($id, $fileId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'viewer');

        $file = File::findById($fileId, $id);
        if (!$file || $file['is_folder']) {
            Access::deny(404, 'File not found.');
        }

        View::render('files/history', [
            'project'     => $project,
            'file'        => $file,
            'versions'    => FileVersion::getForFile($fileId),
            'breadcrumbs' => $this->buildBreadcrumbs($file['folder_path'] ?? ''),
            'userRole'    => $userRole,
            'pageTitle'   => $file['filename'] . ' - History',
        ]);
    }

    /**
     * Download name for a historical version: "<current name>-v<N>.<ext>".
     *
     * @param string $logicalName      The file's current name
     * @param string $versionFilename  Name the version was uploaded under
     * @param int    $versionNumber
     * @return string
     */
    private static function versionDownloadName($logicalName, $versionFilename, $versionNumber)
    {
        $ext = fileExtension($versionFilename);
        if ($ext === '') {
            $ext = fileExtension($logicalName);
        }
        $logicalExt = fileExtension($logicalName);
        $base = ($logicalExt !== '') ? substr($logicalName, 0, -(strlen($logicalExt) + 1)) : $logicalName;

        return $base . '-v' . (int)$versionNumber . ($ext !== '' ? '.' . $ext : '');
    }

    /**
     * Download a specific historic version of a file.
     *
     * @param int $id        Project ID
     * @param int $fileId    File ID
     * @param int $versionId Version ID
     * @return void
     */
    public function downloadVersion($id, $fileId, $versionId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'viewer');

        $file = File::findById($fileId, $id);
        if (!$file) {
            Access::deny(404, 'File not found.');
        }

        $version = FileVersion::findForFile($versionId, $fileId);
        if (!$version || !$this->isPathInsideStorage($version['storage_path']) || !file_exists($version['storage_path'])) {
            Access::deny(404, 'Requested version payload not found.');
        }

        FileDelivery::send(
            $version['storage_path'],
            self::versionDownloadName($file['filename'], $version['original_filename'], $version['version_number']),
            $version['mime_type']
        );
    }

    /**
     * Restore an earlier version as the current version (creates a new version).
     *
     * @param int $id        Project ID
     * @param int $fileId    File ID
     * @param int $versionId Historic version ID to restore
     * @return void
     */
    public function restoreVersion($id, $fileId, $versionId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'editor');
        CSRF::validateOrFail();

        $historyUrl = '/projects/' . (int)$id . '/files/' . (int)$fileId . '/history';
        $file = File::findById($fileId, $id);
        if (!$file || $file['is_folder']) {
            Access::deny(404, 'File not found.');
        }

        $note = FileVersion::normalizeNote($_POST['note'] ?? null);

        try {
            $result = FileVersioning::restoreVersion($id, $fileId, $versionId, Auth::id(), $note);
            if ($result['result'] === FileVersioning::UNCHANGED) {
                $this->finish(true, 'Version ' . $result['restored_from'] . ' already matches the current content. Nothing changed.', $historyUrl);
            }
            $this->finish(true, 'Version ' . $result['restored_from'] . ' restored successfully as v' . $result['version_number'] . '.', $historyUrl);
        } catch (UploadRejectedException $e) {
            $this->finish(false, $e->getMessage(), $historyUrl);
        } catch (\Throwable $e) {
            Logger::exception($e, 'restore.failed', [
                'project_id' => (int)$id,
                'file_id'    => (int)$fileId,
                'version_id' => (int)$versionId,
            ]);
            $this->finish(false, config('debug', false) ? 'Failed to restore version: ' . $e->getMessage() : 'Failed to restore version. Please try again.', $historyUrl);
        }
    }

    /**
     * Replace an existing file with a new version, enforcing optimistic concurrency control.
     *
     * @param int $id     Project ID
     * @param int $fileId File ID
     * @return void
     */
    public function replace($id, $fileId)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'editor');
        CSRF::validateOrFail();

        $file = File::findById($fileId, $id);
        if (!$file || $file['is_folder']) {
            Access::deny(404, 'File not found.');
        }

        $previewUrl = '/projects/' . (int)$id . '/files/' . (int)$fileId . '/preview';

        // Require expected_version_id so optimistic concurrency cannot be bypassed
        $expectedVersionId = (int)($_POST['expected_version_id'] ?? 0);
        if ($expectedVersionId <= 0) {
            $this->finish(false, 'Missing version check token. Please refresh the page and try again.', $previewUrl);
        }

        if (!isset($_FILES['file']) || (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $this->finish(false, 'Please choose a replacement file.', $previewUrl);
        }

        $validated = $this->validateUploadedFile($_FILES['file']);
        if (isset($validated['error'])) {
            $this->finish(false, $validated['error'], $previewUrl);
        }

        $note = FileVersion::normalizeNote($_POST['note'] ?? null);

        try {
            $result = FileVersioning::replace($id, $fileId, $validated, $expectedVersionId, Auth::id(), $note);
            if ($result['result'] === FileVersioning::CONFLICT) {
                // Someone saved a newer version first: the upload is kept, the user decides
                $conflictUrl = '/projects/' . (int)$id . '/conflicts/' . (int)$result['conflict_id'];
                $message = 'Someone saved a newer version (v' . $result['version_number'] . ') of "' . $result['filename']
                    . '" after you opened it. Your upload was kept, not lost: choose how to resolve the conflict.';
                flash('warning', $message);
                if (wantsJson()) {
                    jsonResponse(['ok' => false, 'conflict' => true, 'message' => $message, 'redirect' => $conflictUrl], 409);
                }
                redirect($conflictUrl);
            }
            if ($result['result'] === FileVersioning::UNCHANGED) {
                $this->finish(true, 'The uploaded file is identical to the current version (v' . $result['version_number'] . '). No new version was created.', $previewUrl);
            }
            $this->finish(true, 'File replaced successfully with version ' . $result['version_number'] . '.', $previewUrl);
        } catch (UploadRejectedException $e) {
            $this->finish(false, $e->getMessage(), $previewUrl);
        } catch (\Throwable $e) {
            Logger::exception($e, 'replace.failed', ['project_id' => (int)$id, 'file_id' => (int)$fileId]);
            $this->finish(false, config('debug', false) ? 'Replacement failed: ' . $e->getMessage() : 'Replacement failed. Please try again.', $previewUrl);
        }
    }

    /**
     * Download the whole project, or one folder (?path=), as a ZIP archive.
     * Contains the current version of every file; empty folders are kept.
     *
     * @param int $id Project ID
     * @return void
     */
    public function downloadZip($id)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, 'viewer');

        $folder = $this->sanitizePath($_GET['path'] ?? '');
        $backUrl = self::filesUrl($id, $folder);
        $prefix = $folder !== '' ? $folder . '/' : '';

        $entries = [];
        foreach (File::getAllInProject($id) as $f) {
            $path = ($f['folder_path'] !== '' ? $f['folder_path'] . '/' : '') . $f['filename'];
            if ($prefix !== '' && strpos($path, $prefix) !== 0) {
                continue;
            }
            $entries[] = ['source' => $f['storage_path'], 'name' => substr($path, strlen($prefix)), 'size' => (int)$f['file_size']];
        }

        $emptyDirs = [];
        foreach (File::getFolderPaths($id) as $dirPath) {
            if ($prefix === '' || strpos($dirPath, $prefix) === 0) {
                $relative = substr($dirPath, strlen($prefix));
                if ($relative !== '') {
                    $emptyDirs[] = $relative;
                }
            }
        }

        try {
            FileDelivery::assertZipWithinLimits($entries, (int)config('export.max_zip_bytes', 1073741824), (int)config('export.max_zip_files', 10000));
            $zip = FileDelivery::buildZip($entries, $emptyDirs);
        } catch (UploadRejectedException $e) {
            flash('error', $e->getMessage());
            redirect($backUrl);
        } catch (\Throwable $e) {
            Logger::exception($e, 'zip_export.failed', ['project_id' => (int)$id]);
            flash('error', 'Failed to generate ZIP archive.');
            redirect($backUrl);
        }

        AuditEvent::log(Auth::id(), $id, 'project.export_zip', 'project', $id, $folder !== '' ? ['path' => $folder] : null);

        $archiveTitle = $project['name'] . ($folder !== '' ? '-' . str_replace('/', '-', $folder) : '');
        FileDelivery::send($zip['path'], FileDelivery::archiveName($archiveTitle), 'application/zip', true);
    }
}
