<?php
/**
 * Standalone Unit & Integration Test Runner
 *
 * Executes unit tests and full database-backed integration tests using
 * an isolated in-memory SQLite PDO schema and temporary storage directory.
 *
 * Usage: php tests/run_tests.php
 */

// All timestamps are UTC (matches the application, see App\Core\Application)
date_default_timezone_set('UTC');

require_once __DIR__ . '/../app/Core/Autoload.php';
require_once __DIR__ . '/TestDatabase.php';

use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Database;
use App\Core\Router;
use App\Core\Session;
use App\Controllers\FileController;
use App\Middleware\RateLimiter;
use App\Models\AuditEvent;
use App\Models\File;
use App\Models\FileVersion;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use Tests\TestDatabase;

echo "====================================================\n";
echo " ULTAPULTA — Unit & Integration Test Suite\n";
echo "====================================================\n\n";

$passed = 0;
$failed = 0;
$skipped = 0;

function it($description, callable $fn) {
    global $passed, $failed;
    try {
        $fn();
        echo "  [PASS] {$description}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  [FAIL] {$description}\n";
        echo "         Error: " . $e->getMessage() . "\n";
        $failed++;
    }
}

function skipTest($description, $reason) {
    global $skipped;
    echo "  [SKIP] {$description} ({$reason})\n";
    $skipped++;
}

