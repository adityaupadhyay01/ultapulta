<?php
/**
 * CLI Maintenance Task: Purge projects deleted beyond retention policy threshold.
 *
 * Usage: php bin/purge-deleted.php
 */

// All timestamps are UTC (matches the application, see App\Core\Application)
date_default_timezone_set('UTC');

require_once __DIR__ . '/../app/Helpers/functions.php';

$envFile = __DIR__ . '/../.env';
if (!file_exists($envFile)) {
    $envFile = __DIR__ . '/../.env.example';
}

$lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$env = [];
foreach ($lines as $line) {
    if (strpos(trim($line), '#') === 0 || strpos($line, '=') === false) continue;
    list($key, $val) = explode('=', $line, 2);
    $env[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
}

$host = (getenv('DB_HOST') !== false && getenv('DB_HOST') !== '') ? getenv('DB_HOST') : ($env['DB_HOST'] ?? '127.0.0.1');
$port = (getenv('DB_PORT') !== false && getenv('DB_PORT') !== '') ? getenv('DB_PORT') : ($env['DB_PORT'] ?? '3306');
$dbName = (getenv('DB_NAME') !== false && getenv('DB_NAME') !== '') ? getenv('DB_NAME') : ($env['DB_NAME'] ?? 'project_workspace');
$user = (getenv('DB_USER') !== false && getenv('DB_USER') !== '') ? getenv('DB_USER') : ($env['DB_USER'] ?? 'root');
$pass = (getenv('DB_PASS') !== false) ? getenv('DB_PASS') : ($env['DB_PASS'] ?? '');
$retentionDays = max(1, (int)((getenv('DELETED_RETENTION_DAYS') !== false && getenv('DELETED_RETENTION_DAYS') !== '') ? getenv('DELETED_RETENTION_DAYS') : ($env['DELETED_RETENTION_DAYS'] ?? 30)));
$storagePath = (getenv('STORAGE_PATH') !== false && getenv('STORAGE_PATH') !== '') ? getenv('STORAGE_PATH') : (($env['STORAGE_PATH'] ?? '') ?: dirname(__DIR__) . '/storage/files');
// 0 = never purge Trash automatically (default); items then leave Trash only via "Delete permanently"
$trashRetentionDays = max(0, (int)((getenv('TRASH_RETENTION_DAYS') !== false && getenv('TRASH_RETENTION_DAYS') !== '') ? getenv('TRASH_RETENTION_DAYS') : ($env['TRASH_RETENTION_DAYS'] ?? 0)));

/**
 * Recursively delete a directory and all its contents safely.
 *
 * @param string $dir
 * @return void
 */
function purgeDirectoryRecursively($dir)
{
    if (!is_dir($dir)) {
        return;
    }

    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getRealPath());
        } else {
            @unlink($item->getRealPath());
        }
    }

    @rmdir($dir);
}

