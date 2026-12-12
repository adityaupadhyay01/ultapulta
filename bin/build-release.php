<?php
/**
 * Build a distributable release ZIP from the working tree.
 *
 * Usage: php bin/build-release.php [output.zip]
 *        (default: build/project-workspace-<YYYYmmdd-His>.zip)
 *
 * Uses an explicit allowlist of paths, so local secrets and data can never be
 * swept in by accident. The build FAILS if any of these would be included:
 *   - .env or .env.* files (other than the *.example templates)
 *   - uploaded payloads under storage/files/ (other than .gitkeep/.htaccess)
 *   - application logs, phpunit caches, database dumps
 *
 * vendor/ and tests/ are not shipped: run `composer install --no-dev` on the server.
 *
 * Requires ext-zip. Compatible with PHP 7.1+.
 */

$root = dirname(__DIR__);

$includeDirs = ['app', 'bin', 'config', 'database', 'deploy', 'docs', 'public', 'templates'];
$includeFiles = [
    '.env.example', '.htaccess', 'composer.json', 'composer.lock',
    'README.md', 'CHANGELOG.md', 'LICENSE',
    'storage/.htaccess', 'storage/files/.gitkeep', 'storage/files/.htaccess',
];

/**
 * Whether a relative path must never be shipped.
 *
 * @param string $relative Forward-slash relative path
 * @return string|null Reason, or null if allowed
 */
function forbiddenReason($relative)
{
    $base = basename($relative);

    if (($base === '.env' || strpos($base, '.env.') === 0) && substr($base, -8) !== '.example') {
        return 'environment file';
    }
    if (preg_match('#^storage/files/#', $relative) && !in_array($base, ['.gitkeep', '.htaccess'], true)) {
        return 'uploaded file payload';
    }
    if (preg_match('#^storage/logs/#', $relative) || preg_match('/\.log$/', $base)) {
        return 'log file';
    }
    if (preg_match('/\.(sql\.gz|dump)$/', $base) || $base === '.phpunit.result.cache') {
        return 'dump or cache';
    }
    return null;
}

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "ext-zip is required (php -d extension=zip bin/build-release.php)\n");
    exit(1);
}

$output = $argv[1] ?? ($root . '/build/project-workspace-' . gmdate('Ymd-His') . '.zip');
if (!is_dir(dirname($output)) && !mkdir(dirname($output), 0755, true)) {
    fwrite(STDERR, "Cannot create output directory for {$output}\n");
    exit(1);
}

// Collect files
$files = [];
foreach ($includeDirs as $dir) {
    $absDir = $root . '/' . $dir;
    if (!is_dir($absDir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $item) {
        if ($item->isFile()) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
            $files[] = $relative;
        }
    }
}
foreach ($includeFiles as $file) {
    if (is_file($root . '/' . $file)) {
        $files[] = $file;
    }
}
sort($files);

// Refuse to build if anything forbidden slipped into the allowlist
$problems = [];
foreach ($files as $relative) {
    $reason = forbiddenReason($relative);
    if ($reason !== null) {
        $problems[] = "  {$relative} ({$reason})";
    }
}
if (!empty($problems)) {
    fwrite(STDERR, "Refusing to build: these files must not be distributed:\n" . implode("\n", $problems) . "\n");
    exit(1);
}

$zip = new ZipArchive();
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot open {$output} for writing\n");
    exit(1);
}
foreach ($files as $relative) {
    $zip->addFile($root . '/' . $relative, 'project-workspace/' . $relative);
}
$zip->addEmptyDir('project-workspace/storage/logs');
$zip->close();

// Verify the written archive, not just the plan
$check = new ZipArchive();
$check->open($output);
for ($i = 0; $i < $check->numFiles; $i++) {
    $name = substr($check->getNameIndex($i), strlen('project-workspace/'));
    if ($name !== '' && substr($name, -1) !== '/' && forbiddenReason($name) !== null) {
        $check->close();
        @unlink($output);
        fwrite(STDERR, "Verification failed: {$name} found in archive; archive deleted.\n");
        exit(1);
    }
}
$count = $check->numFiles;
$check->close();

echo "Built {$output} ({$count} entries, " . round(filesize($output) / 1024) . " KB). No .env, payloads or logs included.\n";
exit(0);