function assertSameValue($expected, $actual, $label = '') {
    if ($expected !== $actual) {
        $prefix = $label !== '' ? $label . ': ' : '';
        throw new \AssertionError($prefix . "Expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

function assertTrueValue($actual, $label = 'Expected true') {
    if ($actual !== true) {
        throw new \AssertionError($label . ", got " . var_export($actual, true));
    }
}

function assertFalseValue($actual, $label = 'Expected false') {
    if ($actual !== false) {
        throw new \AssertionError($label . ", got " . var_export($actual, true));
    }
}

function assertThrows(\Throwable $e = null) {}

function expectThrows(callable $fn, $expectedClass = \Throwable::class) {
    try {
        $fn();
    } catch (\Throwable $e) {
        if ($e instanceof $expectedClass) {
            return $e;
        }
        throw new \AssertionError("Expected exception {$expectedClass}, got " . get_class($e));
    }
    throw new \AssertionError("Expected exception {$expectedClass} was not thrown");
}

// ============================================================
// UNIT TESTS
// ============================================================
echo "1. Unit Tests (Sanitization, Security Helpers, CSRF, Session, Router):\n";

it('sanitizes filenames to prevent path traversal including nested ....', function() {
    $clean = sanitizeFilename('../../etc/passwd');
    assertTrueValue(strpos($clean, '..') === false);
    assertTrueValue(strpos($clean, '/') === false);
    assertTrueValue(strpos($clean, '\\') === false);

    $nested = sanitizeFilename('....//....//secret.txt');
    assertSameValue('secret.txt', $nested);
});

it('removes illegal characters from filenames', function() {
    $clean = sanitizeFilename('test*file?name:<test>.png');
    assertTrueValue(strpos($clean, '*') === false);
    assertTrueValue(strpos($clean, '?') === false);
    assertTrueValue(strpos($clean, '<') === false);
    assertTrueValue(strpos($clean, '>') === false);
});

it('blocks open redirects via safeRedirectPath()', function() {
    assertSameValue('/projects/5/files', safeRedirectPath('/projects/5/files'));
    assertSameValue('/projects', safeRedirectPath('//evil.com/phish'));
    assertSameValue('/projects', safeRedirectPath('https://evil.com'));
    assertSameValue('/projects', safeRedirectPath("/\\evil.com"));
    assertSameValue('/projects', safeRedirectPath(''));
    assertSameValue('/projects', safeRedirectPath(null));
});

it('ignores untrusted X-Forwarded-For headers in getClientIp()', function() {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
    $GLOBALS['app_config']['rate_limit']['trusted_proxies'] = [];
    assertSameValue('198.51.100.10', getClientIp());
});

it('formats file sizes accurately', function() {
    assertSameValue('0 B', formatFileSize(0));
    assertSameValue('1 KB', formatFileSize(1024));
    assertSameValue('1 MB', formatFileSize(1048576));
});

it('identifies previewable text and image extensions and escapes XSS', function() {
    assertTrueValue(isTextPreviewable('php'));
    assertTrueValue(isTextPreviewable('md'));
    assertFalseValue(isTextPreviewable('exe'));
    assertTrueValue(isImagePreviewable('png'));
    assertFalseValue(isImagePreviewable('pdf'));
    assertSameValue('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', e('<script>alert("xss")</script>'));
});

it('detects HTTPS properly in Session::isHttps() and enforces idle timeout', function() {
    unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    assertFalseValue(Session::isHttps());

    $_SERVER['HTTPS'] = 'on';
    assertTrueValue(Session::isHttps());
    unset($_SERVER['HTTPS']);

    // X-Forwarded-Proto counts only when sent by a trusted proxy
    $savedConfig = $GLOBALS['app_config'] ?? null;
    $savedRemote = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $GLOBALS['app_config']['rate_limit']['trusted_proxies'] = [];
    assertFalseValue(Session::isHttps(), 'Header from a client without trusted proxies must be ignored');
    $GLOBALS['app_config']['rate_limit']['trusted_proxies'] = ['10.0.0.5'];
    assertFalseValue(Session::isHttps(), 'Header from an untrusted address must be ignored');
    $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
    assertTrueValue(Session::isHttps(), 'Header from a trusted proxy is believed');
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    $GLOBALS['app_config'] = $savedConfig;
    if ($savedRemote === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $savedRemote; }

    Session::start(3600, false, 'Lax');
    Session::set('user_id', 99);
    // Simulate expired idle timestamp
    $_SESSION['_last_activity'] = time() - 4000;
    // Reset static started flag via reflection to test start() expiration enforcement
    $prop = new \ReflectionProperty(Session::class, 'started');
    $prop->setAccessible(true);
    $prop->setValue(null, false);

    Session::start(3600, false, 'Lax');
    assertFalseValue(Session::has('user_id'), 'Expired session should be wiped');
});

it('generates and validates 64-character CSRF tokens', function() {
    Session::start();
    $token = CSRF::token();
    assertSameValue(64, strlen($token));
    assertTrueValue(CSRF::validate($token));
    assertFalseValue(CSRF::validate('invalid_token'));
    assertFalseValue(CSRF::validate(''));
});

it('matches route patterns and extracts parameters', function() {
    $router = new Router();
    $router->get('/projects/{id}/files/{fileId}', 'FileController@preview');
    $prop = new \ReflectionProperty($router, 'routes');
    $prop->setAccessible(true);
    $routes = $prop->getValue($router);
    assertSameValue(1, count($routes));
    assertSameValue('/projects/{id}/files/{fileId}', $routes[0]['pattern']);
});

// ============================================================
// INTEGRATION TESTS (PDO + Temp Storage)
// ============================================================
echo "\n2. Integration Tests (Auth, RBAC, Invitations, Files, Versioning, Recovery):\n";

it('Authentication: registration, email normalization, login, rate limiting, and logout', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    $userId = User::create('Alice Dev', 'Alice@Example.com', 'secretpass123');
    assertTrueValue($userId > 0);
    assertTrueValue(User::emailExists('alice@example.com'));

    // Duplicate email rejected by DB unique constraint
    expectThrows(function() {
        User::create('Alice Two', 'alice@example.com', 'anotherpass123');
    });

    // Wrong password fails
    assertFalseValue(Auth::attempt('alice@example.com', 'wrongpass'));
    assertFalseValue(Auth::check());

    // Correct password succeeds
    assertTrueValue(Auth::attempt('alice@example.com', 'secretpass123'));
    assertTrueValue(Auth::check());
    assertSameValue($userId, (int)Auth::id());

    // Rate limiting blocks after max attempts
    for ($i = 0; $i < 5; $i++) {
        RateLimiter::hit('login');
    }
    assertFalseValue(RateLimiter::check('login', 5, 900));
    RateLimiter::clear('login');
    assertTrueValue(RateLimiter::check('login', 5, 900));

    Auth::logout();
    assertFalseValue(Auth::check());
    TestDatabase::cleanupStorage();
});

it('Project ownership & Owner/Editor/Viewer RBAC enforcement', function() {
    TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $editorId = User::create('Editor', 'editor@example.com', 'password123');
    $viewerId = User::create('Viewer', 'viewer@example.com', 'password123');
    $outsiderId = User::create('Outsider', 'outsider@example.com', 'password123');

    $projectId = Project::create('Alpha Workspace', 'Private team project', $ownerId);
    ProjectMember::add($projectId, $editorId, 'editor');
    ProjectMember::add($projectId, $viewerId, 'viewer');

    assertSameValue('owner', Project::getMemberRole($projectId, $ownerId));
    assertTrueValue(Project::isOwner($projectId, $ownerId));
    assertSameValue('editor', Project::getMemberRole($projectId, $editorId));
    assertFalseValue(Project::isOwner($projectId, $editorId));
    assertSameValue('viewer', Project::getMemberRole($projectId, $viewerId));
    assertSameValue(null, Project::getMemberRole($projectId, $outsiderId));

    // Outsider sees 0 projects; collaborators see 1
    assertSameValue(0, count(Project::findForUser($outsiderId)));
    assertSameValue(1, count(Project::findForUser($viewerId)));
    assertSameValue(3, (int)Project::findForUser($ownerId)[0]['member_count']);

    // Role priority order in ProjectMember::findByProject()
    $members = ProjectMember::findByProject($projectId);
    assertSameValue('owner', $members[0]['role']);
    assertSameValue('editor', $members[1]['role']);
    assertSameValue('viewer', $members[2]['role']);

    TestDatabase::cleanupStorage();
});

it('Collaborator invitations: hashed tokens, expiration, revocation, single-use, email-bound, and removal', function() {
    $pdo = TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $bobId = User::create('Bob', 'bob@example.com', 'password123');
    $eveId = User::create('Eve', 'eve@example.com', 'password123');
    $projectId = Project::create('Team App', 'Desc', $ownerId);

    // 1. Token stored hashed, not plaintext
    $rawToken = Invitation::create($projectId, 'bob@example.com', 'editor', $ownerId, 24);
    $row = $pdo->query("SELECT * FROM invitations WHERE email = 'bob@example.com'")->fetch();
    assertTrueValue($row['token'] !== $rawToken, 'Raw token must NOT be stored in DB');
    assertSameValue(hash('sha256', $rawToken), $row['token']);

    // 2. Email-bound check blocks Eve from accepting Bob's invite
    expectThrows(function() use ($rawToken, $eveId) {
        Invitation::accept($rawToken, $eveId, 'eve@example.com');
    }, \RuntimeException::class);

    // 3. Bob accepts once -> becomes editor; second acceptance fails (single-use)
    Invitation::accept($rawToken, $bobId, 'bob@example.com');
    assertSameValue('editor', Project::getMemberRole($projectId, $bobId));

    expectThrows(function() use ($rawToken, $bobId) {
        Invitation::accept($rawToken, $bobId, 'bob@example.com');
    }, \RuntimeException::class);

    // 4. Revocation blocks acceptance
    $revokeToken = Invitation::create($projectId, 'eve@example.com', 'viewer', $ownerId, 24);
    $invRow = $pdo->query("SELECT id FROM invitations WHERE email = 'eve@example.com'")->fetch();
    assertTrueValue(Invitation::revoke((int)$invRow['id'], $projectId));
    expectThrows(function() use ($revokeToken, $eveId) {
        Invitation::accept($revokeToken, $eveId, 'eve@example.com');
    }, \RuntimeException::class);

    // 5. Expired invitation blocks acceptance
    $expToken = Invitation::create($projectId, 'eve@example.com', 'viewer', $ownerId, 1);
    $pdo->prepare("UPDATE invitations SET expires_at = ? WHERE token = ?")
        ->execute([date('Y-m-d H:i:s', time() - 60), hash('sha256', $expToken)]);
    expectThrows(function() use ($expToken, $eveId) {
        Invitation::accept($expToken, $eveId, 'eve@example.com');
    }, \RuntimeException::class);

    // 6. Role update and collaborator removal
    $bobMembership = ProjectMember::findByProjectAndUser($projectId, $bobId);
    ProjectMember::updateRole($bobMembership['id'], 'viewer');
    assertSameValue('viewer', Project::getMemberRole($projectId, $bobId));
    ProjectMember::remove($bobMembership['id']);
    assertSameValue(null, Project::getMemberRole($projectId, $bobId));

    TestDatabase::cleanupStorage();
});

it('File upload/storage, immutable history, SHA-256 verification, and restoreVersion() argument order', function() {
    TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $projectId = Project::create('Code Repo', '', $ownerId);

    $projDir = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . $projectId;
    mkdir($projDir, 0750, true);

    // Version 1
    $v1Path = $projDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
    file_put_contents($v1Path, "hello v1\n");
    $v1Hash = hash_file('sha256', $v1Path);
    $fileId = File::createFile($projectId, 'src', 'app.txt', $ownerId);
    $v1Id = FileVersion::create($fileId, 1, $v1Path, 'app.txt', 'text/plain', filesize($v1Path), $v1Hash, $ownerId);
    File::updateCurrentVersion($fileId, $v1Id);

    // Version 2
    $v2Path = $projDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
    file_put_contents($v2Path, "hello v2 updated\n");
    $v2Hash = hash_file('sha256', $v2Path);
    $v2Id = FileVersion::create($fileId, 2, $v2Path, 'app.txt', 'text/plain', filesize($v2Path), $v2Hash, $ownerId);
    File::updateCurrentVersion($fileId, $v2Id);

    // Simulate restore of v1 -> creates v3 pointing to copy of v1
    $v1Record = FileVersion::findForFile($v1Id, $fileId);
    $v3Path = $projDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
    copy($v1Record['storage_path'], $v3Path);
    $v3Hash = hash_file('sha256', $v3Path);
    $v3Id = FileVersion::create(
        $fileId,
        FileVersion::getLatestVersionNumber($fileId) + 1,
        $v3Path,
        $v1Record['original_filename'],
        $v1Record['mime_type'],
        filesize($v3Path),
        $v3Hash,
        $ownerId
    );
    File::updateCurrentVersion($fileId, $v3Id);

    $versions = FileVersion::getForFile($fileId);
    assertSameValue(3, count($versions));
    assertSameValue(3, (int)$versions[0]['version_number']);
    assertSameValue($v1Hash, $versions[0]['sha256_hash']);
    assertSameValue('text/plain', $versions[0]['mime_type']);
    assertSameValue((int)filesize($v1Path), (int)$versions[0]['file_size']);
    assertSameValue("hello v1\n", file_get_contents($versions[0]['storage_path']));

    // Verify storage usage calculations
    $usage = Project::getStorageUsage($projectId);
    assertSameValue(1, $usage['file_count']);
    assertSameValue(3, $usage['version_count']);
    assertSameValue((int)filesize($v3Path), $usage['active_bytes']);
    assertSameValue((int)(filesize($v1Path) + filesize($v2Path) + filesize($v3Path)), $usage['total_version_bytes']);

    TestDatabase::cleanupStorage();
});

it('Concurrent replacement optimistic concurrency check inside transaction', function() {
    TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $projectId = Project::create('Concurrency Test', '', $ownerId);
    $fileId = File::createFile($projectId, '', 'config.json', $ownerId);

    $v1Id = FileVersion::create($fileId, 1, '/tmp/v1', 'config.json', 'application/json', 10, str_repeat('a', 64), $ownerId);
    File::updateCurrentVersion($fileId, $v1Id);

    // Collaborator A advances file to v2
    $v2Id = FileVersion::create($fileId, 2, '/tmp/v2', 'config.json', 'application/json', 12, str_repeat('b', 64), $ownerId);
    File::updateCurrentVersion($fileId, $v2Id);

    // Collaborator B submits replace expecting v1 -> locked check inside tx detects mismatch
    $staleExpectedVersionId = $v1Id;
    Database::beginTransaction();
    $locked = File::findByIdForUpdate($fileId, $projectId);
    assertTrueValue((int)$locked['current_version_id'] !== $staleExpectedVersionId, 'Must detect stale version inside transaction');
    Database::rollBack();

    // Unique version constraint prevents duplicate version_number
    expectThrows(function() use ($fileId, $ownerId) {
        FileVersion::create($fileId, 2, '/tmp/dup', 'config.json', 'application/json', 12, str_repeat('c', 64), $ownerId);
    });

    TestDatabase::cleanupStorage();
});

it('File/folder rename, recursive soft delete, and project search', function() {
    TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $projectId = Project::create('Rename & Search', '', $ownerId);

    $srcId = File::createFolder($projectId, '', 'src', $ownerId);
    $subId = File::createFolder($projectId, 'src', 'utils', $ownerId);
    $f1Id = File::createFile($projectId, 'src/utils', 'helper.php', $ownerId);
    $v1Id = FileVersion::create($f1Id, 1, '/tmp/helper', 'helper.php', 'text/plain', 25, str_repeat('d', 64), $ownerId);
    File::updateCurrentVersion($f1Id, $v1Id);

    // Rename 'src' -> 'app' cascades to 'src/utils' and 'src/utils/helper.php'
    File::rename($srcId, $projectId, 'app');
    $sub = File::findById($subId, $projectId);
    $f1 = File::findById($f1Id, $projectId);
    assertSameValue('app', $sub['folder_path']);
    assertSameValue('app/utils', $f1['folder_path']);

    // Search finds file inside renamed folder
    $results = File::searchInProject($projectId, 'helper');
    assertSameValue(1, count($results));
    assertSameValue('app/utils', $results[0]['folder_path']);

    // Recursive soft-delete of 'app' soft-deletes 'app', 'utils', and 'helper.php'
    $del = File::softDeleteRecursive($srcId, $projectId);
    assertSameValue(3, $del['affected_count']);
    assertSameValue(null, File::findById($f1Id, $projectId));
    assertSameValue(0, count(File::findInProject($projectId, '')));

    TestDatabase::cleanupStorage();
});

it('Project deletion, 30-day recovery, and audit timeline', function() {
    TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $projectId = Project::create('Recoverable Proj', 'Important data', $ownerId);

    AuditEvent::log($ownerId, $projectId, 'project.create', 'project', $projectId, ['name' => 'Recoverable Proj']);
    Project::softDelete($projectId);

    // Active lookup and membership return null when soft-deleted
    assertSameValue(null, Project::find($projectId));
    assertSameValue(null, Project::getMemberRole($projectId, $ownerId));
    assertSameValue(0, count(Project::findForUser($ownerId)));

    // Recoverable projects list includes it
    $deleted = Project::findDeletedForOwner($ownerId, 30);
    assertSameValue(1, count($deleted));

    // Restore brings it back
    Project::restore($projectId);
    AuditEvent::log($ownerId, $projectId, 'project.restore', 'project', $projectId, ['name' => 'Recoverable Proj']);
    assertTrueValue(Project::find($projectId) !== null);
    assertSameValue('owner', Project::getMemberRole($projectId, $ownerId));

    $timeline = AuditEvent::getForProject($projectId, 10);
    assertSameValue(2, count($timeline));
    assertSameValue('project.restore', $timeline[0]['action']);

    TestDatabase::cleanupStorage();
});

it('Path traversal confinement, IDOR scoping, and MIME spoofing rejection', function() {
    TestDatabase::boot();
    $ownerA = User::create('User A', 'a@example.com', 'password123');
    $ownerB = User::create('User B', 'b@example.com', 'password123');
    $projA = Project::create('Proj A', '', $ownerA);
    $projB = Project::create('Proj B', '', $ownerB);

    $fileInA = File::createFile($projA, '', 'secret.txt', $ownerA);

    // IDOR check: querying fileInA under projB must return null
    assertSameValue(null, File::findById($fileInA, $projB));

    // FileController path sanitizer & storage confinement via Reflection
    $ctrl = new FileController();
    $sanitizeMethod = new \ReflectionMethod(FileController::class, 'sanitizePath');
    $sanitizeMethod->setAccessible(true);
    assertSameValue('a/b/c', $sanitizeMethod->invoke($ctrl, '../../a/./b/../c/'));

    $insideMethod = new \ReflectionMethod(FileController::class, 'isPathInsideStorage');
    $insideMethod->setAccessible(true);
    $validFile = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . 'sample.bin';
    file_put_contents($validFile, 'abc');
    assertTrueValue($insideMethod->invoke($ctrl, $validFile));
    assertFalseValue($insideMethod->invoke($ctrl, __FILE__), 'Files outside storage dir must be rejected');

    // MIME spoofing & dangerous extension validation
    $validateMethod = new \ReflectionMethod(FileController::class, 'validateUploadedFile');
    $validateMethod->setAccessible(true);

    $spoofedPng = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . 'spoof.tmp';
    file_put_contents($spoofedPng, "<?php system(\$_GET['cmd']); ?>");
    $resSpoof = $validateMethod->invoke($ctrl, [
        'name' => 'avatar.png',
        'tmp_name' => $spoofedPng,
        'error' => UPLOAD_ERR_OK,
    ], false);
    assertTrueValue(isset($resSpoof['error']), 'PHP payload disguised as .png must be rejected');

    $phtmlRes = $validateMethod->invoke($ctrl, [
        'name' => 'shell.phtml',
        'tmp_name' => $spoofedPng,
        'error' => UPLOAD_ERR_OK,
    ], false);
    assertTrueValue(isset($phtmlRes['error']), 'Dangerous .phtml extension must be rejected');

    $validTxt = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . 'notes.tmp';
    file_put_contents($validTxt, "Plain release notes\n");
    $resValid = $validateMethod->invoke($ctrl, [
        'name' => 'notes.txt',
        'tmp_name' => $validTxt,
        'error' => UPLOAD_ERR_OK,
    ], false);
    assertFalseValue(isset($resValid['error']), 'Valid text upload should pass');

    TestDatabase::cleanupStorage();
});

if (class_exists('ZipArchive')) {
    it('ZIP export generates valid archive preserving folder paths', function() {
        TestDatabase::boot();
        $ownerId = User::create('Owner', 'owner@example.com', 'password123');
        $projectId = Project::create('Zip Test', '', $ownerId);
        $projDir = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . $projectId;
        mkdir($projDir, 0750, true);

        $payloadPath = $projDir . DIRECTORY_SEPARATOR . 'abc123';
        file_put_contents($payloadPath, "zip content");
        $fileId = File::createFile($projectId, 'docs', 'readme.md', $ownerId);
        $vId = FileVersion::create($fileId, 1, $payloadPath, 'readme.md', 'text/markdown', 11, hash_file('sha256', $payloadPath), $ownerId);
        File::updateCurrentVersion($fileId, $vId);

        $all = File::getAllInProject($projectId);
        $zipPath = tempnam(sys_get_temp_dir(), 'test_zip_');
        $zip = new \ZipArchive();
        assertTrueValue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($all as $f) {
            $zip->addFile($f['storage_path'], $f['folder_path'] . '/' . $f['filename']);
        }
        $zip->close();

        $verify = new \ZipArchive();
        assertTrueValue($verify->open($zipPath) === true);
        assertSameValue('zip content', $verify->getFromName('docs/readme.md'));
        $verify->close();
        @unlink($zipPath);
        TestDatabase::cleanupStorage();
    });
} else {
    skipTest('ZIP export runtime ZipArchive archive generation', 'ext-zip is not enabled in this PHP CLI runtime');
}

// ============================================================
// P0 REGRESSION TESTS (0.9 release)
// ============================================================
echo "\n3. P0 Regression Tests (upload limits, logging, folder integrity, unique names):\n";

it('parses php.ini size shorthand and computes the effective upload limit', function() {
    assertSameValue(8388608, iniSizeToBytes('8M'));
    assertSameValue(2147483648, iniSizeToBytes('2G'));
    assertSameValue(524288, iniSizeToBytes('512k'));
    assertSameValue(1048576, iniSizeToBytes('1048576'));
    assertSameValue(0, iniSizeToBytes('0'));
    assertSameValue(0, iniSizeToBytes(''));
    assertSameValue(0, iniSizeToBytes(false));

    $GLOBALS['app_config']['upload']['max_size'] = 1;
    assertSameValue(1, effectiveUploadLimit(), 'App limit smaller than php.ini limits must win');
});

it('detects POST bodies that exceeded post_max_size (instead of failing CSRF)', function() {
    $eightMb = 8 * 1024 * 1024;
    $post = ['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => (string)(10 * 1024 * 1024)];
    assertTrueValue(isOversizedPost($post, [], [], $eightMb));
    assertFalseValue(isOversizedPost($post, ['_csrf_token' => 'x'], [], $eightMb), 'Populated $_POST means PHP accepted the body');
    assertFalseValue(isOversizedPost(['REQUEST_METHOD' => 'GET', 'CONTENT_LENGTH' => '999999999'], [], [], $eightMb));
    assertFalseValue(isOversizedPost(['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => '100'], [], [], $eightMb));
    assertFalseValue(isOversizedPost($post, [], [], 0), 'post_max_size=0 means unlimited');
});

it('maps PHP upload error codes to human-readable messages', function() {
    assertTrueValue(strpos(uploadErrorMessage(UPLOAD_ERR_INI_SIZE), 'larger than the maximum') !== false);
    assertTrueValue(strpos(uploadErrorMessage(UPLOAD_ERR_PARTIAL), 'interrupted') !== false);
    assertFalseValue(strpos(uploadErrorMessage(UPLOAD_ERR_INI_SIZE), 'code') !== false, 'No raw error codes shown to users');
});

it('Logger writes JSON lines, redacts invitation tokens, and never logs call arguments', function() {
    $logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_logger_test_' . bin2hex(random_bytes(4)) . '.log';
    \App\Core\Logger::configure($logFile, 'info');

    \App\Core\Logger::debug('below.threshold');
    \App\Core\Logger::warning('test.warning', ['key' => 'value']);

    $leaky = function ($password) {
        throw new \RuntimeException('boom');
    };
    try {
        $leaky('SuperSecretPassword123');
    } catch (\Throwable $e) {
        \App\Core\Logger::exception($e, 'test.exception');
    }

    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    assertSameValue(2, count($lines), 'Debug record must be filtered at info level');

    $first = json_decode($lines[0], true);
    assertSameValue('warning', $first['level']);
    assertSameValue('test.warning', $first['msg']);
    assertSameValue('value', $first['context']['key']);
    assertSameValue(12, strlen($first['request_id']));

    $second = json_decode($lines[1], true);
    assertSameValue('RuntimeException', $second['context']['exception']['class']);
    assertFalseValue(strpos($lines[1], 'SuperSecretPassword123') !== false, 'Call arguments must never be logged');

    assertSameValue('/invitations/[redacted]', \App\Core\Logger::redactUri('/invitations/0123abcdef'));
    assertSameValue('/invitations/[redacted]/accept', \App\Core\Logger::redactUri('/invitations/0123abcdef/accept'));

    @unlink($logFile);
    \App\Core\Logger::configure(null);
});

it('lockFolderPath() only accepts live, existing folders', function() {
    TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $projectId = Project::create('Folder Integrity', '', $ownerId);

    assertTrueValue(File::lockFolderPath($projectId, ''), 'Project root always exists');
    assertFalseValue(File::lockFolderPath($projectId, 'ghost'), 'Non-existent folder must be rejected');

    $docsId = File::createFolder($projectId, '', 'docs', $ownerId);
    assertTrueValue(File::lockFolderPath($projectId, 'docs'));
    assertFalseValue(File::lockFolderPath($projectId, 'docs/specs'));

    File::createFolder($projectId, 'docs', 'specs', $ownerId);
    assertTrueValue(File::lockFolderPath($projectId, 'docs/specs'));

    $fileId = File::createFile($projectId, '', 'notes', $ownerId);
    assertFalseValue(File::lockFolderPath($projectId, 'notes'), 'A file is not a folder');

    File::softDeleteRecursive($docsId, $projectId);
    assertFalseValue(File::lockFolderPath($projectId, 'docs'), 'Deleted folder must be rejected');
    assertFalseValue(File::lockFolderPath($projectId, 'docs/specs'), 'Descendant of deleted folder must be rejected');

    $otherProject = Project::create('Other', '', $ownerId);
    File::createFolder($otherProject, '', 'shared', $ownerId);
    assertFalseValue(File::lockFolderPath($projectId, 'shared'), 'Folders are scoped to their project');
});

it('database enforces unique live names per folder (race path), case-insensitively', function() {
    TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');
    $projectId = Project::create('Unique Names', '', $ownerId);

    // createFile() has no application pre-check, so this exercises the DB constraint
    // exactly as two concurrent first-time uploads would.
    $firstId = File::createFile($projectId, '', 'report.pdf', $ownerId);
    expectThrows(function() use ($projectId, $ownerId) {
        File::createFile($projectId, '', 'report.pdf', $ownerId);
    }, \App\Models\DuplicateNameException::class);

    expectThrows(function() use ($projectId, $ownerId) {
        File::createFile($projectId, '', 'Report.PDF', $ownerId);
    }, \App\Models\DuplicateNameException::class);

    expectThrows(function() use ($projectId, $ownerId) {
        File::createFolder($projectId, '', 'report.pdf', $ownerId);
    }, \App\Models\DuplicateNameException::class);

    // Same name in a different folder or project is fine
    File::createFolder($projectId, '', 'archive', $ownerId);
    File::createFile($projectId, 'archive', 'report.pdf', $ownerId);
    $otherProject = Project::create('Other', '', $ownerId);
    File::createFile($otherProject, '', 'report.pdf', $ownerId);

    // Soft-deleted rows release the name
    File::softDeleteRecursive($firstId, $projectId);
    $reusedId = File::createFile($projectId, '', 'report.pdf', $ownerId);
    assertTrueValue($reusedId > $firstId);

    // Renaming onto a taken name is rejected
    $otherId = File::createFile($projectId, '', 'summary.pdf', $ownerId);
    expectThrows(function() use ($otherId, $projectId) {
        File::rename($otherId, $projectId, 'REPORT.pdf');
    }, \App\Models\DuplicateNameException::class);
});

it('isUniqueViolation() distinguishes duplicate keys from foreign-key failures', function() {
    $pdo = TestDatabase::boot();
    $ownerId = User::create('Owner', 'owner@example.com', 'password123');

    $dupCaught = null;
    try {
        $pdo->exec("INSERT INTO users (name, email, password_hash, created_at, updated_at)
                    VALUES ('Dup', 'owner@example.com', 'x', '2026-01-01', '2026-01-01')");
    } catch (\PDOException $e) {
        $dupCaught = $e;
    }
    assertTrueValue($dupCaught !== null && Database::isUniqueViolation($dupCaught));

    $fkCaught = null;
    try {
        $pdo->exec("INSERT INTO project_members (project_id, user_id, role, created_at) VALUES (99999, {$ownerId}, 'viewer', '2026-01-01')");
    } catch (\PDOException $e) {
        $fkCaught = $e;
    }
    assertTrueValue($fkCaught !== null, 'FK violation expected');
    assertFalseValue(Database::isUniqueViolation($fkCaught), 'FK violation is not a duplicate name');
});

// ============================================================
// 1.0 FEATURE TESTS (uploads, Trash, notes, checkpoints, invitations, throttling)
// ============================================================
echo "\n4. Feature Tests (versioning service, Trash, notes, checkpoints, invitations, login throttling):\n";

/** A temporary "uploaded" file for FileVersioning (CLI mode, not move_uploaded_file). */
function fakeUpload($name, $content, $mime = 'text/plain')
{
    $tmp = tempnam(sys_get_temp_dir(), 'vc_up_');
    file_put_contents($tmp, $content);
    return ['filename' => $name, 'mime' => $mime, 'tmp_path' => $tmp, 'size' => strlen($content), 'extension' => fileExtension($name)];
}

function liveFile($projectId, $folder, $name)
{
    $stmt = Database::connection()->prepare('SELECT * FROM files WHERE project_id = ? AND folder_path = ? AND filename = ? AND deleted_at IS NULL');
    $stmt->execute([$projectId, $folder, $name]);
    return $stmt->fetch() ?: null;
}

function currentContent($fileRow)
{
    $v = FileVersion::find($fileRow['current_version_id']);
    return file_get_contents($v['storage_path']);
}

it('login throttling: own successful login does not reset failures; per-account limit applies across IPs', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
    $victimKey = RateLimiter::accountKey('Victim@Example.com');
    assertSameValue($victimKey, RateLimiter::accountKey(' victim@example.com '), 'Account key is case/space-insensitive');
    assertTrueValue(strlen($victimKey) <= 64 && strpos($victimKey, 'victim') === false, 'Key fits the column and does not store the email');

    for ($i = 0; $i < 4; $i++) {
        RateLimiter::hit('login_failed');
        RateLimiter::hit('login_failed', $victimKey);
    }
    // Attacker logs into their own account: only THAT account's counter is cleared
    RateLimiter::clear('login_failed', RateLimiter::accountKey('attacker@example.com'));
    RateLimiter::hit('login_failed', $victimKey);
    assertFalseValue(RateLimiter::check('login_failed', 5, 900, $victimKey), 'Victim account must be throttled after 5 failures');

    // Same victim from a different IP is still throttled (per-account key ignores IP)
    $_SERVER['REMOTE_ADDR'] = '198.51.100.77';
    assertFalseValue(RateLimiter::check('login_failed', 5, 900, $victimKey));
    assertTrueValue(RateLimiter::check('login_failed', 20, 900), 'New IP has no IP-level failures');
});

it('filename policy: dotfiles keep their dot, extensionless files are allowed, config files and hidden PHP are rejected', function() {
    TestDatabase::boot();
    assertSameValue('.gitignore', sanitizeFilename('.gitignore'));
    assertSameValue('', fileExtension('.gitignore'));
    assertSameValue('json', fileExtension('.eslintrc.json'));
    assertSameValue('', fileExtension('Makefile'));
    assertSameValue('secret.txt', sanitizeFilename('....//....//secret.txt'), 'Traversal still stripped');
    assertTrueValue(extensionsEquivalent('JPEG', 'jpg') && !extensionsEquivalent('pdf', 'docx'));

    $ctrl = new FileController();
    $validate = new \ReflectionMethod(FileController::class, 'validateUploadedFile');
    $validate->setAccessible(true);
    $mk = function ($content) { $p = tempnam(sys_get_temp_dir(), 'vc_v_'); file_put_contents($p, $content); return $p; };

    $ok = $validate->invoke($ctrl, ['name' => 'Makefile', 'tmp_name' => $mk("all:\n\techo hi\n"), 'error' => UPLOAD_ERR_OK], false);
    assertFalseValue(isset($ok['error']), 'Makefile must be accepted: ' . ($ok['error'] ?? ''));
    $dot = $validate->invoke($ctrl, ['name' => '.gitignore', 'tmp_name' => $mk("vendor/\n"), 'error' => UPLOAD_ERR_OK], false);
    assertSameValue('.gitignore', $dot['filename'] ?? null);
    $ht = $validate->invoke($ctrl, ['name' => '.htaccess', 'tmp_name' => $mk("Options +Indexes\n"), 'error' => UPLOAD_ERR_OK], false);
    assertTrueValue(isset($ht['error']), '.htaccess must be rejected');
    $php = $validate->invoke($ctrl, ['name' => 'run', 'tmp_name' => $mk("<?php system('id'); ?>"), 'error' => UPLOAD_ERR_OK], false);
    assertTrueValue(isset($php['error']), 'Extensionless PHP code must be rejected');
});

it('FileVersioning::storeUpload creates, versions, skips identical content, stores notes, and builds folder chains', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $owner = User::create('Owner', 'owner@example.com', 'password123');
    $pid = Project::create('Uploads', '', $owner);

    $r1 = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('notes.txt', 'one'), $owner, 'First draft', false, false);
    assertSameValue('created', $r1['result']);
    $r2 = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('notes.txt', 'two'), $owner, '  Fixed   typos ', false, false);
    assertSameValue('versioned', $r2['result']);
    assertSameValue(2, $r2['version_number']);
    $r3 = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('notes.txt', 'two'), $owner, null, false, false);
    assertSameValue('unchanged', $r3['result'], 'Identical content (e.g. double submit) creates no version');
    assertSameValue(2, FileVersion::getLatestVersionNumber($r1['file_id']));

    $versions = FileVersion::getForFile($r1['file_id']);
    assertSameValue('Fixed typos', $versions[0]['note'], 'Note is normalized and stored on the version');
    assertSameValue('First draft', $versions[1]['note']);

    // Folder upload: missing folders are created along the path
    $nested = \App\Services\FileVersioning::storeUpload($pid, 'site/assets/img', fakeUpload('logo.txt', 'logo'), $owner, null, true, false);
    assertSameValue('created', $nested['result']);
    assertTrueValue(File::lockFolderPath($pid, 'site') && File::lockFolderPath($pid, 'site/assets') && File::lockFolderPath($pid, 'site/assets/img'));

    // Without folder creation, a missing destination is refused
    expectThrows(function() use ($pid, $owner) {
        \App\Services\FileVersioning::storeUpload($pid, 'ghost', fakeUpload('x.txt', 'x'), $owner, null, false, false);
    }, \App\Services\UploadRejectedException::class);

    // A path segment that is a file cannot become a folder
    expectThrows(function() use ($pid, $owner) {
        \App\Services\FileVersioning::storeUpload($pid, 'notes.txt/inner', fakeUpload('y.txt', 'y'), $owner, null, true, false);
    }, \App\Services\UploadRejectedException::class);

    // No orphan payloads: every stored payload belongs to a version row
    $dir = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . $pid;
    $onDisk = count(array_diff(scandir($dir), ['.', '..']));
    $rows = (int)Database::connection()->query("SELECT COUNT(*) FROM file_versions")->fetchColumn();
    assertSameValue($rows, $onDisk, 'Payloads on disk must equal version rows');
});

it('replace enforces optimistic concurrency, same file type, and records notes; restore records provenance', function() {
    TestDatabase::boot();
    $owner = User::create('Owner', 'owner@example.com', 'password123');
    $pid = Project::create('Replace', '', $owner);
    $r = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('report.md', 'v1'), $owner, null, false, false);
    $file = File::findById($r['file_id'], $pid);
    $v1 = (int)$file['current_version_id'];

    $rep = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('report-final.md', 'v2'), $v1, $owner, 'Updated summary', false);
    assertSameValue(2, $rep['version_number']);

    // A stale replace no longer overwrites or discards: it becomes an edit conflict
    $stale = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('report.md', 'stale'), $v1, $owner, null, false);
    assertSameValue('conflict', $stale['result']);
    assertSameValue(2, FileVersion::getLatestVersionNumber($r['file_id']), 'No version is created by a stale replace');
    assertSameValue('v2', currentContent(File::findById($r['file_id'], $pid)), 'Current content is untouched');
    \App\Services\ConflictResolution::resolve($pid, $stale['conflict_id'], $owner, 'theirs', 0);

    // A version id from another file is still refused outright
    expectThrows(function() use ($pid, $r, $owner) {
        \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('report.md', 'bogus'), 999999, $owner, null, false);
    }, \App\Services\UploadRejectedException::class);

    $file = File::findById($r['file_id'], $pid);
    expectThrows(function() use ($pid, $r, $file, $owner) {
        \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('report.pdf', '%PDF-1.4'), $file['current_version_id'], $owner, null, false);
    }, \App\Services\UploadRejectedException::class);

    $restored = \App\Services\FileVersioning::restoreVersion($pid, $r['file_id'], $v1, $owner);
    assertSameValue(3, $restored['version_number']);
    $history = FileVersion::getForFile($r['file_id']);
    assertSameValue(1, (int)$history[0]['restored_from_version_number'], 'Restore records which version it copied');
    assertSameValue('Restored from version 1', $history[0]['note']);
    assertSameValue('v1', currentContent(File::findById($r['file_id'], $pid)));

    // Tampered historical payload is detected, nothing is created
    $v2 = FileVersion::find($history[1]['id']);
    file_put_contents($v2['storage_path'], 'tampered');
    expectThrows(function() use ($pid, $r, $v2, $owner) {
        \App\Services\FileVersioning::restoreVersion($pid, $r['file_id'], $v2['id'], $owner);
    }, \App\Services\UploadRejectedException::class);
    assertSameValue(3, FileVersion::getLatestVersionNumber($r['file_id']));
});