echo "[" . date('Y-m-d H:i:s') . "] Starting purge of soft-deleted projects older than {$retentionDays} days...\n";

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");

    $thresholdDate = date('Y-m-d H:i:s', strtotime("-{$retentionDays} days"));

    $stmt = $pdo->prepare('SELECT id, name FROM projects WHERE deleted_at IS NOT NULL AND deleted_at < :threshold');
    $stmt->execute([':threshold' => $thresholdDate]);
    $projectsToPurge = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($projectsToPurge)) {
        echo "No projects require purging.\n";
    }

    $realStorageBase = realpath($storagePath);

    foreach ($projectsToPurge as $project) {
        $projectId = (int)$project['id'];
        echo "Purging Project ID: {$projectId}...\n";

        $pdo->beginTransaction();
        try {
            // Collect any version paths that might reside outside default project subfolder
            $verStmt = $pdo->prepare('
                SELECT fv.storage_path
                FROM file_versions fv
                INNER JOIN files f ON f.id = fv.file_id
                WHERE f.project_id = :project_id
            ');
            $verStmt->execute([':project_id' => $projectId]);
            $versionPaths = $verStmt->fetchAll(PDO::FETCH_COLUMN);

            // Delete from database (cascades to files, versions, project_members, invitations)
            $deleteStmt = $pdo->prepare('DELETE FROM projects WHERE id = :id AND deleted_at IS NOT NULL');
            $deleteStmt->execute([':id' => $projectId]);

            $pdo->commit();

            // Clean up disk payloads only after DB commit succeeds
            if ($realStorageBase !== false) {
                $basePrefix = rtrim($realStorageBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

                foreach ($versionPaths as $vPath) {
                    $realFile = realpath($vPath);
                    if ($realFile !== false && strpos($realFile, $basePrefix) === 0 && is_file($realFile)) {
                        @unlink($realFile);
                    }
                }

                $projectDir = realpath($storagePath . DIRECTORY_SEPARATOR . $projectId);
                if ($projectDir !== false && strpos($projectDir, $basePrefix) === 0) {
                    purgeDirectoryRecursively($projectDir);
                }
            }

            echo "Successfully purged Project ID: {$projectId}.\n";
        } catch (\Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo "Error purging Project ID {$projectId}: " . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
    }

    // ------------------------------------------------------------
    // Optional: purge old Trash items in live projects
    // ------------------------------------------------------------
    if ($trashRetentionDays > 0) {
        $trashThreshold = date('Y-m-d H:i:s', strtotime("-{$trashRetentionDays} days"));
        echo "Purging Trash items deleted before {$trashThreshold} (TRASH_RETENTION_DAYS={$trashRetentionDays})...\n";

        // Rows deleted in one action share deleted_root_id; legacy rows have none
        $roots = $pdo->prepare('
            SELECT f.id, f.project_id, f.filename, f.deleted_root_id
            FROM files f
            INNER JOIN projects p ON p.id = f.project_id AND p.deleted_at IS NULL
            WHERE f.deleted_at IS NOT NULL AND f.deleted_at < :threshold
              AND (f.deleted_root_id = f.id OR f.deleted_root_id IS NULL)
        ');
        $roots->execute([':threshold' => $trashThreshold]);
        $realBase = realpath($storagePath);

        foreach ($roots->fetchAll(PDO::FETCH_ASSOC) as $root) {
            $pdo->beginTransaction();
            try {
                if ($root['deleted_root_id'] !== null) {
                    $idStmt = $pdo->prepare('SELECT id FROM files WHERE project_id = ? AND deleted_root_id = ? AND deleted_at IS NOT NULL');
                    $idStmt->execute([(int)$root['project_id'], (int)$root['id']]);
                    $ids = array_map('intval', $idStmt->fetchAll(PDO::FETCH_COLUMN));
                } else {
                    $ids = [(int)$root['id']];
                }
                if (empty($ids)) {
                    $pdo->rollBack();
                    continue;
                }
                $in = implode(',', array_fill(0, count($ids), '?'));

                $pathStmt = $pdo->prepare("SELECT storage_path FROM file_versions WHERE file_id IN ({$in})
                                           UNION ALL
                                           SELECT storage_path FROM file_conflicts WHERE resolved_at IS NULL AND file_id IN ({$in})");
                $pathStmt->execute(array_merge($ids, $ids));
                $paths = $pathStmt->fetchAll(PDO::FETCH_COLUMN);

                $pdo->prepare("UPDATE files SET current_version_id = NULL WHERE id IN ({$in})")->execute($ids);
                $pdo->prepare("DELETE FROM files WHERE id IN ({$in})")->execute($ids);
                $pdo->commit();

                // Disk cleanup only after the commit
                if ($realBase !== false) {
                    $prefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                    foreach ($paths as $path) {
                        $real = realpath($path);
                        if ($real !== false && strpos($real, $prefix) === 0 && is_file($real)) {
                            @unlink($real);
                        }
                    }
                }
                echo "  Purged Trash item {$root['id']} ({$root['filename']}): " . count($ids) . " row(s), " . count($paths) . " version(s).\n";
            } catch (\Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                echo "  Error purging Trash item {$root['id']}: " . $e->getMessage() . "\n";
            }
        }
    }

    echo "[" . date('Y-m-d H:i:s') . "] Purge routine completed.\n";
} catch (PDOException $e) {
    echo "Database connection error during purge: " . $e->getMessage() . "\n";
    exit(1);
}
