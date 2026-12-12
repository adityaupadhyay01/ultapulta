<?php
/**
 * Front Controller
 *
 * All HTTP requests are routed through this file.
 * Apache's mod_rewrite directs requests here via .htaccess.
 */

// Define base paths
define('BASE_PATH', dirname(__DIR__));
define('PUBLIC_PATH', __DIR__);

// Autoload & Environment setup
if (file_exists(BASE_PATH . '/vendor/autoload.php')) {
    require_once BASE_PATH . '/vendor/autoload.php';
    if (class_exists(\Dotenv\Dotenv::class)) {
        $dotenv = new \Dotenv\Dotenv(BASE_PATH);
        $dotenv->load();
    }
} else {
    // Zero-dependency fallback autoloader
    require_once BASE_PATH . '/app/Core/Autoload.php';
}

// Load configuration
$config = require BASE_PATH . '/config/app.php';

// Boot application
$app = new \App\Core\Application($config);
$app->run();