it('Trash: folder deletion is one recoverable item; restore keeps history; conflicts get "(restored)" names', function() {
    TestDatabase::boot();
    $owner = User::create('Owner', 'owner@example.com', 'password123');
    $pid = Project::create('Trash', '', $owner);
    $a = \App\Services\FileVersioning::storeUpload($pid, 'docs', fakeUpload('a.txt', 'a1'), $owner, null, true, false);
    \App\Services\FileVersioning::storeUpload($pid, 'docs', fakeUpload('a.txt', 'a2'), $owner, null, false, false);
    \App\Services\FileVersioning::storeUpload($pid, 'docs/sub', fakeUpload('b.txt', 'b'), $owner, null, true, false);
    $docs = liveFile($pid, '', 'docs');

    File::softDeleteRecursive($docs['id'], $pid, $owner);
    $trash = File::findTrash($pid);
    assertSameValue(1, count($trash), 'One Trash item for the deleted folder');
    assertSameValue(3, (int)$trash[0]['contained_count'], 'a.txt, sub/ and sub/b.txt inside');
    assertSameValue(1, File::countTrash($pid));
    $usage = Project::getStorageUsage($pid);
    assertTrueValue($usage['trash_bytes'] > 0 && $usage['active_bytes'] === 0, 'Trash bytes are reported separately');

    // A new live "docs" takes the name while the old one is in Trash
    File::createFolder($pid, '', 'docs', $owner);
    $res = File::restoreFromTrash($docs['id'], $pid);
    assertSameValue('docs (restored)', $res['filename']);
    assertTrueValue($res['renamed']);
    $restoredA = liveFile($pid, 'docs (restored)', 'a.txt');
    assertTrueValue($restoredA !== null, 'Children move with the renamed folder');
    assertSameValue(2, FileVersion::getLatestVersionNumber($restoredA['id']), 'History is intact after restore');
    assertTrueValue(liveFile($pid, 'docs (restored)/sub', 'b.txt') !== null);
    assertSameValue(0, File::countTrash($pid));

    // A child cannot be restored while its folder is still in Trash
    $sub = liveFile($pid, 'docs (restored)', 'sub');
    $b = liveFile($pid, 'docs (restored)/sub', 'b.txt');
    File::softDeleteRecursive($b['id'], $pid, $owner);
    File::softDeleteRecursive($sub['id'], $pid, $owner);
    expectThrows(function() use ($b, $pid) { File::restoreFromTrash($b['id'], $pid); }, \RuntimeException::class);
    File::restoreFromTrash($sub['id'], $pid);
    File::restoreFromTrash($b['id'], $pid);
    assertTrueValue(liveFile($pid, 'docs (restored)/sub', 'b.txt') !== null);
});

