<?php
/**
 * Application Configuration
 *
 * Values are loaded from environment variables (.env file).
 */

$sessionSecureEnv = getenv('SESSION_SECURE');
$sessionSecure = ($sessionSecureEnv !== false && $sessionSecureEnv !== '')
    ? filter_var($sessionSecureEnv, FILTER_VALIDATE_BOOLEAN)
    : null;

return [
    'name' => getenv('APP_NAME') ?: 'ULTAPULTA',
    'url' => getenv('APP_URL') ?: 'http://localhost',
    'debug' => filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOLEAN),

    // Timestamps are always stored in UTC. This only controls how they are displayed
    // (any PHP time zone identifier, e.g. "Asia/Kolkata", "Europe/Berlin").
    'display_timezone' => getenv('APP_DISPLAY_TIMEZONE') ?: 'UTC',

    'database' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '3306',
        'name' => getenv('DB_NAME') ?: 'project_workspace',
        'user' => getenv('DB_USER') ?: 'root',
        'pass' => getenv('DB_PASS') ?: '',
        'charset' => 'utf8mb4',
    ],

    'session' => [
        'lifetime' => (int)(getenv('SESSION_LIFETIME') ?: 7200),
        'secure' => $sessionSecure,
        'samesite' => getenv('SESSION_SAMESITE') ?: 'Lax',
    ],

    'storage' => [
        'path' => getenv('STORAGE_PATH') ?: BASE_PATH . '/storage/files',
    ],

    'upload' => [
        'max_size' => (int)(getenv('MAX_UPLOAD_SIZE') ?: 52428800),
        // Files per upload request (PHP's max_file_uploads also applies; the smaller wins).
        // The browser splits larger selections into several requests automatically.
        'max_files' => (int)(getenv('MAX_UPLOAD_FILES') ?: 50),
        // Allow names without an extension (Makefile, LICENSE, .gitignore).
        // Content checks for executables and PHP code still apply.
        'allow_extensionless' => getenv('ALLOW_EXTENSIONLESS_UPLOADS') === false || getenv('ALLOW_EXTENSIONLESS_UPLOADS') === ''
            ? true
            : filter_var(getenv('ALLOW_EXTENSIONLESS_UPLOADS'), FILTER_VALIDATE_BOOLEAN),
        'allowed_extensions' => array_filter(
            explode(',', getenv('ALLOWED_EXTENSIONS') ?: 'txt,md,html,css,js,json,xml,csv,php,py,rb,java,c,cpp,h,hpp,sql,sh,bat,yml,yaml,ini,cfg,conf,log,pdf,doc,docx,xls,xlsx,ppt,pptx,png,jpg,jpeg,gif,svg,ico,zip,tar,gz')
        ),
    ],

    'ui' => [
        // Items per page in the file browser
        'files_per_page' => (int)(getenv('FILES_PER_PAGE') ?: 200),
    ],

    'export' => [
        // Limits for one ZIP export (bytes of current file versions / number of files).
        // The archive is built in the temp directory, so keep max_zip_bytes below its free space.
        'max_zip_bytes' => (int)(getenv('MAX_ZIP_BYTES') ?: 1073741824),
        'max_zip_files' => (int)(getenv('MAX_ZIP_FILES') ?: 10000),
    ],

    'rate_limit' => [
        // Failed sign-ins allowed per account (from any IP) within the window
        'login_attempts' => (int)(getenv('RATE_LIMIT_LOGIN_ATTEMPTS') ?: 5),
        // Failed sign-ins allowed per client IP (across all accounts) within the window
        'login_ip_attempts' => (int)(getenv('RATE_LIMIT_LOGIN_IP_ATTEMPTS') ?: 20),
        'login_window' => (int)(getenv('RATE_LIMIT_LOGIN_WINDOW') ?: 900),
        // Reverse proxies whose X-Forwarded-For header is trusted (comma-separated IPs)
        'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', getenv('TRUSTED_PROXIES') ?: '')))),
        'register_attempts' => (int)(getenv('RATE_LIMIT_REGISTER_ATTEMPTS') ?: 5),
        'register_window' => (int)(getenv('RATE_LIMIT_REGISTER_WINDOW') ?: 3600),
        'invite_attempts' => (int)(getenv('RATE_LIMIT_INVITE_ATTEMPTS') ?: 10),
        'invite_window' => (int)(getenv('RATE_LIMIT_INVITE_WINDOW') ?: 3600),
    ],

    'invitations' => [
        'expiry_hours' => (int)(getenv('INVITATION_EXPIRY_HOURS') ?: 168),
    ],

    // While this file exists every request gets 503 (see bin/maintenance.php)
    'maintenance_file' => getenv('MAINTENANCE_FILE') ?: BASE_PATH . '/storage/maintenance.flag',

    'deleted_retention_days' => (int)(getenv('DELETED_RETENTION_DAYS') ?: 30),

    // Days after which items in a project's Trash are purged by bin/purge-deleted.php.
    // 0 (default) = never purge automatically; only the owner's explicit
    // "Delete permanently" removes file versions.
    'trash_retention_days' => (int)(getenv('TRASH_RETENTION_DAYS') ?: 0),

    'log' => [
        // Private application log (JSON lines). Must be outside the public web root.
        'path' => getenv('LOG_PATH') ?: BASE_PATH . '/storage/logs/app.log',
        // debug | info | warning | error | critical
        'level' => getenv('LOG_LEVEL') ?: 'info',
    ],
];
