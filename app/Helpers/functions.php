<?php

/**
 * Global helper functions.
 */

/**
 * Escape a string for safe HTML output.
 *
 * @param string|null $value
 * @return string
 */
function e($value)
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Redirect to a URL.
 *
 * @param string $url
 * @return void
 */
function redirect($url)
{
    header('Location: ' . $url);
    exit;
}

/**
 * Get the application base URL.
 *
 * @param string $path
 * @return string
 */
function url($path = '')
{
    $base = rtrim($GLOBALS['app_config']['url'] ?? '', '/');
    return $base . '/' . ltrim($path, '/');
}

/**
 * URL of a file in public/assets with a version stamp (its modification time),
 * so browsers fetch the new CSS/JS after a deployment instead of a cached copy.
 *
 * @param string $path Path inside public/assets, e.g. 'css/app.css'
 * @return string
 */
function asset($path)
{
    $path = ltrim((string)$path, '/');
    $publicDir = defined('PUBLIC_PATH') ? PUBLIC_PATH : dirname(__DIR__, 2) . '/public';
    $file = $publicDir . '/assets/' . $path;
    $version = is_file($file) ? filemtime($file) : '';
    return '/assets/' . $path . ($version !== '' ? '?v=' . $version : '');
}

/**
 * Get the current request URI.
 *
 * @return string
 */
function currentUrl()
{
    return $_SERVER['REQUEST_URI'] ?? '/';
}

/**
 * Get a configuration value.
 *
 * @param string $key Dot-notation key (e.g., 'upload.max_size')
 * @param mixed $default
 * @return mixed
 */
function config($key, $default = null)
{
    $config = $GLOBALS['app_config'] ?? [];
    $keys = explode('.', $key);

    foreach ($keys as $k) {
        if (!is_array($config) || !isset($config[$k])) {
            return $default;
        }
        $config = $config[$k];
    }

    return $config;
}

/**
 * Set a flash message in the session.
 *
 * @param string $type 'success', 'error', 'warning', 'info'
 * @param string $message
 * @return void
 */
function flash($type, $message)
{
    \App\Core\Session::set('flash_' . $type, $message);
}

/**
 * Get and clear a flash message.
 *
 * @param string $type
 * @return string|null
 */
function getFlash($type)
{
    return \App\Core\Session::flash('flash_' . $type);
}

/**
 * Format a file size in human-readable form.
 *
 * @param int $bytes
 * @return string
 */
function formatFileSize($bytes)
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);

    return round($bytes, 2) . ' ' . $units[$pow];
}

/**
 * Format a datetime string for display.
 *
 * @param string $datetime
 * @return string
 */
function formatDate($datetime)
{
    if (empty($datetime)) {
        return '-';
    }
    // Stored values are UTC; show them in the configured display time zone
    $dt = new \DateTime($datetime, new \DateTimeZone('UTC'));
    $dt->setTimezone(displayTimezone());
    return $dt->format('M j, Y g:i A T');
}

/**
 * The time zone used to display timestamps (APP_DISPLAY_TIMEZONE, default UTC).
 *
 * @return \DateTimeZone
 */
function displayTimezone()
{
    static $cache = [];
    $name = (string)config('display_timezone', 'UTC');
    if (!isset($cache[$name])) {
        try {
            $cache[$name] = new \DateTimeZone($name);
        } catch (\Exception $e) {
            $cache[$name] = new \DateTimeZone('UTC');
        }
    }
    return $cache[$name];
}

/**
 * Format a datetime as relative time (e.g., "2 hours ago").
 *
 * @param string $datetime
 * @return string
 */