it('Trash: permanent deletion removes rows, versions and checkpoint references, and returns payload paths', function() {
    TestDatabase::boot();
    $owner = User::create('Owner', 'owner@example.com', 'password123');
    $pid = Project::create('Purge', '', $owner);
    $r = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('old.txt', 'x1'), $owner, null, false, false);
    \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('old.txt', 'x2'), $owner, null, false, false);
    $cp = \App\Models\Checkpoint::create($pid, 'Before purge', null, $owner);

    File::softDeleteRecursive($r['file_id'], $pid, $owner);
    $purged = File::purgeFromTrash($r['file_id'], $pid);
    assertSameValue(2, $purged['version_count']);
    foreach ($purged['storage_paths'] as $p) {
        assertTrueValue(\App\Services\Storage::discard($p), 'Payload removed after commit');
    }
    $db = Database::connection();
    assertSameValue(0, (int)$db->query("SELECT COUNT(*) FROM files WHERE id = {$r['file_id']}")->fetchColumn());
    assertSameValue(0, (int)$db->query("SELECT COUNT(*) FROM file_versions WHERE file_id = {$r['file_id']}")->fetchColumn());
    assertSameValue(0, count(\App\Models\Checkpoint::files($cp['id'])), 'Checkpoint reference cascades away');
    assertSameValue(1, (int)\App\Models\Checkpoint::find($cp['id'], $pid)['file_count'], 'file_count remembers the original size');
});

