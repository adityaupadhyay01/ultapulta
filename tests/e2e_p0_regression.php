<?php
/**
 * Live HTTP regression tests for the 0.9 P0 fixes.
 *
 * Runs against a running test server (tests/http_router.php with VC_TEST_MODE=1)
 * and a DISPOSABLE MySQL/MariaDB database migrated with database/migrate.php.
 * It truncates rate_limits and creates users/projects; never point it at real data.
 *
 * Covers:
 *  - H1: a POST larger than post_max_size yields a clear "too large" message, not a CSRF 403
 *        (start the server with a small post_max_size, e.g. -d post_max_size=6M)
 *  - G3: uploads / folder creation into non-existent folders are rejected
 *  - G2: truly parallel first-time uploads / folder creations of the same name
 *        produce exactly one live item, contiguous versions and no orphan payloads
 *  - F1/I5: security events and upload problems are written to the JSON log
 *
 * Environment (same names as tests/e2e_http_test.php):
 *   VC_TEST_APP_URL, VC_TEST_DB_HOST, VC_TEST_DB_PORT, VC_TEST_DB_NAME,
 *   VC_TEST_DB_USER, VC_TEST_DB_PASS, VC_TEST_STORAGE_PATH,
 *   VC_TEST_LOG_PATH (the LOG_PATH the server writes to; log checks are skipped if unset)
 *
 * Usage: php tests/e2e_p0_regression.php
 */

// All timestamps are UTC (matches the application, see App\Core\Application)
date_default_timezone_set('UTC');

$baseUrl    = rtrim(getenv('VC_TEST_APP_URL') ?: 'http://127.0.0.1:8899', '/');
$dbHost     = getenv('VC_TEST_DB_HOST') ?: '127.0.0.1';
$dbPort     = getenv('VC_TEST_DB_PORT') ?: '3307';
$dbName     = getenv('VC_TEST_DB_NAME') ?: 'project_workspace';
$dbUser     = getenv('VC_TEST_DB_USER') ?: 'root';
$dbPass     = getenv('VC_TEST_DB_PASS') !== false ? getenv('VC_TEST_DB_PASS') : '';
$storageDir = getenv('VC_TEST_STORAGE_PATH') ?: '';
$logPath    = getenv('VC_TEST_LOG_PATH') ?: '';

$pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('TRUNCATE TABLE rate_limits');

// Payloads that already exist before this run (a disposable DB may have been reset while
// storage was not, so a reused project directory can contain older files).
$preexistingPayloads = [];
if ($storageDir !== '' && is_dir($storageDir)) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storageDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $item) {
        if ($item->isFile()) {
            $preexistingPayloads[$item->getFilename()] = true;
        }
    }
}

$passed = 0;
$failed = 0;
$tempFiles = [];

function check($description, callable $fn)
{
    global $passed, $failed;
    try {
        $fn();
        echo "  [PASS] {$description}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  [FAIL] {$description}\n         " . $e->getMessage() . "\n";
        $failed++;
    }
}

function ensure($condition, $message)
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function tempPayload($content)
{
    global $tempFiles;
    $path = tempnam(sys_get_temp_dir(), 'p0_');
    file_put_contents($path, $content);
    $tempFiles[] = $path;
    return $path;
}

/**
 * Minimal cookie-aware HTTP client (one session per instance).
 */
class Client
{
    public $baseUrl;
    public $jar;

    public function __construct($baseUrl)
    {
        $this->baseUrl = $baseUrl;
        $this->jar = tempnam(sys_get_temp_dir(), 'p0_jar_');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    public function handle($method, $path, $fields = null, $multipart = false)
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 60,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $fields : http_build_query($fields ?: []));
        }
        return $ch;
    }

    public static function parse($ch, $raw)
    {
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headers = substr((string)$raw, 0, $headerSize);
        $location = null;
        if (preg_match('/^Location:\s*(\S+)/mi', $headers, $m)) {
            $location = $m[1];
        }
        return [
            'status'   => curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'location' => $location,
            'body'     => substr((string)$raw, $headerSize),
        ];
    }

    public function request($method, $path, $fields = null, $multipart = false)
    {
        $ch = $this->handle($method, $path, $fields, $multipart);
        $raw = curl_exec($ch);
        $res = self::parse($ch, $raw);
        curl_close($ch);
        return $res;
    }

    public function csrf($path)
    {
        $res = $this->request('GET', $path);
        ensure(preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $res['body'], $m) === 1, "No CSRF token on {$path}");
        return $m[1];
    }

    /** Follow one redirect and return the page body (to read flash messages). */
    public function landing($res)
    {
        if (empty($res['location'])) {
            return $res['body'];
        }
        $path = preg_replace('#^https?://[^/]+#', '', $res['location']);
        return $this->request('GET', $path)['body'];
    }
}

