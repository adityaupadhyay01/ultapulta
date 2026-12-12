<?php
/**
 * Comprehensive End-to-End HTTP + MySQL + Filesystem Integration & Security Test Suite
 *
 * Executes real HTTP requests against the running PHP test server and disposable MariaDB/MySQL DB.
 * Usage: php -d extension=zip tests/e2e_http_test.php
 */

// All timestamps are UTC (matches the application, see App\Core\Application)
date_default_timezone_set('UTC');

$baseUrl = getenv('VC_TEST_APP_URL') ?: 'http://127.0.0.1:8899';
$dbHost  = getenv('VC_TEST_DB_HOST') ?: '127.0.0.1';
$dbPort  = getenv('VC_TEST_DB_PORT') ?: '3307';
$dbName  = getenv('VC_TEST_DB_NAME') ?: 'project_workspace';
$dbUser  = getenv('VC_TEST_DB_USER') ?: 'root';
$dbPass  = getenv('VC_TEST_DB_PASS') !== false ? getenv('VC_TEST_DB_PASS') : '';
$storageDir = getenv('VC_TEST_STORAGE_PATH') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_http_test_storage';

$pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Reset disposable test database before suite
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['file_conflicts', 'checkpoint_files', 'project_checkpoints', 'audit_events', 'file_versions', 'files', 'invitations', 'project_members', 'projects', 'rate_limits', 'users'] as $tbl) {
    $pdo->exec("TRUNCATE TABLE {$tbl}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

// Clean temp storage directory
if (is_dir($storageDir)) {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($storageDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getRealPath()) : @unlink($item->getRealPath());
    }
}

class HttpClient
{
    public $baseUrl;
    public $cookieFile;
    public $lastCsrf = '';

    public function __construct($baseUrl)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'vc_cookie_');
    }

    public function __destruct()
    {
        if (file_exists($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
    }

    public function request($method, $path, $postData = null, $isMultipart = false)
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $this->cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $this->cookieFile);

        $caCert = getenv('VC_TEST_CA_CERT');
        if ($caCert && file_exists($caCert)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caCert);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($postData !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $isMultipart ? $postData : http_build_query($postData));
            }
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("cURL error on {$method} {$path}: {$err}");
        }

        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $headerBlock = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);

        $headers = [];
        $setCookies = [];
        foreach (explode("\r\n", $headerBlock) as $line) {
            if (strpos($line, ':') !== false) {
                list($k, $v) = explode(':', $line, 2);
                $lk = strtolower(trim($k));
                $val = trim($v);
                $headers[$lk] = $val;
                if ($lk === 'set-cookie') {
                    $setCookies[] = $val;
                }
            }
        }

        if (preg_match('/name="_csrf_token"\s+value="([a-f0-9]+)"/i', $body, $m)) {
            $this->lastCsrf = $m[1];
        }

        return [
            'status'      => $status,
            'headers'     => $headers,
            'set_cookies' => $setCookies,
            'location'    => $headers['location'] ?? null,
            'body'        => $body,
        ];
    }

    public function get($path)
    {
        return $this->request('GET', $path);
    }

    public function post($path, array $data = [], $withCsrf = true, $isMultipart = false)
    {
        if ($withCsrf) {
            if ($this->lastCsrf === '') {
                $this->get('/login');
            }
            $data['_csrf_token'] = $this->lastCsrf;
        }
        return $this->request('POST', $path, $data, $isMultipart);
    }

    public function getSessionId()
    {
        if (!file_exists($this->cookieFile)) {
            return null;
        }
        $lines = file($this->cookieFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if ($line === '') continue;
            if (strpos($line, '#HttpOnly_') === 0) {
                $line = substr($line, 10);
            } elseif ($line[0] === '#') {
                continue;
            }
            $parts = explode("\t", $line);
            if (count($parts) >= 7 && $parts[5] === 'PHPSESSID') {
                return $parts[6];
            }
        }
        return null;
    }
}

$results = [];
function runCase($phase, $name, callable $fn)
{
    global $results;
    try {
        $fn();
        echo "  [PASS] {$phase}: {$name}\n";
        $results[] = ['phase' => $phase, 'name' => $name, 'status' => 'PASS', 'note' => ''];
    } catch (Throwable $e) {
        echo "  [FAIL] {$phase}: {$name}\n";
        echo "         -> " . $e->getMessage() . "\n";
        $results[] = ['phase' => $phase, 'name' => $name, 'status' => 'FAIL', 'note' => $e->getMessage()];
    }
}