it('Checkpoints: snapshot, then restore content, Trash items and locations as new versions with a safety checkpoint', function() {
    TestDatabase::boot();
    $owner = User::create('Owner', 'owner@example.com', 'password123');
    $pid = Project::create('Checkpoints', '', $owner);
    $up = function ($folder, $name, $content) use ($pid, $owner) {
        return \App\Services\FileVersioning::storeUpload($pid, $folder, fakeUpload($name, $content), $owner, null, true, false);
    };
    $app = $up('src', 'app.js', 'v1 app');
    $readme = $up('', 'README.md', 'v1 readme');
    $style = $up('src', 'style.css', 'v1 style');

    $cp = \App\Models\Checkpoint::create($pid, 'Authentication completed', 'Login works', $owner);
    assertSameValue(3, $cp['file_count']);

    // Change things after the checkpoint
    $up('src', 'app.js', 'v2 app (broken)');
    File::softDeleteRecursive($readme['file_id'], $pid, $owner);
    File::rename($style['file_id'], $pid, 'main.css');
    $extra = $up('', 'scratch.txt', 'temporary');

    $statuses = [];
    foreach (\App\Models\Checkpoint::files($cp['id']) as $f) {
        $statuses[$f['filename']] = $f['status'] . ($f['moved'] ? '+moved' : '');
    }
    assertSameValue(['README.md' => 'trashed', 'app.js' => 'changed', 'style.css' => 'unchanged+moved'], $statuses);
    assertSameValue(1, count(\App\Models\Checkpoint::filesAddedSince($cp['id'], $pid)));

    $checkpointRow = \App\Models\Checkpoint::find($cp['id'], $pid);
    $summary = \App\Services\CheckpointRestore::restore($pid, $checkpointRow, $owner, true);
    assertSameValue(1, $summary['restored_versions'], 'Only app.js needed new content');
    assertSameValue(1, $summary['recovered_trash']);
    assertSameValue(1, $summary['moved_back']);
    assertSameValue(1, $summary['trashed_added']);

    $appRow = liveFile($pid, 'src', 'app.js');
    assertSameValue('v1 app', currentContent($appRow));
    assertSameValue(3, FileVersion::getLatestVersionNumber($appRow['id']), 'v1, v2 kept; restore added v3');
    assertTrueValue(liveFile($pid, '', 'README.md') !== null, 'Deleted file came back from Trash');
    assertTrueValue(liveFile($pid, 'src', 'style.css') !== null, 'Renamed file moved back');
    assertTrueValue(liveFile($pid, '', 'scratch.txt') === null && File::countTrash($pid) === 1, 'Added file is in Trash, not destroyed');

    // A safety checkpoint of the pre-restore state exists and captures the broken app.js
    $safety = \App\Models\Checkpoint::find($summary['safety_checkpoint'], $pid);
    assertSameValue(1, (int)$safety['is_automatic']);
    $safetyApp = array_values(array_filter(\App\Models\Checkpoint::files($safety['id']), function ($f) { return $f['filename'] === 'app.js'; }));
    assertSameValue(2, (int)$safetyApp[0]['version_number']);
});