function timeAgo($datetime)
{
    $utc = new \DateTimeZone('UTC');
    $now = new \DateTime('now', $utc);
    $then = new \DateTime($datetime, $utc);
    $diff = $now->diff($then);

    if ($diff->y > 0) {
        return $diff->y . ' year' . ($diff->y > 1 ? 's' : '') . ' ago';
    }
    if ($diff->m > 0) {
        return $diff->m . ' month' . ($diff->m > 1 ? 's' : '') . ' ago';
    }
    if ($diff->d > 0) {
        return $diff->d . ' day' . ($diff->d > 1 ? 's' : '') . ' ago';
    }
    if ($diff->h > 0) {
        return $diff->h . ' hour' . ($diff->h > 1 ? 's' : '') . ' ago';
    }
    if ($diff->i > 0) {
        return $diff->i . ' minute' . ($diff->i > 1 ? 's' : '') . ' ago';
    }

    return 'just now';
}

/**
 * Get a file extension icon class for Bootstrap/Font Awesome.
 *
 * @param string $extension
 * @return string
 */
function fileIcon($extension)
{
    // Kept for compatibility; the plain UI shows no file-type pictograms.
    return '';
}

/**
 * Check if a file extension is previewable as text.
 *
 * @param string $extension
 * @return bool
 */
function isTextPreviewable($extension)
{
    $textExtensions = [
        'txt', 'md', 'html', 'htm', 'css', 'js', 'json', 'xml', 'csv',
        'php', 'py', 'rb', 'java', 'c', 'cpp', 'h', 'hpp', 'sql',
        'sh', 'bat', 'yml', 'yaml', 'ini', 'cfg', 'conf', 'log',
        'htaccess', 'env', 'gitignore', 'editorconfig',
    ];

    return in_array(strtolower($extension), $textExtensions);
}

/**
 * Check if a file is an image that can be previewed in browser.
 *
 * @param string $extension
 * @return bool
 */