function login(Client $c, $email, $password)
{
    $token = $c->csrf('/login');
    $res = $c->request('POST', '/login', ['_csrf_token' => $token, 'email' => $email, 'password' => $password]);
    ensure($res['status'] === 302 && strpos((string)$res['location'], '/login') === false, "Login failed for {$email}");
}

/**
 * Fire requests truly in parallel, one per client (each client has its own session,
 * so PHP's per-session file lock does not serialize them).
 *
 * @param array $jobs list of [Client, path, fields]
 * @return array responses
 */
function parallelPosts(array $jobs)
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($jobs as $i => $job) {
        list($client, $path, $fields) = $job;
        $handles[$i] = $client->handle('POST', $path, $fields, true);
        curl_multi_add_handle($mh, $handles[$i]);
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $i => $ch) {
        $results[$i] = Client::parse($ch, curl_multi_getcontent($ch));
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
}

echo "====================================================================\n";
echo " P0 Regression (live HTTP + MySQL)\n";
echo "====================================================================\n";

// ---------------------------------------------------------------- setup
$suffix = bin2hex(random_bytes(3));
$email = "p0owner_{$suffix}@example.com";
$password = 'Password-' . $suffix;

$owner = new Client($baseUrl);
$token = $owner->csrf('/register');
$reg = $owner->request('POST', '/register', [
    '_csrf_token' => $token, 'name' => 'P0 Owner', 'email' => $email,
    'password' => $password, 'password_confirmation' => $password,
]);
ensure($reg['status'] === 302, 'Registration failed');

$token = $owner->csrf('/projects/create');
$created = $owner->request('POST', '/projects', ['_csrf_token' => $token, 'name' => "P0 {$suffix}", 'description' => '']);
ensure(preg_match('#/projects/(\d+)/files#', (string)$created['location'], $m) === 1, 'Project creation failed');
$pid = (int)$m[1];
$filesUrl = "/projects/{$pid}/files";

$liveCount = function ($folder, $name) use ($pdo, $pid) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM files WHERE project_id = ? AND folder_path = ? AND filename = ? AND deleted_at IS NULL');
    $stmt->execute([$pid, $folder, $name]);
    return (int)$stmt->fetchColumn();
};

// ---------------------------------------------------------------- H1
echo "\nH1: Oversized uploads\n";
check('POST above post_max_size returns a clear "too large" message (not CSRF 403) and saves nothing', function () use ($owner, $filesUrl, $pid, $pdo) {
    $postMax = ini_get('post_max_size'); // informational only; the server's limit is what matters
    $token = $owner->csrf($filesUrl);
    $big = tempPayload(str_repeat('A', 7 * 1024 * 1024)); // server started with post_max_size=6M
    $res = $owner->request('POST', "/projects/{$pid}/files/upload", [
        '_csrf_token' => $token, 'folder_path' => '', 'file' => new CURLFile($big, 'text/plain', 'big.txt'),
    ], true);
    ensure($res['status'] !== 403 && $res['status'] !== 419, 'Oversized POST must not be reported as a CSRF failure (got ' . $res['status'] . ')');
    ensure($res['status'] === 302, "Expected redirect, got {$res['status']}");
    $page = $owner->landing($res);
    ensure(strpos($page, 'larger than the maximum upload size') !== false, 'Expected "larger than the maximum upload size" flash');
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM files WHERE project_id = ? AND filename = 'big.txt'");
    $stmt->execute([$pid]);
    ensure((int)$stmt->fetchColumn() === 0, 'Nothing should be saved');
});

check('Upload form shows the effective limit (min of app and php.ini limits)', function () use ($owner, $filesUrl) {
    $page = $owner->request('GET', $filesUrl)['body'];
    ensure(preg_match('/Up to ([0-9.]+ [KMG]?B) per file/', $page, $m) === 1, 'Max size label missing');
    ensure($m[1] === '4 MB', "Expected effective limit '4 MB' (upload_max_filesize=4M), got '{$m[1]}'");
    ensure(strpos($page, 'data-max-bytes="4194304"') !== false, 'data-max-bytes attribute missing or wrong');
});