it('Invitations: unregistered invitee can register later and accept with the token; reuse and other accounts are rejected', function() {
    TestDatabase::boot();
    $owner = User::create('Owner', 'owner@example.com', 'password123');
    $pid = Project::create('Invites', '', $owner);

    $token = Invitation::create($pid, 'New.Person@Example.com', 'editor', $owner);
    assertSameValue(64, strlen($token));
    $row = Database::connection()->query("SELECT token, email FROM invitations")->fetch();
    assertSameValue(hash('sha256', $token), $row['token'], 'Only the hash is stored');
    assertSameValue('new.person@example.com', $row['email']);

    $pending = Invitation::findByProject($pid);
    assertSameValue(0, (int)$pending[0]['has_account']);

    // Someone else with the link but a different account cannot accept it
    $other = User::create('Other', 'other@example.com', 'password123');
    expectThrows(function() use ($token, $other) { Invitation::accept($token, $other, 'other@example.com'); }, \RuntimeException::class);

    // The invitee registers afterwards with the invited address and accepts
    $newUser = User::create('New Person', 'new.person@example.com', 'password123');
    $accepted = Invitation::accept($token, $newUser, 'NEW.PERSON@example.com');
    assertFalseValue($accepted['already_member']);
    assertSameValue('editor', Project::getMemberRole($pid, $newUser));

    // Single use
    expectThrows(function() use ($token, $newUser) { Invitation::accept($token, $newUser, 'new.person@example.com'); }, \RuntimeException::class);

    // Regenerating a link invalidates the old one
    $t1 = Invitation::create($pid, 'late@example.com', 'viewer', $owner);
    $inv = Invitation::findByToken($t1);
    $t2 = Invitation::regenerate($inv['id'], $pid);
    assertTrueValue($t2 !== null && $t2 !== $t1);
    assertTrueValue(Invitation::findByToken($t1) === null, 'Old link no longer resolves');
    assertTrueValue(Invitation::findByToken($t2) !== null);
    Invitation::revoke($inv['id'], $pid);
    assertTrueValue(Invitation::regenerate($inv['id'], $pid) === null, 'Revoked invitations cannot be regenerated');
});

it('ActivityPresenter produces readable, escaped sentences; ZIP entry names cannot escape the archive', function() {
    TestDatabase::boot();
    $html = \App\Helpers\ActivityPresenter::describe([
        'action' => 'file.upload', 'user_name' => '<b>Eve</b>', 'target_type' => 'file', 'target_id' => 7,
        'metadata' => json_encode(['filename' => '<img src=x onerror=alert(1)>.txt', 'version' => 2, 'note' => '"><script>x</script>']),
    ], 3);
    assertTrueValue(strpos($html, '<script>') === false && strpos($html, '<img') === false && strpos($html, '<b>Eve') === false, 'All values escaped');
    assertTrueValue(strpos($html, 'uploaded') !== false && strpos($html, '/projects/3/files/7/history') !== false);

    assertSameValue('etc/passwd', \App\Services\FileDelivery::safeEntryName('../../etc/passwd'));
    assertSameValue('a/b.txt', \App\Services\FileDelivery::safeEntryName('/a/./b.txt'));
});