function assertEq($expected, $actual, $msg = '')
{
    if ($expected !== $actual) {
        throw new AssertionError(($msg ? "{$msg}: " : '') . "Expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

function assertTrue($cond, $msg = 'Assertion failed')
{
    if (!$cond) {
        throw new AssertionError($msg);
    }
}

$owner = new HttpClient($baseUrl);
$editor = new HttpClient($baseUrl);
$viewer = new HttpClient($baseUrl);
$outsider = new HttpClient($baseUrl);

$state = [];

echo "====================================================================\n";
echo " End-to-End HTTP + MariaDB Integration Testing\n";
echo "====================================================================\n\n";

// ------------------------------------------------------------
// PHASE 2: AUTHENTICATION
// ------------------------------------------------------------
echo "PHASE 2: Authentication Integration\n";

runCase('Phase 2', 'Protected route redirects unauthenticated user to /login', function() use ($owner) {
    $res = $owner->get('/projects');
    assertEq(302, $res['status']);
    assertEq('/login', $res['location']);
});

runCase('Phase 2', 'CSRF validation rejects POST without token (419)', function() use ($owner) {
    $owner->get('/register');
    $res = $owner->post('/register', [
        'name' => 'No Csrf',
        'email' => 'nocsrf@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ], false);
    assertEq(419, $res['status']);
});

runCase('Phase 2', 'User registration creates account, sets HttpOnly/SameSite cookie, redirects to /projects', function() use ($owner, $pdo) {
    $regPage = $owner->get('/register');
    assertEq(200, $regPage['status']);

    $res = $owner->post('/register', [
        'name' => 'Owner User',
        'email' => 'owner@test.local',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);
    assertEq(302, $res['status']);
    assertEq('/projects', $res['location']);

    $cookieHeader = implode('; ', $res['set_cookies']);
    assertTrue(stripos($cookieHeader, 'httponly') !== false, 'Session cookie must have HttpOnly');
    assertTrue(stripos($cookieHeader, 'samesite=lax') !== false, 'Session cookie must have SameSite=Lax');

    $count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email = 'owner@test.local'")->fetchColumn();
    assertEq(1, $count);
});

runCase('Phase 2', 'Duplicate email registration is rejected', function() use ($outsider, $pdo) {
    $outsider->get('/register');
    $res = $outsider->post('/register', [
        'name' => 'Dup User',
        'email' => 'owner@test.local',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);
    assertEq(200, $res['status']);
    assertTrue(strpos($res['body'], 'already exists') !== false, 'Expected duplicate email validation error');
    $count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email = 'owner@test.local'")->fetchColumn();
    assertEq(1, $count);
});

runCase('Phase 2', 'Logout invalidates session and blocks protected route', function() use ($owner) {
    $dash = $owner->get('/projects');
    assertEq(200, $dash['status']);
    $oldSid = $owner->getSessionId();
    assertTrue(!empty($oldSid), 'Expected active session ID');

    $logout = $owner->post('/logout');
    assertEq(302, $logout['status']);
    assertEq('/login', $logout['location']);

    $after = $owner->get('/projects');
    assertEq(302, $after['status']);
    assertEq('/login', $after['location']);
});

runCase('Phase 2', 'Login rejects invalid password and regenerates session ID on valid login', function() use ($owner, $pdo) {
    $owner->get('/login');
    $preLoginSid = $owner->getSessionId();

    $bad = $owner->post('/login', [
        'email' => 'owner@test.local',
        'password' => 'WrongPassword!',
    ]);
    assertEq(302, $bad['status']);
    assertEq('/login', $bad['location']);

    $owner->get('/login');
    $good = $owner->post('/login', [
        'email' => 'owner@test.local',
        'password' => 'Password123!',
    ]);
    assertEq(302, $good['status']);
    assertEq('/projects', $good['location']);

    $postLoginSid = $owner->getSessionId();
    assertTrue(!empty($postLoginSid) && $postLoginSid !== $preLoginSid, 'Session ID must regenerate upon login');

    // Clear rate limits for subsequent tests
    $pdo->exec("DELETE FROM rate_limits");
});

runCase('Phase 2', 'Rate limiter throttles login after 5 failed attempts', function() use ($pdo, $baseUrl) {
    $attacker = new HttpClient($baseUrl);
    $attacker->get('/login');
    for ($i = 0; $i < 5; $i++) {
        $attacker->post('/login', ['email' => 'owner@test.local', 'password' => 'badpass']);
    }
    $throttled = $attacker->post('/login', ['email' => 'owner@test.local', 'password' => 'Password123!']);
    assertEq(302, $throttled['status']);
    assertEq('/login', $throttled['location']);
    // Even with correct password, user remains unauthenticated while rate-limited
    assertEq('/login', $attacker->get('/projects')['location']);
    $pdo->exec("DELETE FROM rate_limits");
});

// ------------------------------------------------------------
// PHASE 3: PROJECT MANAGEMENT
// ------------------------------------------------------------
echo "\nPHASE 3: Project Management\n";

runCase('Phase 3', 'Create, list, open, and update project', function() use ($owner, &$state) {
    $owner->get('/projects/create');
    $res = $owner->post('/projects', [
        'name' => 'Alpha Launch <script>alert(1)</script>',
        'description' => 'Startup workspace',
    ]);
    assertEq(302, $res['status']);
    assertTrue(preg_match('#^/projects/(\d+)/files$#', $res['location'], $m) === 1, 'Expected redirect to project files');
    $state['project_id'] = (int)$m[1];

    $list = $owner->get('/projects');
    assertEq(200, $list['status']);
    assertTrue(strpos($list['body'], 'Alpha Launch') !== false);
    assertTrue(strpos($list['body'], '<script>alert(1)</script>') === false, 'XSS in project name must be escaped');

    $open = $owner->get('/projects/' . $state['project_id'] . '/files');
    assertEq(200, $open['status']);

    $upd = $owner->post('/projects/' . $state['project_id'] . '/update', [
        'name' => 'Alpha Launch v2',
        'description' => 'Updated workspace description',
    ]);
    assertEq(302, $upd['status']);
    assertEq('/projects/' . $state['project_id'] . '/settings', $upd['location']);

    $settings = $owner->get('/projects/' . $state['project_id'] . '/settings');
    assertEq(200, $settings['status']);
    assertTrue(strpos($settings['body'], 'Alpha Launch v2') !== false);
});

runCase('Phase 3', 'Outsider cannot access, update, or delete another user private project (403)', function() use ($outsider, &$state) {
    $outsider->get('/register');
    $outsider->post('/register', [
        'name' => 'Outsider User',
        'email' => 'outsider@test.local',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);

    $pid = $state['project_id'];
    assertEq(403, $outsider->get("/projects/{$pid}/files")['status']);
    assertEq(403, $outsider->get("/projects/{$pid}/settings")['status']);
    // Pick up a valid CSRF token first, so the 403s below come from the access check
    // itself and not from a stale token (a CSRF failure is 419).
    assertEq(200, $outsider->get('/projects')['status']);
    assertEq(403, $outsider->post("/projects/{$pid}/update", ['name' => 'Hacked'])['status']);
    assertEq(403, $outsider->post("/projects/{$pid}/delete")['status']);
});

runCase('Phase 3', 'Soft-delete project hides it and restore recovers it', function() use ($owner, &$state) {
    $pid = $state['project_id'];
    $del = $owner->post("/projects/{$pid}/delete");
    assertEq(302, $del['status']);
    assertEq('/projects', $del['location']);

    assertEq(404, $owner->get("/projects/{$pid}/files")['status']);

    $dash = $owner->get('/projects');
    assertTrue(strpos($dash['body'], 'Recently Deleted Projects') !== false);

    $restore = $owner->post("/projects/{$pid}/restore");
    assertEq(302, $restore['status']);
    assertEq("/projects/{$pid}/files", $restore['location']);
    assertEq(200, $owner->get("/projects/{$pid}/files")['status']);
});

// ------------------------------------------------------------
// PHASE 4: FILE MANAGEMENT
// ------------------------------------------------------------
echo "\nPHASE 4: File Management\n";

runCase('Phase 4', 'Create nested folders, upload file, browse, preview, and download exact bytes', function() use ($owner, $pdo, &$state) {
    $pid = $state['project_id'];
    $owner->get("/projects/{$pid}/files");

    $f1 = $owner->post("/projects/{$pid}/files/create-folder", ['parent_path' => '', 'folder_name' => 'docs']);
    assertEq(302, $f1['status']);
    $f2 = $owner->post("/projects/{$pid}/files/create-folder", ['parent_path' => 'docs', 'folder_name' => 'specs']);
    assertEq(302, $f2['status']);

    $tmpFile = tempnam(sys_get_temp_dir(), 'up1_');
    $v1Content = "Spec Version 1\nLine 2: <script>alert('xss')</script>\n";
    file_put_contents($tmpFile, $v1Content);

    $up = $owner->post("/projects/{$pid}/files/upload", [
        'folder_path' => 'docs/specs',
        'file' => new CURLFile($tmpFile, 'text/plain', 'spec.txt'),
    ], true, true);
    @unlink($tmpFile);
    assertEq(302, $up['status']);

    $browse = $owner->get("/projects/{$pid}/files?path=" . urlencode('docs/specs'));
    assertEq(200, $browse['status']);
    assertTrue(strpos($browse['body'], 'spec.txt') !== false);

    $fileRow = $pdo->query("SELECT * FROM files WHERE project_id = {$pid} AND filename = 'spec.txt'")->fetch();
    assertTrue(!empty($fileRow), 'Uploaded file row must exist');
    $state['spec_file_id'] = (int)$fileRow['id'];
    $state['spec_v1_id'] = (int)$fileRow['current_version_id'];

    $prev = $owner->get("/projects/{$pid}/files/{$state['spec_file_id']}/preview");
    assertEq(200, $prev['status']);
    assertTrue(strpos($prev['body'], '&lt;script&gt;') !== false, 'Preview must HTML-escape file contents');
    assertTrue(strpos($prev['body'], "<script>alert('xss')</script>") === false);

    $dl = $owner->get("/projects/{$pid}/files/{$state['spec_file_id']}/download");
    assertEq(200, $dl['status']);
    assertEq($v1Content, $dl['body'], 'Downloaded bytes must match uploaded v1 content');
    assertEq('nosniff', strtolower($dl['headers']['x-content-type-options'] ?? ''));
});

runCase('Phase 4', 'Rename file and folder, search files, export ZIP, and delete file/folder', function() use ($owner, $pdo, &$state) {
    $pid = $state['project_id'];
    $fid = $state['spec_file_id'];
    $docsFolder = $pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND filename = 'docs' AND is_folder = 1")->fetch();
    assertTrue(!empty($docsFolder));

    // Rename file spec.txt -> readme.md
    $renFile = $owner->post("/projects/{$pid}/files/{$fid}/rename", ['new_name' => 'readme.md']);
    assertEq(302, $renFile['status']);

    // Rename folder docs -> documentation (cascades path docs/specs -> documentation/specs)
    $renFolder = $owner->post("/projects/{$pid}/files/{$docsFolder['id']}/rename", ['new_name' => 'documentation']);
    assertEq(302, $renFolder['status']);

    // Search for readme
    $search = $owner->get("/projects/{$pid}/files?q=readme");
    assertEq(200, $search['status']);
    assertTrue(strpos($search['body'], 'readme.md') !== false);
    assertTrue(strpos($search['body'], 'documentation/specs') !== false);

    // Export ZIP
    $zipRes = $owner->get("/projects/{$pid}/download-zip");
    assertEq(200, $zipRes['status']);
    assertTrue(stripos($zipRes['headers']['content-type'] ?? '', 'application/zip') !== false);

    $tmpZip = tempnam(sys_get_temp_dir(), 'dlzip_');
    file_put_contents($tmpZip, $zipRes['body']);
    $zip = new ZipArchive();
    assertTrue($zip->open($tmpZip) === true, 'Downloaded ZIP must open cleanly');
    $extracted = $zip->getFromName('documentation/specs/readme.md');
    $zip->close();
    @unlink($tmpZip);
    assertTrue(strpos($extracted, 'Spec Version 1') !== false, 'ZIP archive must preserve renamed path & contents');

    // Delete file and folder
    $tempUp = tempnam(sys_get_temp_dir(), 'del_');
    file_put_contents($tempUp, 'to be deleted');
    $owner->post("/projects/{$pid}/files/upload", [
        'folder_path' => '',
        'file' => new CURLFile($tempUp, 'text/plain', 'temp.txt'),
    ], true, true);
    @unlink($tempUp);
    $tempRow = $pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND filename = 'temp.txt'")->fetch();
    $del = $owner->post("/projects/{$pid}/files/{$tempRow['id']}/delete");
    assertEq(302, $del['status']);
    assertEq(404, $owner->get("/projects/{$pid}/files/{$tempRow['id']}/download")['status']);

    // Recursive folder delete (folder + nested file)
    $owner->post("/projects/{$pid}/files/create-folder", ['parent_path' => '', 'folder_name' => 'trash_dir']);
    $tmpNested = tempnam(sys_get_temp_dir(), 'nest_');
    file_put_contents($tmpNested, 'nested file');
    $owner->post("/projects/{$pid}/files/upload", [
        'folder_path' => 'trash_dir',
        'file' => new CURLFile($tmpNested, 'text/plain', 'nested.txt'),
    ], true, true);
    @unlink($tmpNested);

    $trashDir = $pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND filename = 'trash_dir' AND is_folder = 1")->fetch();
    $nestedFile = $pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND filename = 'nested.txt'")->fetch();
    $owner->post("/projects/{$pid}/files/{$trashDir['id']}/delete");
    assertEq(404, $owner->get("/projects/{$pid}/files/{$nestedFile['id']}/download")['status'], 'Nested file in deleted folder must return 404');
});

// ------------------------------------------------------------
// PHASE 5: FILE VERSIONING
// ------------------------------------------------------------
echo "\nPHASE 5: File Versioning\n";

runCase('Phase 5', 'Replace file creates v2, preserves v1, verifies SHA-256, detects concurrent conflict, and restores v1', function() use ($owner, $pdo, &$state) {
    $pid = $state['project_id'];
    $fid = $state['spec_file_id'];
    $v1Id = $state['spec_v1_id'];

    // Replace with v2
    $tmpV2 = tempnam(sys_get_temp_dir(), 'up2_');
    $v2Content = "Spec Version 2 - Updated Architecture\n";
    file_put_contents($tmpV2, $v2Content);
    $v2Sha = hash('sha256', $v2Content);

    $rep = $owner->post("/projects/{$pid}/files/{$fid}/replace", [
        'expected_version_id' => $v1Id,
        'file' => new CURLFile($tmpV2, 'text/plain', 'readme.md'),
    ], true, true);
    @unlink($tmpV2);
    assertEq(302, $rep['status']);

    $fileRow = $pdo->query("SELECT * FROM files WHERE id = {$fid}")->fetch();
    $v2Id = (int)$fileRow['current_version_id'];
    assertTrue($v2Id !== $v1Id);

    $v2Row = $pdo->query("SELECT * FROM file_versions WHERE id = {$v2Id}")->fetch();
    assertEq(2, (int)$v2Row['version_number']);
    assertEq($v2Sha, $v2Row['sha256_hash']);
    assertEq(strlen($v2Content), (int)$v2Row['file_size']);

    // Download v2 & v1 individually
    assertEq($v2Content, $owner->get("/projects/{$pid}/files/{$fid}/download")['body']);
    $v1Dl = $owner->get("/projects/{$pid}/files/{$fid}/versions/{$v1Id}/download");
    assertEq(200, $v1Dl['status']);
    assertTrue(strpos($v1Dl['body'], 'Spec Version 1') !== false);

    // Concurrent replacement with stale expected_version_id = v1Id must NOT overwrite v2
    $tmpStale = tempnam(sys_get_temp_dir(), 'stale_');
    file_put_contents($tmpStale, 'Stale overwrite attempt');
    $staleRes = $owner->post("/projects/{$pid}/files/{$fid}/replace", [
        'expected_version_id' => $v1Id,
        'file' => new CURLFile($tmpStale, 'text/plain', 'readme.md'),
    ], true, true);
    @unlink($tmpStale);
    assertEq(302, $staleRes['status']);
    $afterStale = $pdo->query("SELECT current_version_id FROM files WHERE id = {$fid}")->fetch();
    assertEq($v2Id, (int)$afterStale['current_version_id'], 'Stale concurrent replacement must not overwrite v2');

    // Missing expected_version_id must be rejected
    $tmpNoVer = tempnam(sys_get_temp_dir(), 'nover_');
    file_put_contents($tmpNoVer, 'No version check attempt');
    $owner->post("/projects/{$pid}/files/{$fid}/replace", [
        'file' => new CURLFile($tmpNoVer, 'text/plain', 'readme.md'),
    ], true, true);
    @unlink($tmpNoVer);
    $afterNoVer = $pdo->query("SELECT current_version_id FROM files WHERE id = {$fid}")->fetch();
    assertEq($v2Id, (int)$afterNoVer['current_version_id'], 'Replacement without expected_version_id must be rejected');

    // Failed empty upload must not corrupt v2
    $tmpEmpty = tempnam(sys_get_temp_dir(), 'empty_');
    file_put_contents($tmpEmpty, '');
    $owner->post("/projects/{$pid}/files/{$fid}/replace", [
        'expected_version_id' => $v2Id,
        'file' => new CURLFile($tmpEmpty, 'text/plain', 'readme.md'),
    ], true, true);
    @unlink($tmpEmpty);
    assertEq($v2Content, $owner->get("/projects/{$pid}/files/{$fid}/download")['body']);

    // Restore v1 -> creates v3 with v1 bytes
    $rest = $owner->post("/projects/{$pid}/files/{$fid}/restore/{$v1Id}");
    assertEq(302, $rest['status']);

    $hist = $owner->get("/projects/{$pid}/files/{$fid}/history");
    assertEq(200, $hist['status']);
    assertTrue(strpos($hist['body'], 'Version 3') !== false);
    assertTrue(strpos($hist['body'], 'Version 2') !== false);
    assertTrue(strpos($hist['body'], 'Version 1') !== false);

    $dlV3 = $owner->get("/projects/{$pid}/files/{$fid}/download");
    assertTrue(strpos($dlV3['body'], 'Spec Version 1') !== false, 'Restored v3 must match v1 content');
});

// ------------------------------------------------------------
// PHASE 6: COLLABORATION AND RBAC
// ------------------------------------------------------------
echo "\nPHASE 6: Collaboration & RBAC\n";

runCase('Phase 6', 'Register Editor & Viewer, test hashed invites, duplicate/revoked/expired/email-mismatch/single-use', function() use ($owner, $editor, $viewer, $outsider, $pdo, &$state) {
    $pid = $state['project_id'];

    $editor->get('/register');
    $editor->post('/register', [
        'name' => 'Editor User',
        'email' => 'editor@test.local',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);

    $viewer->get('/register');
    $viewer->post('/register', [
        'name' => 'Viewer User',
        'email' => 'viewer@test.local',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ]);

    // Owner invites Editor
    $owner->get("/projects/{$pid}/collaborators");
    $owner->post("/projects/{$pid}/collaborators/invite", [
        'email' => 'editor@test.local',
        'role'  => 'editor',
    ]);
    $collabPage = $owner->get("/projects/{$pid}/collaborators");
    assertEq(200, $collabPage['status']);
    assertTrue(preg_match('#/invitations/([a-f0-9]{64})#', $collabPage['body'], $m) === 1, 'Expected single-display invite URL');
    $editorToken = $m[1];

    // Verify DB stores SHA-256 hash, not raw token
    $invRow = $pdo->query("SELECT * FROM invitations WHERE email = 'editor@test.local' AND project_id = {$pid}")->fetch();
    assertTrue($invRow['token'] !== $editorToken, 'DB must not store plaintext invitation token');
    assertEq(hash('sha256', $editorToken), $invRow['token']);

    // Duplicate pending invitation rejected
    $owner->post("/projects/{$pid}/collaborators/invite", [
        'email' => 'editor@test.local',
        'role'  => 'editor',
    ]);
    assertEq(1, (int)$pdo->query("SELECT COUNT(*) FROM invitations WHERE email = 'editor@test.local' AND project_id = {$pid}")->fetchColumn());

    // Viewer tries to accept Editor's invite -> email mismatch rejected
    $viewer->get("/invitations/{$editorToken}");
    $mismatchRes = $viewer->post("/invitations/{$editorToken}/accept");
    assertEq(302, $mismatchRes['status']);
    assertEq(403, $viewer->get("/projects/{$pid}/files")['status']);

    // Editor accepts invite -> granted access; second accept rejected (single-use)
    $editor->get("/invitations/{$editorToken}");
    $acc = $editor->post("/invitations/{$editorToken}/accept");
    assertEq(302, $acc['status']);
    assertEq("/projects/{$pid}/files", $acc['location']);
    assertEq(200, $editor->get("/projects/{$pid}/files")['status']);

    $editor->post("/invitations/{$editorToken}/accept");
    $acceptedCount = (int)$pdo->query("SELECT COUNT(*) FROM project_members WHERE project_id = {$pid}")->fetchColumn();
    assertEq(2, $acceptedCount);

    // Owner invites Outsider then revokes -> 410 Gone
    $owner->post("/projects/{$pid}/collaborators/invite", ['email' => 'outsider@test.local', 'role' => 'viewer']);
    $outCollab = $owner->get("/projects/{$pid}/collaborators");
    preg_match('#/invitations/([a-f0-9]{64})#', $outCollab['body'], $mOut);
    $outToken = $mOut[1];
    $outInvRow = $pdo->query("SELECT id FROM invitations WHERE email = 'outsider@test.local' AND project_id = {$pid}")->fetch();
    $owner->post("/projects/{$pid}/collaborators/invitations/{$outInvRow['id']}/revoke");
    assertEq(410, $outsider->get("/invitations/{$outToken}")['status']);
    $outsider->post("/invitations/{$outToken}/accept");
    assertEq(403, $outsider->get("/projects/{$pid}/files")['status']);

    // Owner invites Viewer, test expired invite rejection, then issue fresh invite & accept
    $owner->post("/projects/{$pid}/collaborators/invite", ['email' => 'viewer@test.local', 'role' => 'viewer']);
    $vCollab = $owner->get("/projects/{$pid}/collaborators");
    preg_match('#/invitations/([a-f0-9]{64})#', $vCollab['body'], $mV);
    $expiredToken = $mV[1];
    $pdo->prepare("UPDATE invitations SET expires_at = ? WHERE token = ?")
        ->execute([date('Y-m-d H:i:s', time() - 120), hash('sha256', $expiredToken)]);
    assertEq(410, $viewer->get("/invitations/{$expiredToken}")['status']);
    $viewer->post("/invitations/{$expiredToken}/accept");
    assertEq(403, $viewer->get("/projects/{$pid}/files")['status']);

    // Fresh viewer invite
    $owner->post("/projects/{$pid}/collaborators/invite", ['email' => 'viewer@test.local', 'role' => 'viewer']);
    $vCollab2 = $owner->get("/projects/{$pid}/collaborators");
    preg_match('#/invitations/([a-f0-9]{64})#', $vCollab2['body'], $mV2);
    $viewerToken = $mV2[1];
    $viewer->get("/invitations/{$viewerToken}");
    $viewer->post("/invitations/{$viewerToken}/accept");
    assertEq(200, $viewer->get("/projects/{$pid}/files")['status']);
});

runCase('Phase 6', 'Enforce Editor vs Viewer vs Owner permissions on direct HTTP requests and immediate revocation', function() use ($owner, $editor, $viewer, $pdo, &$state) {
    $pid = $state['project_id'];
    $fid = $state['spec_file_id'];
    $v1Id = $state['spec_v1_id'];

    // Viewer: read allowed, all mutations 403
    assertEq(200, $viewer->get("/projects/{$pid}/files")['status']);
    assertEq(200, $viewer->get("/projects/{$pid}/files/{$fid}/download")['status']);
    assertEq(200, $viewer->get("/projects/{$pid}/activity")['status']);
    assertEq(403, $viewer->post("/projects/{$pid}/files/create-folder", ['folder_name' => 'nope'])['status']);
    assertEq(403, $viewer->post("/projects/{$pid}/files/{$fid}/rename", ['new_name' => 'nope.md'])['status']);
    assertEq(403, $viewer->post("/projects/{$pid}/files/{$fid}/delete")['status']);
    assertEq(403, $viewer->post("/projects/{$pid}/files/{$fid}/restore/{$v1Id}")['status']);
    assertEq(403, $viewer->get("/projects/{$pid}/settings")['status']);
    assertEq(403, $viewer->post("/projects/{$pid}/collaborators/invite", ['email' => 'x@test.local', 'role' => 'viewer'])['status']);
    assertEq(403, $viewer->post("/projects/{$pid}/delete")['status']);

    // Editor: file mutations allowed, owner-only operations 403
    $edFolder = $editor->post("/projects/{$pid}/files/create-folder", ['parent_path' => '', 'folder_name' => 'editor_dir']);
    assertEq(302, $edFolder['status']);
    assertEq(403, $editor->get("/projects/{$pid}/settings")['status']);
    assertEq(403, $editor->post("/projects/{$pid}/update", ['name' => 'No'])['status']);
    assertEq(403, $editor->post("/projects/{$pid}/delete")['status']);
    assertEq(403, $editor->post("/projects/{$pid}/collaborators/invite", ['email' => 'x@test.local', 'role' => 'viewer'])['status']);

    // Owner removes Editor -> immediate 403 on next request
    $editorMember = $pdo->query("
        SELECT pm.id FROM project_members pm
        INNER JOIN users u ON u.id = pm.user_id
        WHERE pm.project_id = {$pid} AND u.email = 'editor@test.local'
    ")->fetch();
    $rem = $owner->post("/projects/{$pid}/collaborators/{$editorMember['id']}/remove");
    assertEq(302, $rem['status']);
    assertEq(403, $editor->get("/projects/{$pid}/files")['status']);
});

// ------------------------------------------------------------
// PHASE 7: SECURITY TESTING
// ------------------------------------------------------------
echo "\nPHASE 7: Security Testing\n";

runCase('Phase 7', 'SQLi payloads, IDOR across projects, path traversal, disguised PHP upload, and .env access', function() use ($owner, $outsider, $pdo, $storageDir, &$state) {
    $pid = $state['project_id'];
    $fid = $state['spec_file_id'];

    // Create a second project owned by Outsider to test cross-project IDOR
    $outsider->get('/projects/create');
    $resP2 = $outsider->post('/projects', ['name' => 'Outsider Project']);
    preg_match('#^/projects/(\d+)/files$#', $resP2['location'], $mP2);
    $outsiderPid = (int)$mP2[1];

    // Outsider tries accessing Owner's file ID under Outsider's own project ID -> 404
    assertEq(404, $outsider->get("/projects/{$outsiderPid}/files/{$fid}/download")['status']);
    assertEq(404, $outsider->get("/projects/{$outsiderPid}/files/{$fid}/preview")['status']);
    assertEq(404, $outsider->get("/projects/{$outsiderPid}/files/{$fid}/history")['status']);

    // SQLi payload in search and URL param
    $sqli = $owner->get("/projects/{$pid}/files?q=" . urlencode("' OR '1'='1"));
    assertEq(200, $sqli['status']);
    assertTrue(stripos($sqli['body'], 'SQLSTATE') === false, 'Must never leak SQL errors');

    // Disguised PHP upload (.png with PHP code) must be rejected
    $phpSpoof = tempnam(sys_get_temp_dir(), 'spoof_');
    file_put_contents($phpSpoof, "<?php echo 'PWNED'; ?>");
    $owner->get("/projects/{$pid}/files");
    $owner->post("/projects/{$pid}/files/upload", [
        'folder_path' => '',
        'file' => new CURLFile($phpSpoof, 'image/png', 'evil.png'),
    ], true, true);
    @unlink($phpSpoof);
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM files WHERE project_id = {$pid} AND filename = 'evil.png'")->fetchColumn());

    // Dangerous .phtml extension must be rejected
    $phtml = tempnam(sys_get_temp_dir(), 'phtml_');
    file_put_contents($phtml, "<?php phpinfo(); ?>");
    $owner->post("/projects/{$pid}/files/upload", [
        'folder_path' => '',
        'file' => new CURLFile($phtml, 'text/plain', 'shell.phtml'),
    ], true, true);
    @unlink($phtml);
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM files WHERE project_id = {$pid} AND filename = 'shell.phtml'")->fetchColumn());

    // Verify stored files on disk use 32-hex identifier (no .php extension) and are not reachable via HTTP
    $versions = $pdo->query("SELECT storage_path FROM file_versions")->fetchAll();
    foreach ($versions as $v) {
        assertTrue(preg_match('/^[a-f0-9]{32}$/', basename($v['storage_path'])) === 1, 'Storage filename must be 32-char hex');
        assertTrue(strpos(realpath($v['storage_path']), realpath($storageDir)) === 0, 'Payload must reside inside private storage dir');
    }

    // Direct access to .env or storage paths via HTTP must be denied (403 via Apache .htaccess or 404 via router)
    $envRes = $outsider->get('/.env');
    assertTrue(in_array($envRes['status'], [403, 404], true), 'Expected 403 or 404 for /.env');
    assertTrue(strpos($envRes['body'], 'DB_PASS') === false, '.env contents must never leak');
    assertEq(404, $outsider->get('/storage/files')['status']);

    // Malformed / SQLi project ID in URL must return 404, never 500
    assertEq(404, $owner->get('/projects/abc/files')['status']);
    assertEq(404, $owner->get('/projects/' . urlencode("1' OR '1'='1") . '/files')['status']);

    // PHP source file upload is stored as extensionless hex, escaped on preview, attachment on download (never executed)
    $phpSrc = tempnam(sys_get_temp_dir(), 'phpsrc_');
    file_put_contents($phpSrc, "<?php echo 'STATIC_CODE'; ?>");
    $owner->post("/projects/{$pid}/files/upload", [
        'folder_path' => '',
        'file' => new CURLFile($phpSrc, 'text/x-php', 'hello.php'),
    ], true, true);
    @unlink($phpSrc);
    $phpFileRow = $pdo->query("SELECT id, current_version_id FROM files WHERE project_id = {$pid} AND filename = 'hello.php' AND deleted_at IS NULL")->fetch();
    assertTrue(!empty($phpFileRow), 'Legitimate .php source collaboration file should upload cleanly');
    $phpVer = $pdo->query("SELECT storage_path FROM file_versions WHERE id = {$phpFileRow['current_version_id']}")->fetch();
    assertTrue(preg_match('/^[a-f0-9]{32}$/', basename($phpVer['storage_path'])) === 1);
    $phpPrev = $owner->get("/projects/{$pid}/files/{$phpFileRow['id']}/preview");
    assertEq(200, $phpPrev['status']);
    assertTrue(strpos($phpPrev['body'], '&lt;?php') !== false);
    $phpDl = $owner->get("/projects/{$pid}/files/{$phpFileRow['id']}/download");
    assertTrue(stripos($phpDl['headers']['content-disposition'] ?? '', 'attachment') !== false);
});

runCase('Phase 7', 'Purge script permanently deletes expired soft-deleted project DB rows and disk payloads', function() use ($owner, $pdo, $storageDir, $dbPort, $dbName, $dbUser, $dbPass) {
    $owner->get('/projects/create');
    $res = $owner->post('/projects', ['name' => 'To Purge']);
    preg_match('#^/projects/(\d+)/files$#', $res['location'], $m);
    $purgePid = (int)$m[1];

    $tmp = tempnam(sys_get_temp_dir(), 'prg_');
    file_put_contents($tmp, 'purge payload');
    $owner->post("/projects/{$purgePid}/files/upload", [
        'folder_path' => '',
        'file' => new CURLFile($tmp, 'text/plain', 'old.txt'),
    ], true, true);
    @unlink($tmp);

    $ver = $pdo->query("
        SELECT fv.storage_path FROM file_versions fv
        INNER JOIN files f ON f.id = fv.file_id
        WHERE f.project_id = {$purgePid}
    ")->fetch();
    assertTrue(file_exists($ver['storage_path']));

    // Soft-delete and backdate deleted_at to 31 days ago
    $owner->post("/projects/{$purgePid}/delete");
    $pdo->prepare("UPDATE projects SET deleted_at = ? WHERE id = ?")
        ->execute([date('Y-m-d H:i:s', strtotime('-31 days')), $purgePid]);

    // Execute actual bin/purge-deleted.php script against isolated test DB & storage
    $envScript = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'purge-deleted.php';
    $phpBin = PHP_BINARY;
    $cmd = sprintf(
        'cmd /c "set DB_HOST=127.0.0.1&& set DB_PORT=%s&& set DB_NAME=%s&& set DB_USER=%s&& set DB_PASS=%s&& set STORAGE_PATH=%s&& "%s" "%s""',
        $dbPort,
        $dbName,
        $dbUser,
        $dbPass,
        $storageDir,
        $phpBin,
        $envScript
    );
    $output = [];
    $exitCode = 0;
    exec($cmd, $output, $exitCode);
    assertEq(0, $exitCode, 'purge-deleted.php must exit 0: ' . implode("\n", $output));
    assertTrue(!file_exists($ver['storage_path']), 'Purged project file payload must be deleted from disk');
    assertEq(0, (int)$pdo->query("SELECT COUNT(*) FROM projects WHERE id = {$purgePid}")->fetchColumn(), 'Purged project row must be deleted from DB');
});

// Clean up disposable database & storage after run
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['file_conflicts', 'checkpoint_files', 'project_checkpoints', 'audit_events', 'file_versions', 'files', 'invitations', 'project_members', 'projects', 'rate_limits', 'users'] as $tbl) {
    $pdo->exec("TRUNCATE TABLE {$tbl}");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

// TRUNCATE resets AUTO_INCREMENT, so the next run reuses project ids: remove this
// run's payloads too, or they would appear as orphans in a reused project directory.
if (is_dir($storageDir)) {
    $leftovers = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($storageDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($leftovers as $item) {
        $item->isDir() ? @rmdir($item->getRealPath()) : @unlink($item->getRealPath());
    }
}

$passCount = count(array_filter($results, function($r) { return $r['status'] === 'PASS'; }));
$failCount = count(array_filter($results, function($r) { return $r['status'] === 'FAIL'; }));

echo "\n====================================================================\n";
echo " E2E Integration Summary: {$passCount} Passed, {$failCount} Failed\n";
echo "====================================================================\n";

exit($failCount > 0 ? 1 : 0);