// ---------------------------------------------------------------- G3
echo "\nG3: Folder existence\n";
check('Upload into a non-existent folder is rejected and creates nothing', function () use ($owner, $filesUrl, $pid, $pdo) {
    $token = $owner->csrf($filesUrl);
    $res = $owner->request('POST', "/projects/{$pid}/files/upload", [
        '_csrf_token' => $token, 'folder_path' => 'ghost/deeper',
        'file' => new CURLFile(tempPayload('orphan attempt'), 'text/plain', 'orphan.txt'),
    ], true);
    $page = $owner->landing($res);
    ensure(strpos($page, 'destination folder no longer exists') !== false, 'Expected folder-missing flash');
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM files WHERE project_id = ? AND folder_path LIKE 'ghost%'");
    $stmt->execute([$pid]);
    ensure((int)$stmt->fetchColumn() === 0, 'No rows may be created under a missing folder');
});

check('Creating a folder inside a non-existent parent is rejected', function () use ($owner, $filesUrl, $pid, $pdo) {
    $token = $owner->csrf($filesUrl);
    $res = $owner->request('POST', "/projects/{$pid}/files/create-folder", [
        '_csrf_token' => $token, 'parent_path' => 'ghost', 'folder_name' => 'child',
    ]);
    $page = $owner->landing($res);
    ensure(strpos($page, 'parent folder no longer exists') !== false, 'Expected parent-missing flash');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM files WHERE project_id = {$pid} AND filename = 'child'")->fetchColumn() === 0, 'Folder must not be created');
});

check('Normal nested folder creation and upload still work', function () use ($owner, $filesUrl, $pid, $liveCount) {
    $token = $owner->csrf($filesUrl);
    $owner->request('POST', "/projects/{$pid}/files/create-folder", ['_csrf_token' => $token, 'parent_path' => '', 'folder_name' => 'docs']);
    $owner->request('POST', "/projects/{$pid}/files/create-folder", ['_csrf_token' => $token, 'parent_path' => 'docs', 'folder_name' => 'specs']);
    $res = $owner->request('POST', "/projects/{$pid}/files/upload", [
        '_csrf_token' => $token, 'folder_path' => 'docs/specs',
        'file' => new CURLFile(tempPayload('spec v1'), 'text/plain', 'spec.txt'),
    ], true);
    ensure(strpos($owner->landing($res), 'uploaded successfully') !== false, 'Upload into existing nested folder failed');
    ensure($liveCount('docs/specs', 'spec.txt') === 1, 'spec.txt row missing');
});

// ---------------------------------------------------------------- G2
echo "\nG2: Concurrent same-name operations (parallel sessions)\n";
$parallel = 8;
$sessions = [];
for ($i = 0; $i < $parallel; $i++) {
    $c = new Client($baseUrl);
    login($c, $email, $password);
    $sessions[] = [$c, $c->csrf($filesUrl)];
}

check("{$parallel} parallel first-time uploads of the same name leave exactly one live file with contiguous versions", function () use ($sessions, $pid, $pdo, $liveCount) {
    $jobs = [];
    foreach ($sessions as $i => $s) {
        $jobs[] = [$s[0], "/projects/{$pid}/files/upload", [
            '_csrf_token' => $s[1], 'folder_path' => '',
            'file' => new CURLFile(tempPayload("race payload {$i}"), 'text/plain', 'race.txt'),
        ]];
    }
    $parallel = count($jobs);
    $results = parallelPosts($jobs);
    foreach ($results as $r) {
        ensure($r['status'] === 302, "Every request must end in a redirect, got {$r['status']}");
    }

    ensure($liveCount('', 'race.txt') === 1, 'Expected exactly one live race.txt, found ' . $liveCount('', 'race.txt'));

    $fileId = (int)$pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND filename = 'race.txt' AND deleted_at IS NULL")->fetchColumn();
    $nums = $pdo->query("SELECT version_number FROM file_versions WHERE file_id = {$fileId} ORDER BY version_number")->fetchAll(PDO::FETCH_COLUMN);
    $nums = array_map('intval', $nums);
    ensure($nums === range(1, count($nums)), 'Version numbers must be contiguous from 1: ' . implode(',', $nums));
    echo "         ({$parallel} requests -> " . count($nums) . " version(s); the rest were told to retry)\n";
});

check("{$parallel} parallel creations of the same folder name leave exactly one live folder", function () use ($sessions, $pid, $liveCount) {
    $jobs = [];
    foreach ($sessions as $s) {
        $jobs[] = [$s[0], "/projects/{$pid}/files/create-folder", ['_csrf_token' => $s[1], 'parent_path' => '', 'folder_name' => 'shared']];
    }
    foreach (parallelPosts($jobs) as $r) {
        ensure($r['status'] === 302, "Every request must end in a redirect, got {$r['status']}");
    }
    ensure($liveCount('', 'shared') === 1, 'Expected exactly one live folder "shared", found ' . $liveCount('', 'shared'));
});