// ============================================================
// EDIT CONFLICT TESTS
// ============================================================
echo "\n5. Edit Conflict Tests (text merge, conflict page actions):\n";

it('TextMerge combines separate edits, marks overlapping ones, and diffs lines', function() {
    $T = '\App\Services\TextMerge';
    $base = "a\nb\nc\nd\ne\nf\ng\n";
    $clean = $T::merge3($base, "a\nB\nc\nd\ne\nf\ng\n", "a\nb\nc\nd\ne\nF\ng\n");
    assertSameValue(['text' => "a\nB\nc\nd\ne\nF\ng\n", 'conflicts' => 0], $clean);

    $same = $T::merge3($base, "a\nZ\nc\nd\ne\nf\ng\n", "a\nZ\nc\nd\ne\nf\ng\n");
    assertSameValue(0, $same['conflicts'], 'Identical changes are not a conflict');

    $both = $T::merge3($base, "a\nX\nc\nd\ne\nf\ng\n", "a\nY\nc\nd\ne\nf\ng\n", 'v3', 'yours');
    assertSameValue(1, $both['conflicts']);
    assertSameValue("a\n<<<<<<< v3\nX\n=======\nY\n>>>>>>> yours\nc\nd\ne\nf\ng\n", $both['text']);
    assertTrueValue($T::hasConflictMarkers($both['text']));
    assertFalseValue($T::hasConflictMarkers("Title\n=======\ntext\n"), 'A plain ===== line is not a marker');

    $ends = $T::merge3($base, $base . "h\n", "0\n" . $base);
    assertSameValue("0\n" . $base . "h\n", $ends['text']);

    $rows = $T::diffRows("1\n2\n3\n", "1\nTWO\n3\n")['rows'];
    $kinds = array_map(function ($r) { return $r['type'] . $r['text']; }, $rows);
    assertSameValue([' 1', '-2', '+TWO', ' 3'], $kinds);

    // Very different large inputs fall back to one block instead of exhausting memory
    $big = $T::merge3(implode("\n", range(1, 3000)), implode("\n", range(5001, 8000)), implode("\n", range(1, 3000)) . "\nx");
    assertSameValue(1, $big['conflicts']);
});

it('stale replace keeps the upload as a conflict; merged/mine/both/theirs resolve it without losing anything', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $CR = '\App\Services\ConflictResolution';
    $owner = User::create('Asha', 'owner@example.com', 'password123');
    $editor = User::create('Dan', 'editor@example.com', 'password123');
    $pid = Project::create('Conflicts', '', $owner);
    ProjectMember::add($pid, $editor, 'editor');

    $base = "a\nb\nc\nd\ne\nf\ng\n";
    $r = \App\Services\FileVersioning::storeUpload($pid, 'docs', fakeUpload('notes.txt', $base), $owner, null, true, false);
    $v1 = (int)File::findById($r['file_id'], $pid)['current_version_id'];

    // Dan saves v2 (changes line b); Asha, still on v1, replaces (changes line f)
    \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "a\nB\nc\nd\ne\nf\ng\n"), $v1, $editor, 'Dan edit', false);
    $c = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "a\nb\nc\nd\ne\nF\ng\n"), $v1, $owner, 'Asha edit', false);
    assertSameValue('conflict', $c['result']);
    assertSameValue(1, count(\App\Models\FileConflict::openForUser($pid, $owner)));
    assertSameValue(0, count(\App\Models\FileConflict::openForUser($pid, $editor)), 'Conflicts belong to the uploader');
    $conflict = \App\Models\FileConflict::findOpen($c['conflict_id'], $pid, $owner);
    assertTrueValue(is_file($conflict['storage_path']), 'Upload kept on disk');

    // Only the uploader can resolve
    expectThrows(function() use ($CR, $pid, $c, $editor) { $CR::resolve($pid, $c['conflict_id'], $editor, 'theirs', 0); }, \App\Services\UploadRejectedException::class);

    // Merged text with markers is refused; a stale "their version" is detected
    $v2 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    expectThrows(function() use ($CR, $pid, $c, $owner, $v2) {
        $CR::resolve($pid, $c['conflict_id'], $owner, 'merged', $v2, "a\n<<<<<<< x\nB\n=======\nb\n>>>>>>> y\n");
    }, \App\Services\UploadRejectedException::class);
    $moved = $CR::resolve($pid, $c['conflict_id'], $owner, 'merged', $v1, "a\nB\nc\nd\ne\nF\ng\n");
    assertSameValue('moved', $moved['action']);
    assertSameValue(2, FileVersion::getLatestVersionNumber($r['file_id']), 'Nothing saved when another version arrived');

    $merged = $CR::resolve($pid, $c['conflict_id'], $owner, 'merged', $v2, "a\nB\nc\nd\ne\nF\ng\n", 'Combined');
    assertSameValue(3, $merged['version_number']);
    assertSameValue("a\nB\nc\nd\ne\nF\ng\n", currentContent(File::findById($r['file_id'], $pid)));
    assertFalseValue(is_file($conflict['storage_path']), 'Pending upload removed after merge');
    assertTrueValue(\App\Models\FileConflict::findOpen($c['conflict_id'], $pid, $owner) === null, 'Resolved');

    // "mine": the upload becomes the next version (payload reused, not copied)
    $v3 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "dan v4\n"), $v3, $editor, null, false);
    $c2 = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "asha wins\n"), $v3, $owner, 'My text', false);
    $v4 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    $mine = $CR::resolve($pid, $c2['conflict_id'], $owner, 'mine', $v4);
    assertSameValue(5, $mine['version_number']);
    assertSameValue("asha wins\n", currentContent(File::findById($r['file_id'], $pid)));
    assertSameValue('My text', FileVersion::getForFile($r['file_id'])[0]['note']);

    // "both": the upload becomes a separate file next to the original
    $v5 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "dan v6\n"), $v5, $editor, null, false);
    $c3 = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "asha copy\n"), $v5, $owner, null, false);
    $bothRes = $CR::resolve($pid, $c3['conflict_id'], $owner, 'both', 0);
    assertSameValue('notes (conflicted copy, Asha).txt', $bothRes['filename']);
    assertSameValue("asha copy\n", currentContent(liveFile($pid, 'docs', 'notes (conflicted copy, Asha).txt')));
    assertSameValue("dan v6\n", currentContent(File::findById($r['file_id'], $pid)), 'Original untouched');

    // "theirs": the upload is discarded, nothing else changes
    $v6 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "dan v7\n"), $v6, $editor, null, false);
    $c4 = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "asha discard\n"), $v6, $owner, null, false);
    $pending = \App\Models\FileConflict::findOpen($c4['conflict_id'], $pid, $owner)['storage_path'];
    $before = FileVersion::getLatestVersionNumber($r['file_id']);
    $CR::resolve($pid, $c4['conflict_id'], $owner, 'theirs', 0);
    assertFalseValue(is_file($pending));
    assertSameValue($before, FileVersion::getLatestVersionNumber($r['file_id']));

    // Uploading exactly the newer content is not a conflict
    $same = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "dan v7\n"), $v6, $owner, null, false);
    assertSameValue('unchanged', $same['result']);

    // No orphan payloads: disk == version rows + open conflicts
    $dir = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . $pid;
    $onDisk = count(array_diff(scandir($dir), ['.', '..']));
    $db = Database::connection();
    $rows = (int)$db->query("SELECT COUNT(*) FROM file_versions")->fetchColumn()
          + (int)$db->query("SELECT COUNT(*) FROM file_conflicts WHERE resolved_at IS NULL")->fetchColumn();
    assertSameValue($rows, $onDisk, 'Payloads on disk must match versions plus open conflicts');
});

