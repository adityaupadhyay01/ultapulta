<?php
/**
 * CLI: verify that the database and the payload storage agree.
 *
 * Read-only by default. Reports:
 *   - missing      a version (or a pending conflict upload) whose payload file does not exist
 *   - outside      a payload path that is not inside STORAGE_PATH (e.g. restored to another path)
 *   - size         payload size differs from the recorded size
 *   - hash         payload SHA-256 differs from the recorded hash (skipped with --quick)
 *   - orphan       a file in storage that no version or pending conflict refers to
 *
 * Usage:
 *   php bin/verify-storage.php                 full check (hashes every payload)
 *   php bin/verify-storage.php --quick         sizes only, no hashing
 *   php bin/verify-storage.php --delete-orphans [--min-age=3600]
 *        also delete orphan files older than min-age seconds (default 3600, so
 *        uploads still in progress are never touched). Nothing else is ever changed.
 *   php bin/verify-storage.php --json          machine-readable report
 *
 * Exit code: 0 = consistent, 1 = problems found, 2 = could not run.
 */

date_default_timezone_set('UTC');

$opts = getopt('', ['quick', 'delete-orphans', 'min-age:', 'json', 'help']);
if (isset($opts['help'])) {
    $doc = file_get_contents(__FILE__);
    preg_match('#/\*\*(.*?)\*/#s', $doc, $m);
    echo preg_replace('/^ ?\* ?/m', '', trim($m[1])), "\n";
    exit(0);
}
$quick = isset($opts['quick']);
$deleteOrphans = isset($opts['delete-orphans']);
$minAge = isset($opts['min-age']) ? max(0, (int)$opts['min-age']) : 3600;
$asJson = isset($opts['json']);

// Settings: environment first, then .env (same rules as bin/purge-deleted.php)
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
$setting = function ($key, $default) use ($env) {
    $v = getenv($key);
    if ($v !== false && $v !== '') {
        return $v;
    }
    return (isset($env[$key]) && $env[$key] !== '') ? $env[$key] : $default;
};

$storageRoot = realpath($setting('STORAGE_PATH', dirname(__DIR__) . '/storage/files'));
if ($storageRoot === false) {
    fwrite(STDERR, "Storage directory not found: " . $setting('STORAGE_PATH', '(default)') . "\n");
    exit(2);
}
$storageRoot = rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

try {
    $pdo = new PDO(
        'mysql:host=' . $setting('DB_HOST', '127.0.0.1') . ';port=' . $setting('DB_PORT', '3306')
            . ';dbname=' . $setting('DB_NAME', 'project_workspace') . ';charset=utf8mb4',
        $setting('DB_USER', 'root'),
        getenv('DB_PASS') !== false ? getenv('DB_PASS') : ($env['DB_PASS'] ?? ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (\Throwable $e) {
    fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
    exit(2);
}

$problems = [];
$referenced = [];
$checked = 0;

$check = function ($kind, $id, $path, $size, $hash) use (&$problems, &$referenced, &$checked, $storageRoot, $quick) {
    $checked++;
    $real = realpath($path);
    if ($real === false || !is_file($real)) {
        $problems[] = ['type' => 'missing', 'ref' => "$kind #$id", 'path' => $path];
        return;
    }
    $referenced[strtolower($real)] = true;
    if (strpos($real, $storageRoot) !== 0) {
        $problems[] = ['type' => 'outside', 'ref' => "$kind #$id", 'path' => $path];
        return;
    }
    $actualSize = filesize($real);
    if ($actualSize !== (int)$size) {
        $problems[] = ['type' => 'size', 'ref' => "$kind #$id", 'path' => $path,
            'detail' => "recorded $size, found $actualSize"];
        return;
    }
    if (!$quick && $hash !== '' && !hash_equals(strtolower($hash), hash_file('sha256', $real))) {
        $problems[] = ['type' => 'hash', 'ref' => "$kind #$id", 'path' => $path];
    }
};

$rows = $pdo->query('SELECT id, storage_path, file_size, sha256_hash FROM file_versions');
foreach ($rows as $r) {
    $check('version', $r['id'], $r['storage_path'], $r['file_size'], (string)$r['sha256_hash']);
}

$hasConflicts = (bool)$pdo->query("SHOW TABLES LIKE 'file_conflicts'")->fetchColumn();
if ($hasConflicts) {
    $rows = $pdo->query('SELECT id, storage_path, file_size, sha256_hash FROM file_conflicts WHERE resolved_at IS NULL');
    foreach ($rows as $r) {
        $check('conflict', $r['id'], $r['storage_path'], $r['file_size'], (string)$r['sha256_hash']);
    }
}

// Orphans: files in storage nobody refers to
$deleted = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storageRoot, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $item) {
    if (!$item->isFile()) {
        continue;
    }
    $real = $item->getRealPath();
    if (isset($referenced[strtolower($real)]) || basename($real)[0] === '.') {
        continue;
    }
    $age = time() - $item->getMTime();
    $entry = ['type' => 'orphan', 'ref' => '-', 'path' => $real, 'detail' => 'age ' . $age . 's'];
    if ($deleteOrphans && $age >= $minAge) {
        if (@unlink($real)) {
            $deleted++;
            $entry['detail'] .= ', deleted';
        }
    }
    $problems[] = $entry;
}

$counts = [];
foreach ($problems as $p) {
    $counts[$p['type']] = ($counts[$p['type']] ?? 0) + 1;
}
$orphansLeft = ($counts['orphan'] ?? 0) - $deleted;
$serious = count($problems) - ($counts['orphan'] ?? 0);
$ok = $serious === 0 && $orphansLeft === 0;

if ($asJson) {
    echo json_encode(['ok' => $ok, 'checked' => $checked, 'counts' => $counts, 'orphans_deleted' => $deleted,
        'problems' => $problems], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
} else {
    echo "Checked $checked payload reference(s) against $storageRoot" . ($quick ? " (sizes only)" : "") . "\n";
    foreach ($problems as $p) {
        echo str_pad($p['type'], 8) . ' ' . str_pad($p['ref'], 16) . ' ' . $p['path']
            . (isset($p['detail']) ? '  (' . $p['detail'] . ')' : '') . "\n";
    }
    echo $ok ? "OK: database and storage agree.\n"
        : "Problems: " . json_encode($counts) . ($deleted ? ", orphans deleted: $deleted" : '') . "\n";
}
exit($ok ? 0 : 1);
