<?php
/**
 * Router script for PHP's built-in web server during integration testing.
 * Mirrors public/.htaccess rewrite behavior and isolates DB/storage when VC_TEST_MODE=1.
 */

$uriPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$publicDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public';
$candidate = realpath($publicDir . $uriPath);

// Serve static assets from public/ directly (never serve dotfiles)
if (
    $uriPath !== '/'
    && $candidate !== false
    && strpos($candidate, realpath($publicDir) . DIRECTORY_SEPARATOR) === 0
    && is_file($candidate)
    && basename($candidate)[0] !== '.'
    && pathinfo($candidate, PATHINFO_EXTENSION) !== 'php'
) {
    return false;
}

// Configure isolated test environment overrides before Autoload.php reads .env
if (getenv('VC_TEST_MODE') === '1') {
    $overrides = [
        'APP_URL'      => getenv('VC_TEST_APP_URL') ?: 'http://127.0.0.1:8899',
        'APP_DEBUG'    => 'false',
        'DB_HOST'      => getenv('VC_TEST_DB_HOST') ?: '127.0.0.1',
        'DB_PORT'      => getenv('VC_TEST_DB_PORT') ?: '3307',
        'DB_NAME'      => getenv('VC_TEST_DB_NAME') ?: 'project_workspace',
        'DB_USER'      => getenv('VC_TEST_DB_USER') ?: 'root',
        'DB_PASS'      => getenv('VC_TEST_DB_PASS') !== false ? getenv('VC_TEST_DB_PASS') : '',
        'STORAGE_PATH' => getenv('VC_TEST_STORAGE_PATH') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_http_test_storage',
    ];
    foreach ($overrides as $k => $v) {
        putenv("{$k}={$v}");
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
    }
}

$_GET['_url'] = $uriPath;
require $publicDir . DIRECTORY_SEPARATOR . 'index.php';