it('a file trashed during a conflict can only be kept as a copy or discarded; purge removes pending uploads', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $CR = '\App\Services\ConflictResolution';
    $owner = User::create('Asha', 'owner@example.com', 'password123');
    $pid = Project::create('Trash conflict', '', $owner);
    $r = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('plan.md', "one\n"), $owner, null, false, false);
    $v1 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('plan.md', "two\n"), $v1, $owner, null, false);
    $c = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('plan.md', "three\n"), $v1, $owner, null, false);
    $pending = \App\Models\FileConflict::findOpen($c['conflict_id'], $pid, $owner)['storage_path'];

    File::softDeleteRecursive($r['file_id'], $pid, $owner);
    expectThrows(function() use ($CR, $pid, $c, $owner) { $CR::resolve($pid, $c['conflict_id'], $owner, 'mine', 0); }, \App\Services\UploadRejectedException::class);

    // Purging the trashed file also returns the pending upload for deletion
    $purged = File::purgeFromTrash($r['file_id'], $pid);
    assertTrueValue(in_array($pending, $purged['storage_paths'], true), 'Pending conflict upload is purged with the file');
    assertSameValue(2, $purged['version_count'], 'Version count excludes the pending upload');
    assertSameValue(0, (int)Database::connection()->query("SELECT COUNT(*) FROM file_conflicts")->fetchColumn(), 'Conflict rows cascade');
});

// ============================================================
// 6. Engineering hardening (line endings, limits, paging, error page)
// ============================================================
echo "\n6. Engineering Hardening Tests:\n";

it('TextMerge detects and applies line endings; a merge keeps the CRLF endings of the current version', function() {
    $TM = '\App\Services\TextMerge';
    assertSameValue("\r\n", $TM::lineEnding("a\r\nb\r\nc\n"));
    assertSameValue("\n", $TM::lineEnding("a\nb\r\nc\n"));
    assertSameValue("\n", $TM::lineEnding("no newline"));
    assertSameValue("a\r\nb\r\n", $TM::withLineEnding("a\nb\r\n", "\r\n"));
    assertSameValue("a\nb\n", $TM::withLineEnding("a\r\nb\r", "\n"));

    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $owner = User::create('Asha', 'owner@example.com', 'password123');
    $pid = Project::create('CRLF', '', $owner);
    $r = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('run.bat', "echo a\r\necho b\r\necho c\r\n"), $owner, null, false, false);
    $v1 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('run.bat', "echo A\r\necho b\r\necho c\r\n"), $v1, $owner, null, false);
    $c = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('run.bat', "echo a\r\necho b\r\necho C\r\n"), $v1, $owner, null, false);
    $v2 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    // The browser textarea may send LF or CRLF; the stored file must keep the current version's CRLF
    \App\Services\ConflictResolution::resolve($pid, $c['conflict_id'], $owner, 'merged', $v2, "echo A\necho b\necho C\n");
    $cur = \App\Models\FileVersion::find(File::findById($r['file_id'], $pid)['current_version_id']);
    $expected = "echo A\r\necho b\r\necho C\r\n";
    assertSameValue($expected, file_get_contents($cur['storage_path']));
    assertSameValue(strlen($expected), (int)$cur['file_size'], 'Recorded size matches stored bytes');
    assertSameValue(hash('sha256', $expected), $cur['sha256_hash'], 'Recorded hash matches stored bytes');
});

it('merged text must be valid UTF-8, and a second resolve of the same conflict is refused', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $CR = '\App\Services\ConflictResolution';
    $owner = User::create('Asha', 'owner@example.com', 'password123');
    $pid = Project::create('UTF8', '', $owner);
    $r = \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload('notes.txt', "héllo\n"), $owner, null, false, false);
    $v1 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "héllo wörld\n"), $v1, $owner, null, false);
    $c = \App\Services\FileVersioning::replace($pid, $r['file_id'], fakeUpload('notes.txt', "héllo ✓\n"), $v1, $owner, null, false);
    $v2 = (int)File::findById($r['file_id'], $pid)['current_version_id'];
    expectThrows(function() use ($CR, $pid, $c, $owner, $v2) { $CR::resolve($pid, $c['conflict_id'], $owner, 'merged', $v2, "bad \xC3\x28 bytes\n"); }, \App\Services\UploadRejectedException::class);
    assertSameValue(2, \App\Models\FileVersion::getLatestVersionNumber($r['file_id']), 'Rejected merge creates no version');

    $CR::resolve($pid, $c['conflict_id'], $owner, 'mine', $v2);
    assertSameValue(3, \App\Models\FileVersion::getLatestVersionNumber($r['file_id']));
    // A duplicate submit (double click, second tab) must not create another version
    expectThrows(function() use ($CR, $pid, $c, $owner, $v2) { $CR::resolve($pid, $c['conflict_id'], $owner, 'mine', $v2); }, \App\Services\UploadRejectedException::class);
    expectThrows(function() use ($CR, $pid, $c, $owner) { $CR::resolve($pid, $c['conflict_id'], $owner, 'theirs', 0); }, \App\Services\UploadRejectedException::class);
    assertSameValue(3, \App\Models\FileVersion::getLatestVersionNumber($r['file_id']), 'Duplicate resolve creates nothing');
});

it('ZIP export limits are checked before any archive is built', function() {
    $FD = '\App\Services\FileDelivery';
    $entries = [['source' => 'x', 'name' => 'a.txt', 'size' => 600], ['source' => 'y', 'name' => 'b.txt', 'size' => 500]];
    $FD::assertZipWithinLimits($entries, 0, 0);
    $FD::assertZipWithinLimits($entries, 1100, 2);
    expectThrows(function() use ($FD, $entries) { $FD::assertZipWithinLimits($entries, 1099, 0); }, \App\Services\UploadRejectedException::class);
    expectThrows(function() use ($FD, $entries) { $FD::assertZipWithinLimits($entries, 0, 1); }, \App\Services\UploadRejectedException::class);
});

it('folder listing pages keep folders first and cover every item exactly once', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $owner = User::create('Asha', 'owner@example.com', 'password123');
    $pid = Project::create('Paging', '', $owner);
    for ($i = 0; $i < 7; $i++) {
        \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload(sprintf('f%02d.txt', $i), "x$i\n"), $owner, null, false, false);
    }
    File::createFolder($pid, '', 'zeta', $owner);
    assertSameValue(8, File::countInFolder($pid, ''));
    $first = File::findInProject($pid, '', 3, 0);
    assertSameValue('zeta', $first[0]['filename'], 'Folders come first');
    $seen = [];
    for ($page = 0; $page < 3; $page++) {
        foreach (File::findInProject($pid, '', 3, $page * 3) as $row) {
            $seen[] = $row['filename'];
        }
    }
    assertSameValue(8, count($seen));
    assertSameValue(8, count(array_unique($seen)), 'No item appears on two pages');
    assertSameValue(8, count(File::findInProject($pid, '')), 'Without a limit everything is returned');
});

it('search returns at most the requested number of rows, so callers can tell when results are cut off', function() {
    TestDatabase::boot();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $owner = User::create('Asha', 'owner@example.com', 'password123');
    $pid = Project::create('Search', '', $owner);
    for ($i = 0; $i < 5; $i++) {
        \App\Services\FileVersioning::storeUpload($pid, '', fakeUpload("note$i.txt", "n$i\n"), $owner, null, false, false);
    }
    assertSameValue(5, count(File::searchInProject($pid, 'note')), 'Default limit returns everything that fits');
    assertSameValue(3, count(File::searchInProject($pid, 'note', 3)));
    assertSameValue(200, File::SEARCH_LIMIT);
});

it('the error page keeps its three lines and adds the reason for the status', function() {
    \App\Core\View::setTemplatePath(dirname(__DIR__) . '/templates');
    foreach ([403 => 'Ijazat nahi hai (403)', 404 => 'Page nahi mila (404)', 419 => '(419)', 429 => '(429)', 500 => '(500)', 503 => '(503)'] as $code => $reason) {
        http_response_code($code);
        ob_start();
        \App\Core\View::render('errors/error', ['message' => '<script>x</script>']);
        $html = ob_get_clean();
        assertTrueValue(strpos($html, '<h1>Khel khatam</h1>') !== false && strpos($html, 'Khel khatam hua.') !== false && strpos($html, 'Error aa gaya.') !== false, "Fixed text for $code");
        assertTrueValue(strpos($html, $reason) !== false, "Reason for $code");
        assertTrueValue(strpos($html, 'href="/"') !== false, "Way back for $code");
        assertFalseValue(strpos($html, '<script>') !== false, 'Caller data is never shown');
    }
    http_response_code(200);
});

TestDatabase::cleanupStorage();

echo "\n====================================================\n";
echo " Test Results: {$passed} Passed, {$failed} Failed, {$skipped} Skipped\n";
echo "====================================================\n";

exit($failed > 0 ? 1 : 0);
