<?php
/**
 * Database Migration Runner
 *
 * Applies the numbered SQL files in database/migrations/ (e.g. 001_baseline.sql)
 * that have not yet been recorded in the schema_migrations table.
 *
 * Usage:
 *   php database/migrate.php            Apply pending migrations
 *   php database/migrate.php --status   List applied and pending migrations
 *
 * Connection settings come from environment variables, falling back to .env:
 *   DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS
 * Schema changes need CREATE/ALTER/INDEX privileges, which the production
 * application account intentionally lacks. Supply a maintenance account with:
 *   MIGRATE_DB_USER, MIGRATE_DB_PASS
 *
 * Existing databases created before this runner existed (from the former
 * database/schema.sql) are detected and adopted: the baseline is recorded as
 * applied without re-running it. No data is modified by adoption.
 *
 * Compatible with PHP 7.1+.
 */

// All timestamps are UTC (matches the application, see App\Core\Application)
date_default_timezone_set('UTC');

$migrationsDir = __DIR__ . '/migrations';
$baselineVersion = '001_baseline';
$baselineTables = ['users', 'projects', 'project_members', 'invitations', 'files', 'file_versions', 'audit_events', 'rate_limits'];

$statusOnly = in_array('--status', $argv, true);

// ------------------------------------------------------------
// Configuration
// ------------------------------------------------------------
$envFile = __DIR__ . '/../.env';
if (!file_exists($envFile)) {
    echo "Notice: .env not found, using .env.example values for anything not set in the environment.\n";
    $envFile = __DIR__ . '/../.env.example';
}

$fileEnv = [];
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (strpos(trim($line), '#') === 0 || strpos($line, '=') === false) {
            continue;
        }
        list($key, $val) = explode('=', $line, 2);
        $fileEnv[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
    }
}

$setting = function ($key, $default) use ($fileEnv) {
    $value = getenv($key);
    if ($value !== false && $value !== '') {
        return $value;
    }
    return (isset($fileEnv[$key]) && $fileEnv[$key] !== '') ? $fileEnv[$key] : $default;
};

$host = $setting('DB_HOST', '127.0.0.1');
$port = $setting('DB_PORT', '3306');
$dbName = $setting('DB_NAME', 'project_workspace');
$user = $setting('MIGRATE_DB_USER', $setting('DB_USER', 'root'));

$pass = getenv('MIGRATE_DB_PASS');
if ($pass === false) {
    $pass = getenv('DB_PASS');
}
if ($pass === false) {
    $pass = $fileEnv['MIGRATE_DB_PASS'] ?? ($fileEnv['DB_PASS'] ?? '');
}

if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbName)) {
    fwrite(STDERR, "Refusing to run: DB_NAME '{$dbName}' must contain only letters, digits and underscores.\n");
    exit(1);
}

// ------------------------------------------------------------
// Helpers
// ------------------------------------------------------------

/**
 * Split a migration file into individual statements.
 *
 * Migration files must not contain semicolons inside string literals,
 * stored routines, or triggers (none do; keep it that way).
 *
 * @param string $sql
 * @return string[]
 */
function splitSqlStatements($sql)
{
    $lines = preg_split('/\r\n|\r|\n/', $sql);
    $kept = [];
    foreach ($lines as $line) {
        if (strpos(ltrim($line), '--') === 0) {
            continue;
        }
        $kept[] = $line;
    }

    $statements = [];
    foreach (preg_split('/;\s*(?:\n|$)/', implode("\n", $kept)) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $statements[] = $statement;
        }
    }

    return $statements;
}

/**
 * @param PDO    $pdo
 * @param string $table
 * @return bool
 */
function tableExists(PDO $pdo, $table)
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * @param PDO    $pdo
 * @param string $table
 * @param string $column
 * @return bool
 */
function columnExists(PDO $pdo, $table, $column)
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * @param PDO    $pdo
 * @param string $table
 * @param string $index
 * @return bool
 */
function indexExists(PDO $pdo, $table, $index)
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $stmt->execute([$table, $index]);
    return (int)$stmt->fetchColumn() > 0;
}

// ------------------------------------------------------------
// Connect and select the database
// ------------------------------------------------------------
echo "Connecting to MySQL server at {$host}:{$port} as {$user}...\n";

