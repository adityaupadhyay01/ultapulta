<?php
/**
 * Fallback PSR-4 Autoloader and Simple Environment Loader.
 *
 * Ensures the application functions seamlessly even before `composer install` is run.
 */

// 1. PSR-4 Autoloader for App\
spl_autoload_register(function ($class) {
    $prefix = 'App\\';
    $baseDir = dirname(__DIR__) . DIRECTORY_SEPARATOR;

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relativeClass = substr($class, $len);
    $file = $baseDir . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

// 2. Load helper functions
require_once dirname(__DIR__) . '/Helpers/functions.php';

// 3. Simple .env file loader
$envFile = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . '.env';
if (!file_exists($envFile)) {
    $envFile = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . '.env.example';
}

if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0 || strpos($line, '=') === false) {
            continue;
        }

        list($name, $value) = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value, " \t\n\r\0\x0B\"'");

        if (!array_key_exists($name, $_SERVER) && !array_key_exists($name, $_ENV)) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }
}
