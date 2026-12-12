<?php
/**
 * CLI: switch maintenance mode on or off.
 *
 * While it is on, every request (pages, AJAX and /health) gets HTTP 503 with
 * Retry-After: 300. Use it around upgrades: on -> back up -> deploy -> migrate -> off.
 *
 * Usage: php bin/maintenance.php on|off|status
 * The switch is the file MAINTENANCE_FILE (default storage/maintenance.flag).
 */

$env = [];
$envFile = __DIR__ . '/../.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (strpos(trim($line), '#') === 0 || strpos($line, '=') === false) {
            continue;
        }
        list($key, $val) = explode('=', $line, 2);
        $env[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
    }
}
$flag = getenv('MAINTENANCE_FILE') ?: (($env['MAINTENANCE_FILE'] ?? '') ?: dirname(__DIR__) . '/storage/maintenance.flag');

$command = $argv[1] ?? 'status';
switch ($command) {
    case 'on':
        if (@file_put_contents($flag, gmdate('c') . "\n") === false) {
            fwrite(STDERR, "Could not write $flag\n");
            exit(1);
        }
        echo "Maintenance mode ON ($flag)\n";
        break;
    case 'off':
        if (is_file($flag) && !@unlink($flag)) {
            fwrite(STDERR, "Could not remove $flag\n");
            exit(1);
        }
        echo "Maintenance mode OFF\n";
        break;
    case 'status':
        echo is_file($flag) ? "ON since " . trim((string)file_get_contents($flag)) . "\n" : "OFF\n";
        break;
    default:
        fwrite(STDERR, "Usage: php bin/maintenance.php on|off|status\n");
        exit(2);
}