function isImagePreviewable($extension)
{
    return in_array(strtolower($extension), ['png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'webp']);
}

/**
 * Sanitize a filename for safe storage.
 *
 * @param string $filename
 * @return string
 */
function sanitizeFilename($filename)
{
    // Strip path components and null bytes
    $filename = str_replace("\0", '', (string)$filename);
    $filename = str_replace(['/', '\\'], '', $filename);

    // A dotfile such as ".gitignore" keeps its single leading dot. Names that start
    // with ".." (traversal attempts) do not qualify and lose all leading dots below.
    $isDotfile = (bool)preg_match('/^\.[^.\s]/', $filename);

    // Iteratively remove directory traversal sequences
    while (strpos($filename, '..') !== false) {
        $filename = str_replace('..', '', $filename);
    }

    // Replace problematic characters
    $filename = preg_replace('/[^\w\.\-\s]/', '_', $filename);

    // Trim whitespace and dots from edges
    $filename = trim($filename, " \t\n\r\0\x0B.");

    // Ensure not empty
    if (empty($filename)) {
        $filename = 'unnamed_file';
    } elseif ($isDotfile) {
        $filename = '.' . $filename;
    }

    return $filename;
}

/**
 * One-sentence description of what a project role may do (shown in the UI).
 *
 * @param string $role
 * @return string
 */
function roleDescription($role)
{
    switch ($role) {
        case 'owner':
            return 'Full control: files, checkpoints, collaborators, settings and deletion.';
        case 'editor':
            return 'Can upload, replace, rename, delete and restore files, and create checkpoints.';
        default:
            return 'Can browse, preview and download files and view history and activity.';
    }
}

/**
 * Render the shared project header and tab bar.
 *
 * @param array      $project
 * @param string     $userRole
 * @param string     $active
 * @param array|null $storageUsage
 * @return void
 */
function projectNav(array $project, $userRole, $active, $storageUsage = null)
{
    \App\Core\View::renderPartial('partials/project_nav', [
        'project'      => $project,
        'userRole'     => $userRole,
        'active'       => $active,
        'storageUsage' => $storageUsage,
    ]);
}

/**
 * Lower-case extension of a filename, treating dotfiles as having none.
 *
 * pathinfo('.gitignore') reports the extension "gitignore"; for upload policy
 * a dotfile is an extensionless name, so this returns ''. ".eslintrc.json" → "json".
 *
 * @param string $filename
 * @return string
 */
function fileExtension($filename)
{
    $filename = (string)$filename;
    if ($filename !== '' && $filename[0] === '.' && strpos($filename, '.', 1) === false) {
        return '';
    }
    return strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
}

/**
 * Whether two extensions denote the same file type (jpg/jpeg, yml/yaml, ...).
 *
 * @param string $a
 * @param string $b
 * @return bool
 */
function extensionsEquivalent($a, $b)
{
    $aliases = ['jpeg' => 'jpg', 'yaml' => 'yml', 'htm' => 'html', 'tiff' => 'tif', 'markdown' => 'md'];
    $a = strtolower((string)$a);
    $b = strtolower((string)$b);
    $a = $aliases[$a] ?? $a;
    $b = $aliases[$b] ?? $b;
    return $a === $b;
}

/**
 * Whether the client asked for a JSON response (AJAX upload, etc.).
 *
 * @return bool
 */
function wantsJson()
{
    $requestedWith = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
    $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    return $requestedWith === 'xmlhttprequest' || strpos($accept, 'application/json') !== false;
}

/**
 * Set the HTTP status code, including codes Apache does not know by itself.
 *
 * Apache (mod_php) turns a bare http_response_code(419) into "500 Internal Server
 * Error" because 419 is not in its status table; sending the full status line works
 * on Apache, PHP-FPM and the built-in server alike.
 *
 * @param int $code
 * @return void
 */
function setHttpStatus($code)
{
    $code = (int)$code;
    if (headers_sent()) {
        return;
    }
    $custom = [419 => 'Page Expired'];
    if (isset($custom[$code])) {
        $protocol = $_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1';
        if (!preg_match('#^HTTP/\d(\.\d)?$#', $protocol)) {
            $protocol = 'HTTP/1.1';
        }
        header($protocol . ' ' . $code . ' ' . $custom[$code], true, $code);
        return;
    }
    http_response_code($code);
}

/**
 * Send a JSON response and stop.
 *
 * @param array $data
 * @param int   $status
 * @return void
 */
function jsonResponse(array $data, $status = 200)
{
    if (!headers_sent()) {
        setHttpStatus((int)$status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

/**
 * Answer a rate-limited request and stop.
 *
 * AJAX/JSON callers get HTTP 429 with Retry-After; normal form posts are sent
 * back to the form with the message (a 429 page would lose what was typed).
 *
 * @param string $message
 * @param string $redirectTo   Where a form post goes back to
 * @param int    $retryAfter   Seconds until a retry can succeed
 * @return void
 */
function rateLimitedResponse($message, $redirectTo, $retryAfter)
{
    if (wantsJson()) {
        if (!headers_sent()) {
            header('Retry-After: ' . max(1, (int)$retryAfter));
        }
        jsonResponse(['ok' => false, 'error' => $message], 429);
    }
    flash('error', $message);
    redirect($redirectTo);
}

/**
 * Maximum number of files accepted in one upload request.
 *
 * PHP silently drops files beyond max_file_uploads, so the smaller limit wins.
 *
 * @return int
 */
function maxFilesPerUpload()
{
    $appLimit = max(1, (int)config('upload.max_files', 50));
    $iniLimit = (int)ini_get('max_file_uploads');
    return $iniLimit > 0 ? min($appLimit, $iniLimit) : $appLimit;
}

/**
 * Largest request body PHP will accept, in bytes (0 = unlimited).
 *
 * @return int
 */
function postMaxBytes()
{
    return iniSizeToBytes(ini_get('post_max_size'));
}

/**
 * Validate that a redirect URL is a safe local relative path.
 *
 * @param string|null $path
 * @return string
 */
function safeRedirectPath($path)
{
    if (!is_string($path) || $path === '') {
        return '/projects';
    }

    // Strip CR/LF to prevent header injection
    $path = str_replace(["\r", "\n"], '', $path);

    // Must start with a single '/' and not '//' or '/\'
    if ($path[0] !== '/' || (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\'))) {
        return '/projects';
    }

    return $path;
}

/**
 * Convert a php.ini shorthand size ("8M", "2G", "512K", "1048576") to bytes.
 *
 * Returns 0 for empty/zero values (which PHP treats as "no limit" for post_max_size).
 *
 * @param string|int|false|null $value
 * @return int
 */
function iniSizeToBytes($value)
{
    if ($value === false || $value === null) {
        return 0;
    }

    $value = trim((string)$value);
    if ($value === '') {
        return 0;
    }

    $unit = strtolower(substr($value, -1));
    $number = (float)$value;

    switch ($unit) {
        case 'g':
            $number *= 1024;
            // no break
        case 'm':
            $number *= 1024;
            // no break
        case 'k':
            $number *= 1024;
    }

    return (int)$number;
}

/**
 * The largest single upload this server will actually accept, in bytes.
 *
 * The application limit (MAX_UPLOAD_SIZE) is only effective if PHP's own
 * upload_max_filesize and post_max_size allow it, so the smallest wins.
 *
 * @return int
 */
function effectiveUploadLimit()
{
    $limits = [];

    $appLimit = (int)config('upload.max_size', 52428800);
    if ($appLimit > 0) {
        $limits[] = $appLimit;
    }

    $fileLimit = iniSizeToBytes(ini_get('upload_max_filesize'));
    if ($fileLimit > 0) {
        $limits[] = $fileLimit;
    }

    $postLimit = iniSizeToBytes(ini_get('post_max_size'));
    if ($postLimit > 0) {
        $limits[] = $postLimit;
    }

    return empty($limits) ? 0 : min($limits);
}

/**
 * Human-readable message for a PHP upload error code.
 *
 * @param int $code One of the UPLOAD_ERR_* constants
 * @return string
 */
function uploadErrorMessage($code)
{
    $limit = formatFileSize(effectiveUploadLimit());

    switch ((int)$code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'The file is larger than the maximum upload size of ' . $limit . '.';
        case UPLOAD_ERR_PARTIAL:
            return 'The upload was interrupted before it finished. Please try again.';
        case UPLOAD_ERR_NO_FILE:
            return 'Please select a file to upload.';
        case UPLOAD_ERR_NO_TMP_DIR:
        case UPLOAD_ERR_CANT_WRITE:
        case UPLOAD_ERR_EXTENSION:
            return 'The server could not store the upload. Please contact the administrator.';
        default:
            return 'File upload failed. Please try again.';
    }
}

/**
 * Detect a POST whose body exceeded post_max_size.
 *
 * PHP discards $_POST and $_FILES entirely in that case, so without this
 * check the request fails CSRF validation with a misleading message.
 *
 * @param array $server  Typically $_SERVER
 * @param array $post    Typically $_POST
 * @param array $files   Typically $_FILES
 * @param int|null $postMaxBytes Override for testing (null = read php.ini)
 * @return bool
 */
function isOversizedPost(array $server, array $post, array $files, $postMaxBytes = null)
{
    if (($server['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return false;
    }

    $postMax = $postMaxBytes !== null ? (int)$postMaxBytes : iniSizeToBytes(ini_get('post_max_size'));
    if ($postMax <= 0) {
        return false;
    }

    $contentLength = (int)($server['CONTENT_LENGTH'] ?? 0);

    return $contentLength > $postMax && empty($post) && empty($files);
}

/**
 * Get the client IP address safely.
 *
 * Trusts REMOTE_ADDR by default to prevent X-Forwarded-For spoofing
 * against rate limiting and audit logs.
 *
 * @return string
 */
function getClientIp()
{
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $trustedProxies = config('rate_limit.trusted_proxies', []);

    if (!empty($trustedProxies) && in_array($remoteAddr, $trustedProxies, true) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $candidate = trim($ips[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }

    return filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '127.0.0.1';
}