check('No orphan payloads: every stored file has a version row, and vice versa', function () use ($pdo, $pid, $storageDir, $preexistingPayloads) {
    if ($storageDir === '') {
        throw new \RuntimeException('VC_TEST_STORAGE_PATH not set');
    }
    $dir = rtrim($storageDir, '/\\') . DIRECTORY_SEPARATOR . $pid;
    // Only payloads written during this run (see $preexistingPayloads)
    $onDisk = [];
    foreach (is_dir($dir) ? array_diff(scandir($dir), ['.', '..']) : [] as $name) {
        if (!isset($preexistingPayloads[$name])) {
            $onDisk[] = $name;
        }
    }
    $inDb = $pdo->query("SELECT fv.storage_path FROM file_versions fv JOIN files f ON f.id = fv.file_id WHERE f.project_id = {$pid}")->fetchAll(PDO::FETCH_COLUMN);
    $inDb = array_map('basename', array_map(function ($p) { return str_replace('\\', '/', $p); }, $inDb));
    sort($onDisk);
    sort($inDb);
    ensure($onDisk === $inDb, 'Disk payloads (' . count($onDisk) . ') and version rows (' . count($inDb) . ') differ');
});

check('Uploading the same name again (sequentially) adds a version to the existing file', function () use ($owner, $filesUrl, $pid, $liveCount) {
    $token = $owner->csrf($filesUrl);
    $res = $owner->request('POST', "/projects/{$pid}/files/upload", [
        '_csrf_token' => $token, 'folder_path' => '',
        'file' => new CURLFile(tempPayload('sequential follow-up'), 'text/plain', 'race.txt'),
    ], true);
    ensure(strpos($owner->landing($res), 'uploaded successfully') !== false, 'Sequential re-upload should succeed');
    ensure($liveCount('', 'race.txt') === 1, 'Still exactly one live race.txt');
});

check('Renaming onto an existing name (different case) is rejected', function () use ($owner, $filesUrl, $pid, $pdo) {
    $token = $owner->csrf($filesUrl);
    $owner->request('POST', "/projects/{$pid}/files/upload", [
        '_csrf_token' => $token, 'folder_path' => '',
        'file' => new CURLFile(tempPayload('other'), 'text/plain', 'other.txt'),
    ], true);
    $otherId = (int)$pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND filename = 'other.txt' AND deleted_at IS NULL")->fetchColumn();
    $res = $owner->request('POST', "/projects/{$pid}/files/{$otherId}/rename", ['_csrf_token' => $token, 'new_name' => 'RACE.txt']);
    ensure(strpos($owner->landing($res), 'already exists') !== false, 'Expected duplicate-name message');
    ensure((string)$pdo->query("SELECT filename FROM files WHERE id = {$otherId}")->fetchColumn() === 'other.txt', 'Name must be unchanged');
});

// ---------------------------------------------------------------- F1 / I5
echo "\nF1/I5: Logging\n";
check('Security events and upload problems are written as JSON lines without secrets', function () use ($baseUrl, $logPath, $email) {
    if ($logPath === '' || !file_exists($logPath)) {
        throw new \RuntimeException('VC_TEST_LOG_PATH not set or log file missing');
    }

    // Trigger a CSRF failure and a failed login
    $anon = new Client($baseUrl);
    $anon->request('POST', '/login', ['email' => $email, 'password' => 'nope']);
    $token = $anon->csrf('/login');
    $anon->request('POST', '/login', ['_csrf_token' => $token, 'email' => $email, 'password' => 'wrong-password']);

    $lines = file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $events = [];
    foreach ($lines as $line) {
        $rec = json_decode($line, true);
        ensure(is_array($rec) && isset($rec['msg'], $rec['level'], $rec['request_id']), 'Every log line must be a JSON record');
        $events[$rec['msg']] = true;
        ensure(strpos($line, 'wrong-password') === false, 'Passwords must never appear in logs');
    }
    foreach (['security.csrf_failed', 'security.login_failed', 'upload.post_too_large'] as $expected) {
        ensure(isset($events[$expected]), "Missing log event {$expected}");
    }
});

foreach ($tempFiles as $f) {
    @unlink($f);
}

echo "\n====================================================================\n";
echo " P0 Regression Summary: {$passed} Passed, {$failed} Failed\n";
echo "====================================================================\n";
exit($failed > 0 ? 1 : 0);