try {
    $pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
    $exists->execute([$dbName]);
    if ((int)$exists->fetchColumn() === 0) {
        if ($statusOnly) {
            echo "Database [{$dbName}] does not exist yet. All migrations are pending.\n";
            exit(0);
        }
        echo "Creating database [{$dbName}]...\n";
        $pdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $pdo->exec("USE `{$dbName}`");
} catch (PDOException $e) {
    fwrite(STDERR, "Database connection error: " . $e->getMessage() . "\n");
    exit(1);
}

// ------------------------------------------------------------
// Migration bookkeeping
// ------------------------------------------------------------
try {
    if (!tableExists($pdo, 'schema_migrations')) {
        if ($statusOnly) {
            echo "No schema_migrations table yet.\n";
        } else {
            $pdo->exec('
                CREATE TABLE schema_migrations (
                    version VARCHAR(100) NOT NULL PRIMARY KEY,
                    applied_at DATETIME NOT NULL,
                    note VARCHAR(255) DEFAULT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ');
        }
    }

    $applied = [];
    if (tableExists($pdo, 'schema_migrations')) {
        foreach ($pdo->query('SELECT version, applied_at, note FROM schema_migrations ORDER BY version') as $row) {
            $applied[$row['version']] = $row;
        }
    }

    // Adopt a database created from the former database/schema.sql
    if (empty($applied) && tableExists($pdo, 'users')) {
        $missing = array_values(array_filter($baselineTables, function ($t) use ($pdo) {
            return !tableExists($pdo, $t);
        }));
        if (!empty($missing)) {
            fwrite(STDERR, "Refusing to continue: database [{$dbName}] contains some application tables but is missing: "
                . implode(', ', $missing) . ".\nInspect it manually; the runner will not guess.\n");
            exit(1);
        }

        $preRemediation = !columnExists($pdo, 'invitations', 'expires_at')
            || !columnExists($pdo, 'invitations', 'revoked_at')
            || !indexExists($pdo, 'file_versions', 'uk_file_version');
        if ($preRemediation) {
            fwrite(STDERR, "Database [{$dbName}] predates the audit remediation schema.\n"
                . "Back it up, apply database/migrations/legacy/pre_baseline_002_audit_remediation.sql manually,\n"
                . "then run this script again.\n");
            exit(1);
        }

        if ($statusOnly) {
            echo "Existing schema detected; '{$baselineVersion}' will be adopted (recorded without re-running) on the next run.\n";
            $applied[$baselineVersion] = ['applied_at' => '(adoptable)', 'note' => 'existing schema'];
        } else {
            $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at, note) VALUES (?, ?, ?)');
            $stmt->execute([$baselineVersion, date('Y-m-d H:i:s'), 'adopted existing schema']);
            $applied[$baselineVersion] = ['applied_at' => date('Y-m-d H:i:s'), 'note' => 'adopted existing schema'];
            echo "Existing schema detected: recorded '{$baselineVersion}' as applied (no changes made).\n";
        }
    }
} catch (PDOException $e) {
    fwrite(STDERR, "Migration bookkeeping error: " . $e->getMessage() . "\n");
    exit(1);
}

// ------------------------------------------------------------
// Discover migration files
// ------------------------------------------------------------
$files = glob($migrationsDir . '/[0-9][0-9][0-9]_*.sql') ?: [];
sort($files, SORT_STRING);

$pending = [];
foreach ($files as $file) {
    $version = basename($file, '.sql');
    if (!isset($applied[$version])) {
        $pending[$version] = $file;
    }
}

if ($statusOnly) {
    echo "\nMigrations for [{$dbName}]:\n";
    foreach ($files as $file) {
        $version = basename($file, '.sql');
        if (isset($applied[$version])) {
            $note = !empty($applied[$version]['note']) ? ' (' . $applied[$version]['note'] . ')' : '';
            echo "  [applied {$applied[$version]['applied_at']}] {$version}{$note}\n";
        } else {
            echo "  [pending]                       {$version}\n";
        }
    }
    foreach (array_diff(array_keys($applied), array_map(function ($f) { return basename($f, '.sql'); }, $files)) as $unknown) {
        echo "  [applied, file missing]          {$unknown}\n";
    }
    exit(0);
}

if (empty($pending)) {
    echo "Database [{$dbName}] is up to date.\n";
    exit(0);
}

// ------------------------------------------------------------
// Apply pending migrations in order
// ------------------------------------------------------------
foreach ($pending as $version => $file) {
    echo "Applying {$version}...\n";
    $statements = splitSqlStatements(file_get_contents($file));

    foreach ($statements as $index => $statement) {
        try {
            $pdo->exec($statement);
        } catch (PDOException $e) {
            $num = $index + 1;
            $total = count($statements);
            fwrite(STDERR, "\nFAILED: {$version}, statement {$num} of {$total}:\n  " . $e->getMessage() . "\n");
            if ($index > 0) {
                fwrite(STDERR, "Note: MySQL DDL is not transactional; statements 1-" . $index
                    . " of this file already ran (temporary tables vanish on disconnect). Inspect the schema before retrying.\n");
            }
            if (isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062) {
                fwrite(STDERR, "Existing data violates a new unique key. See the comments at the top of {$version}.sql.\n");
            }
            exit(1);
        }
    }

    $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
    $stmt->execute([$version, date('Y-m-d H:i:s')]);
    echo "  done ({$version}, " . count($statements) . " statement(s)).\n";
}

echo "Database [{$dbName}] migrated successfully.\n";
exit(0);
