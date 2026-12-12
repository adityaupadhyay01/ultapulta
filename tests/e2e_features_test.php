<?php
/**
 * Live HTTP tests for the 1.0 features and their authorization rules.
 *
 * Runs against a test server (tests/http_router.php with VC_TEST_MODE=1) and a
 * DISPOSABLE database migrated with database/migrate.php. It truncates
 * rate_limits and creates users/projects; never point it at real data.
 *
 * Covers: security headers, multi-file and folder upload (form and AJAX),
 * JSON error responses, identical-content skip, extensionless/dotfiles,
 * version notes, safe replacement, download names after rename, invitations
 * for unregistered users (incl. the accept-form token), login-throttle bypass,
 * Trash (restore, permanent delete), checkpoints, activity, storage usage, and
 * an authorization matrix for every new route.
 *
 * Environment: VC_TEST_APP_URL, VC_TEST_DB_HOST, VC_TEST_DB_PORT, VC_TEST_DB_NAME,
 *              VC_TEST_DB_USER, VC_TEST_DB_PASS, VC_TEST_STORAGE_PATH
 * Usage: php -d extension=zip tests/e2e_features_test.php
 */

// All timestamps are UTC (matches the application)
date_default_timezone_set('UTC');

$baseUrl    = rtrim(getenv('VC_TEST_APP_URL') ?: 'http://127.0.0.1:8899', '/');
$dbHost     = getenv('VC_TEST_DB_HOST') ?: '127.0.0.1';
$dbPort     = getenv('VC_TEST_DB_PORT') ?: '3307';
$dbName     = getenv('VC_TEST_DB_NAME') ?: 'project_workspace';
$dbUser     = getenv('VC_TEST_DB_USER') ?: 'root';
$dbPass     = getenv('VC_TEST_DB_PASS') !== false ? getenv('VC_TEST_DB_PASS') : '';
$storageDir = getenv('VC_TEST_STORAGE_PATH') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_http_test_storage';

$pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("SET time_zone = '+00:00'");
$pdo->exec('TRUNCATE TABLE rate_limits');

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

function payload($content)
{
    global $tempFiles;
    $path = tempnam(sys_get_temp_dir(), 'vcf_');
    file_put_contents($path, $content);
    $tempFiles[] = $path;
    return $path;
}

class Client
{
    public $base;
    public $jar;
    public $csrf = '';

    public function __construct($base)
    {
        $this->base = $base;
        $this->jar = tempnam(sys_get_temp_dir(), 'vcf_jar_');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /**
     * @return array{status:int, location:?string, headers:string, body:string, json:?array}
     */
    public function request($method, $path, $fields = null, $multipart = false, $ajax = false, $withCsrf = true)
    {
        $ch = curl_init($this->base . $path);
        $headers = [];
        if ($ajax) {
            $headers[] = 'X-Requested-With: XMLHttpRequest';
            $headers[] = 'Accept: application/json';
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 60,
        ]);
        if ($method === 'POST') {
            $fields = $fields ?: [];
            if ($withCsrf && !isset($fields['_csrf_token'])) {
                $fields['_csrf_token'] = $this->csrf;
            }
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $fields : http_build_query($fields));
        }
        $raw = (string)curl_exec($ch);
        $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $head = substr($raw, 0, $size);
        $body = substr($raw, $size);
        $location = preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? preg_replace('#^https?://[^/]+#', '', $m[1]) : null;

        if (preg_match('/name="_csrf_token" value="([a-f0-9]{64})"/', $body, $t)) {
            $this->csrf = $t[1];
        }

        return ['status' => $status, 'location' => $location, 'headers' => $head, 'body' => $body, 'json' => json_decode($body, true)];
    }

    public function get($path)
    {
        return $this->request('GET', $path);
    }

    public function post($path, $fields = [], $multipart = false, $ajax = false)
    {
        return $this->request('POST', $path, $fields, $multipart, $ajax);
    }

    /** Follow one redirect and return the landing page body (reads flash messages). */
    public function land($res)
    {
        return $res['location'] ? $this->get($res['location'])['body'] : $res['body'];
    }

    public function register($name, $email, $password)
    {
        $this->get('/register');
        return $this->post('/register', ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $password]);
    }

    public function login($email, $password)
    {
        $this->get('/login');
        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }
}

function fileRow($pdo, $pid, $folder, $name)
{
    $stmt = $pdo->prepare('SELECT * FROM files WHERE project_id = ? AND folder_path = ? AND filename = ? AND deleted_at IS NULL');
    $stmt->execute([$pid, $folder, $name]);
    return $stmt->fetch() ?: null;
}

function inviteToken(Client $owner, $pid)
{
    $page = $owner->get("/projects/{$pid}/collaborators");
    ensure(preg_match('#/invitations/([a-f0-9]{64})#', $page['body'], $m) === 1, 'Invitation link not shown');
    return $m[1];
}

echo "====================================================================\n";
echo " 1.0 Feature E2E (live HTTP + MySQL)\n";
echo "====================================================================\n";

$sfx = bin2hex(random_bytes(3));
$pw = 'Password-' . $sfx;
$emails = [
    'owner'    => "f_owner_{$sfx}@example.com",
    'editor'   => "f_editor_{$sfx}@example.com",
    'viewer'   => "f_viewer_{$sfx}@example.com",
    'outsider' => "f_outsider_{$sfx}@example.com",
    'newbie'   => "f_newbie_{$sfx}@example.com",
];

$owner = new Client($baseUrl);
$editor = new Client($baseUrl);
$viewer = new Client($baseUrl);
$outsider = new Client($baseUrl);
$owner->register('Fiona Owner', $emails['owner'], $pw);
$editor->register('Eddie Editor', $emails['editor'], $pw);
$viewer->register('Vera Viewer', $emails['viewer'], $pw);
$outsider->register('Otto Outsider', $emails['outsider'], $pw);
$pdo->exec('TRUNCATE TABLE rate_limits');

$owner->get('/projects/create');
$created = $owner->post('/projects', ['name' => "Features {$sfx}", 'description' => 'E2E']);
ensure(preg_match('#/projects/(\d+)/files#', (string)$created['location'], $m) === 1, 'Project creation failed');
$pid = (int)$m[1];
$owner->get("/projects/{$pid}/files");

// Editor and viewer join through invitations (exercises the full UI flow)
foreach (['editor' => $editor, 'viewer' => $viewer] as $role => $client) {
    $owner->post("/projects/{$pid}/collaborators/invite", ['email' => $emails[$role], 'role' => $role]);
    $token = inviteToken($owner, $pid);
    $client->get("/invitations/{$token}");
    $client->post("/invitations/{$token}/accept");
}

echo "\nHardening\n";
check('Dynamic pages send CSP, X-Frame-Options and nosniff headers', function () use ($owner, $pid) {
    $res = $owner->get("/projects/{$pid}/files");
    ensure(stripos($res['headers'], "Content-Security-Policy: default-src 'self'") !== false, 'CSP missing');
    ensure(stripos($res['headers'], 'X-Frame-Options: SAMEORIGIN') !== false, 'X-Frame-Options missing');
    ensure(stripos($res['headers'], 'X-Content-Type-Options: nosniff') !== false, 'nosniff missing');

    // HEAD is answered like GET (uptime monitors use it)
    $ch = curl_init($GLOBALS['baseUrl'] . '/login');
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    $headStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    ensure($headStatus === 200, "HEAD /login expected 200, got {$headStatus}");

    // Every error shows the same standalone error page
    $missing = $owner->get('/no-such-page');
    ensure($missing['status'] === 404 && strpos($missing['body'], '<h1>Khel khatam</h1>') !== false, 'Error page expected');
    ensure(strpos($missing['body'], 'Khel khatam hua.') !== false && strpos($missing['body'], 'Error aa gaya.') !== false, 'Error page text');
    ensure(strpos($missing['body'], 'navbar') === false, 'Error page has no site layout');
});

check('Login throttle cannot be reset by logging into your own account', function () use ($baseUrl, $emails, $pw, $pdo) {
    $attacker = new Client($baseUrl);
    for ($i = 0; $i < 4; $i++) {
        $attacker->login($emails['owner'], 'wrong-' . $i);
    }
    $attacker->login($emails['outsider'], $pw);         // attacker's "own" account succeeds (same IP)
    $again = new Client($baseUrl);                     // fresh session, same IP
    $again->login($emails['owner'], 'wrong-again');    // 5th failure for the victim
    $res = $again->login($emails['owner'], $pw);       // correct password, still throttled
    ensure($res['location'] === '/login', 'Victim account must remain throttled');
    ensure(strpos($again->land($res), 'Too many failed sign-in attempts') !== false, 'Throttle message expected');
    $pdo->exec('TRUNCATE TABLE rate_limits');
});

echo "\nUploads\n";
check('Multiple files in one normal form POST (no JavaScript)', function () use ($editor, $pid, $pdo) {
    $res = $editor->post("/projects/{$pid}/files/upload", [
        'folder_path' => '',
        'note'        => 'Initial import',
        'files[0]'    => new CURLFile(payload('alpha'), 'text/plain', 'alpha.txt'),
        'files[1]'    => new CURLFile(payload('beta'), 'text/plain', 'beta.txt'),
        'files[2]'    => new CURLFile(payload('gamma'), 'text/plain', 'gamma.txt'),
    ], true);
    ensure($res['status'] === 302, 'Expected redirect');
    ensure(strpos($editor->land($res), 'Uploaded 3 of 3 files') !== false, 'Expected summary flash');
    foreach (['alpha.txt', 'beta.txt', 'gamma.txt'] as $name) {
        ensure(fileRow($pdo, $pid, '', $name) !== null, "{$name} missing");
    }
});

check('Folder upload via AJAX keeps nested paths and returns per-file JSON results', function () use ($editor, $pid, $pdo) {
    $res = $editor->post("/projects/{$pid}/files/upload", [
        'folder_path' => '',
        'files[0]'    => new CURLFile(payload('body{}'), 'text/css', 'main.css'),
        'paths[0]'    => 'site/css/main.css',
        'files[1]'    => new CURLFile(payload('<h1>Hi</h1>'), 'text/html', 'index.html'),
        'paths[1]'    => 'site/index.html',
        'files[2]'    => new CURLFile(payload("all:\n\ttrue\n"), 'text/plain', 'Makefile'),
        'paths[2]'    => 'site/Makefile',
        'files[3]'    => new CURLFile(payload("vendor/\n"), 'text/plain', '.gitignore'),
        'paths[3]'    => 'site/.gitignore',
        'files[4]'    => new CURLFile(payload("Deny from all\n"), 'text/plain', '.htaccess'),
        'paths[4]'    => 'site/.htaccess',
    ], true, true);
    ensure($res['status'] === 200 && is_array($res['json']), 'Expected JSON 200, got ' . $res['status']);
    $statuses = array_column($res['json']['results'], 'status', 'name');
    ensure($statuses['site/css/main.css'] === 'created' && $statuses['site/index.html'] === 'created', 'Nested files created');
    ensure($statuses['site/Makefile'] === 'created' && $statuses['site/.gitignore'] === 'created', 'Extensionless and dotfiles accepted');
    ensure($statuses['site/.htaccess'] === 'failed', '.htaccess must be rejected');
    ensure($res['json']['ok'] === false, 'ok=false when any file failed');
    ensure(fileRow($pdo, $pid, 'site/css', 'main.css') !== null, 'site/css/main.css row missing');
    ensure(fileRow($pdo, $pid, 'site', 'css') !== null && (int)fileRow($pdo, $pid, 'site', 'css')['is_folder'] === 1, 'Folder site/css created');
});

check('Identical re-upload (e.g. double submit) creates no new version', function () use ($editor, $pid, $pdo) {
    $before = (int)$pdo->query("SELECT COUNT(*) FROM file_versions")->fetchColumn();
    $res = $editor->post("/projects/{$pid}/files/upload", [
        'folder_path' => '', 'files[0]' => new CURLFile(payload('alpha'), 'text/plain', 'alpha.txt'),
    ], true, true);
    ensure($res['json']['results'][0]['status'] === 'unchanged', 'Expected unchanged');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM file_versions")->fetchColumn() === $before, 'No version row added');
});

check('AJAX errors come back as JSON: expired CSRF token (419) and expired session (401)', function () use ($editor, $baseUrl, $pid) {
    $res = $editor->request('POST', "/projects/{$pid}/files/upload", ['_csrf_token' => str_repeat('0', 64), 'folder_path' => ''], false, true);
    ensure($res['status'] === 419 && isset($res['json']['error']), 'Expected JSON 419');
    $anon = new Client($baseUrl);
    $res2 = $anon->request('POST', "/projects/{$pid}/files/upload", ['folder_path' => ''], false, true, false);
    ensure($res2['status'] === 401 && ($res2['json']['redirect'] ?? '') === '/login', 'Expected JSON 401 with login redirect');
});

echo "\nVersion notes, replacement and download names\n";
check('Notes are stored per version and shown in history; replace requires the same type', function () use ($editor, $pid, $pdo) {
    $file = fileRow($pdo, $pid, '', 'beta.txt');
    $res = $editor->post("/projects/{$pid}/files/{$file['id']}/replace", [
        'expected_version_id' => $file['current_version_id'],
        'note'                => 'Improved API response handling',
        'file'                => new CURLFile(payload('beta v2'), 'text/plain', 'beta.txt'),
    ], true, true);
    ensure($res['status'] === 200 && $res['json']['ok'] === true, 'Replace via AJAX failed');

    $history = $editor->get("/projects/{$pid}/files/{$file['id']}/history")['body'];
    ensure(strpos($history, 'Improved API response handling') !== false, 'Replace note missing from history');
    ensure(strpos($history, 'Initial import') !== false, 'Upload note missing from history');

    $fresh = fileRow($pdo, $pid, '', 'beta.txt');
    $wrongType = $editor->post("/projects/{$pid}/files/{$file['id']}/replace", [
        'expected_version_id' => $fresh['current_version_id'],
        'file'                => new CURLFile(payload('%PDF-1.4 fake'), 'application/pdf', 'beta.pdf'),
    ], true, true);
    ensure($wrongType['status'] === 422 && strpos($wrongType['json']['message'], 'same type') !== false, 'Type change must be refused');
});

check('Downloads use the current name after a rename; old versions are named <name>-vN', function () use ($editor, $pid, $pdo) {
    $file = fileRow($pdo, $pid, '', 'beta.txt');
    $editor->post("/projects/{$pid}/files/{$file['id']}/rename", ['new_name' => 'renamed.txt']);
    $dl = $editor->get("/projects/{$pid}/files/{$file['id']}/download");
    ensure(strpos($dl['headers'], 'filename="renamed.txt"') !== false, 'Current download must use the new name');
    $v1 = $pdo->query("SELECT id FROM file_versions WHERE file_id = {$file['id']} AND version_number = 1")->fetchColumn();
    $old = $editor->get("/projects/{$pid}/files/{$file['id']}/versions/{$v1}/download");
    ensure(strpos($old['headers'], 'filename="renamed-v1.txt"') !== false, 'Version download name wrong');
    ensure($old['body'] === 'beta', 'Version 1 bytes wrong');
});

echo "\nInvitations\n";
check('An unregistered invitee registers from the link and accepts through the page form', function () use ($owner, $baseUrl, $pid, $emails, $pw, $pdo) {
    $owner->post("/projects/{$pid}/collaborators/invite", ['email' => $emails['newbie'], 'role' => 'viewer']);
    $token = inviteToken($owner, $pid);

    $guest = new Client($baseUrl);
    $landing = $guest->get("/invitations/{$token}");
    ensure($landing['status'] === 200 && strpos($landing['body'], 'Create account to accept') !== false, 'Guest invitation page expected');

    $form = $guest->get('/register');
    ensure(strpos($form['body'], 'value="' . $emails['newbie'] . '"') !== false, 'Invited email should be pre-filled');

    $reg = $guest->post('/register', ['name' => 'Nina Newbie', 'email' => $emails['newbie'], 'password' => $pw, 'password_confirmation' => $pw]);
    ensure($reg['location'] === '/invitations/' . $token, 'Registration must return to the invitation, got ' . $reg['location']);

    // Use the form action from the page (this is what a browser does)
    $page = $guest->get($reg['location'])['body'];
    ensure(preg_match('#action="(/invitations/[a-f0-9]{64}/accept)"#', $page, $m) === 1, 'Accept form missing');
    ensure($m[1] === "/invitations/{$token}/accept", 'Accept form must post the raw token');
    $acc = $guest->post($m[1]);
    ensure($acc['location'] === "/projects/{$pid}/files", 'Accept should open the project');
    ensure($guest->get("/projects/{$pid}/files")['status'] === 200, 'Invitee has access');

    $again = $guest->post("/invitations/{$token}/accept");
    ensure($again['location'] === '/projects', 'Second use must be rejected');
    $pdo->exec('TRUNCATE TABLE rate_limits');
});

check('Another signed-in account cannot accept; a regenerated link replaces the old one', function () use ($owner, $outsider, $pid, $pdo) {
    $owner->post("/projects/{$pid}/collaborators/invite", ['email' => 'someone-else@example.com', 'role' => 'editor']);
    $old = inviteToken($owner, $pid);
    $outsider->get("/invitations/{$old}");
    $outsider->post("/invitations/{$old}/accept");
    ensure($outsider->get("/projects/{$pid}/files")['status'] === 403, 'Mismatched account must not gain access');

    $invId = (int)$pdo->query("SELECT id FROM invitations WHERE email = 'someone-else@example.com' AND project_id = {$pid}")->fetchColumn();
    $owner->get("/projects/{$pid}/collaborators");
    $owner->post("/projects/{$pid}/collaborators/invitations/{$invId}/regenerate");
    $new = inviteToken($owner, $pid);
    ensure($new !== $old, 'A new token is issued');
    ensure($outsider->get("/invitations/{$old}")['status'] === 404, 'Old link must stop working');
    ensure($outsider->get("/invitations/{$new}")['status'] === 200, 'New link works');
});

echo "\nTrash\n";
check('Deleting a folder moves it to Trash; editors restore it with history intact', function () use ($editor, $viewer, $pid, $pdo) {
    $site = fileRow($pdo, $pid, '', 'site');
    $css = fileRow($pdo, $pid, 'site/css', 'main.css');
    $editor->post("/projects/{$pid}/files/{$site['id']}/delete");
    ensure(fileRow($pdo, $pid, 'site/css', 'main.css') === null, 'Contents hidden after delete');

    $trash = $editor->get("/projects/{$pid}/trash");
    ensure($trash['status'] === 200 && strpos($trash['body'], 'contains') !== false, 'Trash lists the folder');
    ensure($viewer->get("/projects/{$pid}/trash")['status'] === 403, 'Viewers cannot open Trash');

    $editor->post("/projects/{$pid}/trash/{$site['id']}/restore");
    $back = fileRow($pdo, $pid, 'site/css', 'main.css');
    ensure($back !== null && (int)$back['id'] === (int)$css['id'] && (int)$back['current_version_id'] === (int)$css['current_version_id'], 'Same file and version restored');
});

check('Only the owner can delete permanently; payloads are removed from disk', function () use ($owner, $editor, $pid, $pdo, $storageDir) {
    $file = fileRow($pdo, $pid, '', 'gamma.txt');
    $paths = $pdo->query("SELECT storage_path FROM file_versions WHERE file_id = {$file['id']}")->fetchAll(PDO::FETCH_COLUMN);
    $editor->post("/projects/{$pid}/files/{$file['id']}/delete");

    ensure($editor->post("/projects/{$pid}/trash/{$file['id']}/purge", ['confirm' => 'delete'])['status'] === 403, 'Editor purge must be 403');
    $owner->get("/projects/{$pid}/trash");
    $noConfirm = $owner->post("/projects/{$pid}/trash/{$file['id']}/purge");
    ensure((int)$pdo->query("SELECT COUNT(*) FROM files WHERE id = {$file['id']}")->fetchColumn() === 1, 'Unconfirmed purge must do nothing');
    $owner->post("/projects/{$pid}/trash/{$file['id']}/purge", ['confirm' => 'delete']);
    ensure((int)$pdo->query("SELECT COUNT(*) FROM files WHERE id = {$file['id']}")->fetchColumn() === 0, 'Row deleted');
    foreach ($paths as $path) {
        ensure(!file_exists($path), 'Payload must be deleted: ' . basename($path));
    }
});

echo "\nCheckpoints\n";
check('Checkpoint permissions: editors create, viewers browse and download, only owners restore or delete', function () use ($owner, $editor, $viewer, $outsider, $pid, $pdo) {
    ensure($viewer->post("/projects/{$pid}/checkpoints", ['title' => 'Nope'])['status'] === 403, 'Viewer cannot create');
    ensure($outsider->get("/projects/{$pid}/checkpoints")['status'] === 403, 'Outsider cannot list');

    $res = $editor->post("/projects/{$pid}/checkpoints", ['title' => 'Dashboard redesign', 'description' => 'Before the big change']);
    ensure(preg_match('#/checkpoints/(\d+)$#', (string)$res['location'], $m) === 1, 'Editor creates checkpoint');
    $cid = (int)$m[1];

    $show = $viewer->get("/projects/{$pid}/checkpoints/{$cid}");
    ensure($show['status'] === 200 && strpos($show['body'], 'Dashboard redesign') !== false, 'Viewer can inspect');
    $zip = $viewer->get("/projects/{$pid}/checkpoints/{$cid}/download");
    ensure($zip['status'] === 200 && substr($zip['body'], 0, 2) === 'PK', 'Viewer can download a ZIP');

    ensure($editor->post("/projects/{$pid}/checkpoints/{$cid}/restore")['status'] === 403, 'Editor cannot restore');
    ensure($editor->post("/projects/{$pid}/checkpoints/{$cid}/delete")['status'] === 403, 'Editor cannot delete');
    $GLOBALS['checkpoint_id'] = $cid;
});

check('Restoring a checkpoint brings back content as new versions and saves an automatic safety checkpoint', function () use ($owner, $editor, $pid, $pdo) {
    $cid = $GLOBALS['checkpoint_id'];
    $alpha = fileRow($pdo, $pid, '', 'alpha.txt');
    $editor->post("/projects/{$pid}/files/upload", ['folder_path' => '', 'files[0]' => new CURLFile(payload('alpha BROKEN'), 'text/plain', 'alpha.txt')], true);
    $versionsBefore = (int)$pdo->query("SELECT COUNT(*) FROM file_versions WHERE file_id = {$alpha['id']}")->fetchColumn();

    $owner->get("/projects/{$pid}/checkpoints/{$cid}");
    $res = $owner->post("/projects/{$pid}/checkpoints/{$cid}/restore");
    ensure(strpos($owner->land($res), 'A checkpoint of the previous state was saved') !== false, 'Restore summary expected');

    ensure($owner->get("/projects/{$pid}/files/{$alpha['id']}/download")['body'] === 'alpha', 'Content restored');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM file_versions WHERE file_id = {$alpha['id']}")->fetchColumn() === $versionsBefore + 1, 'Exactly one new version; history kept');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM project_checkpoints WHERE project_id = {$pid} AND is_automatic = 1")->fetchColumn() === 1, 'Safety checkpoint saved');

    $owner->post("/projects/{$pid}/checkpoints/{$cid}/delete");
    ensure((int)$pdo->query("SELECT COUNT(*) FROM project_checkpoints WHERE id = {$cid}")->fetchColumn() === 0, 'Owner can delete');
});

echo "\nActivity and storage\n";
check('Activity shows readable sentences with notes and can be filtered', function () use ($viewer, $pid) {
    $all = $viewer->get("/projects/{$pid}/activity")['body'];
    ensure(strpos($all, 'uploaded a new version of') !== false, 'Readable upload sentence expected');
    ensure(strpos($all, 'Improved API response handling') !== false, 'Version note shown in activity');
    ensure(strpos($all, 'file.upload') === false, 'Raw action codes should not be shown');
    $cps = $viewer->get("/projects/{$pid}/activity?type=checkpoints")['body'];
    ensure(strpos($cps, 'restored the project to checkpoint') !== false, 'Checkpoint events listed');
    ensure(strpos($cps, 'uploaded a new version of') === false, 'File events filtered out');
});

check('Settings show storage split into current files, older versions and Trash', function () use ($owner, $pid) {
    $body = $owner->get("/projects/{$pid}/settings")['body'];
    ensure(strpos($body, 'Older versions') !== false && strpos($body, 'In Trash') !== false, 'Storage breakdown missing');
});

echo "\nEdit conflicts\n";
check('A stale replace leads to the conflict page instead of losing the upload; only its uploader can open it', function () use ($owner, $editor, $viewer, $outsider, $pid, $pdo) {
    $editor->post("/projects/{$pid}/files/upload", [
        'folder_path' => '', 'files[0]' => new CURLFile(payload("line1\nline2\nline3\n"), 'text/plain', 'conflict.md'),
    ], true);
    $file = fileRow($pdo, $pid, '', 'conflict.md');
    $v1 = (int)$file['current_version_id'];

    // The owner saves v2 while the editor is still looking at v1
    $owner->get("/projects/{$pid}/files/{$file['id']}/preview");
    $owner->post("/projects/{$pid}/files/{$file['id']}/replace", [
        'expected_version_id' => $v1, 'file' => new CURLFile(payload("LINE1\nline2\nline3\n"), 'text/plain', 'conflict.md'),
    ], true);

    $editor->get("/projects/{$pid}/files/{$file['id']}/preview");
    $res = $editor->post("/projects/{$pid}/files/{$file['id']}/replace", [
        'expected_version_id' => $v1, 'note' => 'Editor fix',
        'file' => new CURLFile(payload("line1\nline2\nLINE3\n"), 'text/plain', 'conflict.md'),
    ], true);
    ensure(preg_match('#^/projects/' . $pid . '/conflicts/(\d+)$#', (string)$res['location'], $m) === 1, 'Expected redirect to a conflict page, got ' . $res['location']);
    $GLOBALS['conflict_url'] = $res['location'];
    $GLOBALS['conflict_file'] = (int)$file['id'];
    ensure((int)$pdo->query("SELECT COUNT(*) FROM file_versions WHERE file_id = {$file['id']}")->fetchColumn() === 2, 'No version created by the stale replace');

    $page = $editor->get($res['location']);
    ensure($page['status'] === 200, 'Uploader opens the conflict page');
    ensure(strpos($page['body'], 'Differences between their version and yours') !== false, 'Diff shown');
    ensure(strpos($page['body'], 'Combine both versions') !== false, 'Merge option shown');
    ensure(preg_match('#<textarea id="merged_text"[^>]*>(.*?)</textarea>#s', $page['body'], $t) === 1, 'Merge editor missing');
    ensure(html_entity_decode($t[1]) === "LINE1\nline2\nLINE3\n", 'Non-overlapping changes are combined automatically');
    ensure(strpos($editor->get("/projects/{$pid}/files/{$file['id']}/preview")['body'], 'Unresolved conflict') !== false, 'Banner on the file page');

    ensure($owner->get($res['location'])['status'] === 404, 'Another editor/owner cannot open someone else\'s conflict');
    ensure($viewer->get($res['location'])['status'] === 403, 'Viewer cannot open conflicts');
    ensure($outsider->get($res['location'])['status'] === 403, 'Outsider cannot open conflicts');
    ensure($editor->get($res['location'] . '/download')['body'] === "line1\nline2\nLINE3\n", 'Uploader can download their pending version');
});

check('Merging refuses leftover markers, then saves the combined text as a new version', function () use ($editor, $pid, $pdo) {
    $url = $GLOBALS['conflict_url'];
    $fileId = $GLOBALS['conflict_file'];
    $current = (int)$pdo->query("SELECT current_version_id FROM files WHERE id = {$fileId}")->fetchColumn();

    $bad = $editor->post($url . '/resolve', [
        'action' => 'merged', 'expected_current_version_id' => $current,
        'merged_text' => "<<<<<<< their version\nLINE1\n=======\nline1\n>>>>>>> your version\n",
    ]);
    ensure(strpos($editor->land($bad), 'still contains conflict markers') !== false, 'Markers must be refused');

    $good = $editor->post($url . '/resolve', [
        'action' => 'merged', 'expected_current_version_id' => $current, 'merged_text' => "LINE1\nline2\nLINE3\n", 'note' => 'Combined both fixes',
    ]);
    ensure($good['location'] === "/projects/{$pid}/files/{$fileId}/history", 'Redirect to history after merge');
    ensure($editor->get("/projects/{$pid}/files/{$fileId}/download")['body'] === "LINE1\nline2\nLINE3\n", 'Merged content is current');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM file_versions WHERE file_id = {$fileId}")->fetchColumn() === 3, 'Exactly one new version');
    ensure($editor->get($url)['status'] === 404, 'Resolved conflicts are closed');
    ensure(strpos($editor->get("/projects/{$pid}/activity")['body'], 'merged their changes into') !== false, 'Activity shows the merge');
});

check('AJAX replace reports a conflict as JSON 409 with the page to go to; "keep theirs" discards the upload', function () use ($owner, $editor, $pid, $pdo) {
    $fileId = $GLOBALS['conflict_file'];
    $current = (int)$pdo->query("SELECT current_version_id FROM files WHERE id = {$fileId}")->fetchColumn();
    $owner->post("/projects/{$pid}/files/{$fileId}/replace", [
        'expected_version_id' => $current, 'file' => new CURLFile(payload("owner v4\n"), 'text/plain', 'conflict.md'),
    ], true);
    $res = $editor->post("/projects/{$pid}/files/{$fileId}/replace", [
        'expected_version_id' => $current, 'file' => new CURLFile(payload("editor stale\n"), 'text/plain', 'conflict.md'),
    ], true, true);
    ensure($res['status'] === 409 && !empty($res['json']['conflict']) && strpos($res['json']['redirect'], '/conflicts/') !== false, 'Expected JSON 409 conflict');

    $pending = $pdo->query("SELECT storage_path FROM file_conflicts WHERE file_id = {$fileId} AND resolved_at IS NULL")->fetchColumn();
    ensure($pending && file_exists($pending), 'Pending upload stored');
    $editor->get($res['json']['redirect']);
    $editor->post($res['json']['redirect'] . '/resolve', ['action' => 'theirs']);
    ensure(!file_exists($pending), 'Discarded upload removed from disk');
    ensure($editor->get("/projects/{$pid}/files/{$fileId}/download")['body'] === "owner v4\n", 'Their version stays current');
});

echo "\nAuthorization matrix for new routes\n";
check('Outsiders get 403 and viewers get 403 on every editor/owner-only route', function () use ($outsider, $viewer, $editor, $pid, $pdo) {
    $anyFile = (int)$pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND is_folder = 0 AND deleted_at IS NULL LIMIT 1")->fetchColumn();
    $inv = (int)$pdo->query("SELECT id FROM invitations WHERE project_id = {$pid} LIMIT 1")->fetchColumn();
    $cp = (int)$pdo->query("SELECT id FROM project_checkpoints WHERE project_id = {$pid} LIMIT 1")->fetchColumn();
    $outsider->get('/projects');
    $viewer->get('/projects');

    $routes = [
        ['GET', "/projects/{$pid}/trash", 'editor'],
        ['POST', "/projects/{$pid}/trash/{$anyFile}/restore", 'editor'],
        ['POST', "/projects/{$pid}/trash/{$anyFile}/purge", 'owner'],
        ['GET', "/projects/{$pid}/checkpoints", 'viewer'],
        ['POST', "/projects/{$pid}/checkpoints", 'editor'],
        ['GET', "/projects/{$pid}/checkpoints/{$cp}", 'viewer'],
        ['GET', "/projects/{$pid}/checkpoints/{$cp}/download", 'viewer'],
        ['POST', "/projects/{$pid}/checkpoints/{$cp}/restore", 'owner'],
        ['POST', "/projects/{$pid}/checkpoints/{$cp}/delete", 'owner'],
        ['POST', "/projects/{$pid}/collaborators/invitations/{$inv}/regenerate", 'owner'],
        ['POST', "/projects/{$pid}/files/upload", 'editor'],
        ['GET', "/projects/{$pid}/download-zip?path=site", 'viewer'],
    ];
    foreach ($routes as $route) {
        list($method, $path, $minRole) = $route;
        $o = $outsider->request($method, $path, $method === 'POST' ? ['confirm' => 'delete', 'title' => 'x'] : null);
        ensure($o['status'] === 403, "Outsider {$method} {$path} expected 403, got {$o['status']}");
        if ($minRole !== 'viewer') {
            $v = $viewer->request($method, $path, $method === 'POST' ? ['confirm' => 'delete', 'title' => 'x'] : null);
            ensure($v['status'] === 403, "Viewer {$method} {$path} expected 403, got {$v['status']}");
        }
        if ($minRole === 'owner') {
            $e = $editor->request($method, $path, $method === 'POST' ? ['title' => 'x'] : null);
            ensure($e['status'] === 403, "Editor {$method} {$path} expected 403, got {$e['status']}");
        }
    }
});

echo "\nOperations, status codes and large folders\n";
check('GET /health answers 200 {"status":"ok"} without a session; HEAD works too', function () use ($baseUrl) {
    $anon = new Client($baseUrl);
    $res = $anon->get('/health');
    ensure($res['status'] === 200 && ($res['json']['status'] ?? '') === 'ok', 'Expected 200 ok, got ' . $res['status']);
    ensure(stripos($res['headers'], 'Cache-Control: no-store') !== false, 'Health must not be cached');
    ensure(stripos($res['headers'], 'Set-Cookie:') === false, 'Health must not start a session');
    $ch = curl_init($baseUrl . '/health');
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    ensure(curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200, 'HEAD /health');
    curl_close($ch);
});

check('Maintenance mode: every page, AJAX call and /health get 503 with Retry-After; switching off restores service', function () use ($baseUrl, $editor, $pid) {
    $flag = getenv('VC_TEST_MAINTENANCE_FILE') ?: dirname(__DIR__) . '/storage/maintenance.flag';
    ensure(!file_exists($flag), 'Maintenance flag must not exist before the test');
    file_put_contents($flag, "e2e\n");
    try {
        $anon = new Client($baseUrl);
        $page = $anon->get('/login');
        ensure($page['status'] === 503 && stripos($page['headers'], 'Retry-After: 300') !== false, 'Expected 503 with Retry-After');
        ensure(strpos($page['body'], 'Khel khatam') !== false && strpos($page['body'], '(503)') !== false, 'Error page with 503 reason');
        $ajax = $editor->request('POST', "/projects/{$pid}/files/upload", ['folder_path' => ''], false, true);
        ensure($ajax['status'] === 503 && isset($ajax['json']['error']), 'AJAX gets JSON 503');
        $maintHealth = $anon->get('/health');
        ensure($maintHealth['status'] === 503, 'Health reports 503 during maintenance');
        ensure(stripos($page['headers'], 'Set-Cookie:') === false && stripos($maintHealth['headers'], 'Set-Cookie:') === false, 'Maintenance responses start no session');
    } finally {
        @unlink($flag);
    }
    ensure((new Client($baseUrl))->get('/login')['status'] === 200, 'Service back after switching off');
});

check('CSRF failure on a normal form gives 419 and the error page; AJAX sign-in throttling gives 429 with Retry-After', function () use ($baseUrl, $pdo, $sfx) {
    $anon = new Client($baseUrl);
    $res = $anon->request('POST', '/login', ['email' => 'x@example.com', 'password' => 'x'], false, false, false);
    ensure($res['status'] === 419 && strpos($res['body'], '(419)') !== false, 'Expected 419 page, got ' . $res['status']);

    $email = "f_throttle_{$sfx}@example.com";
    $anon->get('/login');
    $statuses = [];
    for ($i = 0; $i < 6; $i++) {
        $r = $anon->request('POST', '/login', ['email' => $email, 'password' => 'wrong'], false, true);
        $statuses[] = $r['status'];
    }
    $last = $r;
    ensure($last['status'] === 429, 'Expected 429 after the limit, got ' . implode(',', $statuses));
    ensure(preg_match('/^Retry-After:\s*\d+/mi', $last['headers']) === 1 && isset($last['json']['error']), '429 carries Retry-After and a JSON error');
    $form = $anon->post('/login', ['email' => $email, 'password' => 'wrong']);
    ensure($form['status'] === 302 && strpos($anon->land($form), 'Too many failed sign-in attempts') !== false, 'Normal form keeps redirect + message');
    $pdo->exec('TRUNCATE TABLE rate_limits');
});

check('A folder with 205 items is shown 200 per page, folders first, with working page links', function () use ($owner, $pid, $pdo) {
    $owner->get("/projects/{$pid}/files");
    $owner->post("/projects/{$pid}/files/create-folder", ['parent_path' => '', 'folder_name' => 'bulk']);
    ensure(fileRow($pdo, $pid, '', 'bulk') !== null, 'Folder created');
    $uid = (int)$pdo->query("SELECT owner_id FROM projects WHERE id = {$pid}")->fetchColumn();
    $now = gmdate('Y-m-d H:i:s');
    $insFile = $pdo->prepare("INSERT INTO files (project_id, folder_path, filename, is_folder, created_by, created_at, updated_at) VALUES (?, 'bulk', ?, 0, ?, ?, ?)");
    $insVer = $pdo->prepare("INSERT INTO file_versions (file_id, version_number, storage_path, original_filename, mime_type, file_size, sha256_hash, uploaded_by, created_at) VALUES (?, 1, '/nonexistent', ?, 'text/plain', 1, ?, ?, ?)");
    $ids = [];
    $pdo->beginTransaction();
    for ($i = 0; $i < 204; $i++) {
        $name = sprintf('item_%03d.txt', $i);
        $insFile->execute([$pid, $name, $uid, $now, $now]);
        $fid = (int)$pdo->lastInsertId();
        $insVer->execute([$fid, $name, str_repeat('0', 64), $uid, $now]);
        $pdo->exec('UPDATE files SET current_version_id = ' . (int)$pdo->lastInsertId() . ' WHERE id = ' . $fid);
        $ids[] = $fid;
    }
    $pdo->commit();
    try {
        $owner->post("/projects/{$pid}/files/create-folder", ['parent_path' => 'bulk', 'folder_name' => 'zz-sub']);
        $p1 = $owner->get("/projects/{$pid}/files?path=bulk")['body'];
        ensure(substr_count($p1, 'class="file-row"') === 201, 'Page 1: 200 items + parent row, got ' . substr_count($p1, 'class="file-row"'));
        ensure(strpos($p1, '205 items, page 1 of 2') !== false, 'Count shows the folder total');
        ensure(strpos($p1, 'zz-sub/') !== false, 'Folders come first even when they sort last by name');
        ensure(strpos($p1, 'href="/projects/' . $pid . '/files?path=bulk&amp;page=2"') !== false, 'Next link');
        $p2 = $owner->get("/projects/{$pid}/files?path=bulk&page=2")['body'];
        ensure(substr_count($p2, 'class="file-row"') === 6, 'Page 2: 5 items + parent row');
        ensure(strpos($p2, 'item_203.txt') !== false && strpos($p2, 'rel="prev"') !== false, 'Last item and Previous link on page 2');
        $p9 = $owner->get("/projects/{$pid}/files?path=bulk&page=99")['body'];
        ensure(strpos($p9, 'page 2 of 2') !== false, 'Out-of-range page shows the last page');
        // 204 files match "item_": the search shows 200 and says there are more
        $s = $owner->get("/projects/{$pid}/files?q=item_")['body'];
        ensure(substr_count($s, 'class="file-row"') === 200, 'Search shows the first 200 matches');
        ensure(strpos($s, 'search-limit-note') !== false && strpos($s, 'First 200 items') !== false, 'Search says results were cut off');
        $few = $owner->get("/projects/{$pid}/files?q=item_20")['body'];
        ensure(strpos($few, 'search-limit-note') === false && strpos($few, '4 items') !== false, 'No notice when everything fits');
    } finally {
        if ($ids) {
            $in = implode(',', $ids);
            $pdo->exec("UPDATE files SET current_version_id = NULL WHERE id IN ({$in})");
            $pdo->exec("DELETE FROM file_versions WHERE file_id IN ({$in})");
            $pdo->exec("DELETE FROM files WHERE id IN ({$in})");
        }
    }
});

check('Two sessions resolving the same conflict at the same moment create exactly one new version', function () use ($baseUrl, $editor, $emails, $pw, $pid, $pdo) {
    $second = new Client($baseUrl);
    $second->login($emails['editor'], $pw);
    $editor->post("/projects/{$pid}/files/upload", ['folder_path' => '', 'files[0]' => new CURLFile(payload("p1\np2\n"), 'text/plain', 'race.md')], true);
    $file = fileRow($pdo, $pid, '', 'race.md');
    $v1 = (int)$file['current_version_id'];
    $editor->post("/projects/{$pid}/files/{$file['id']}/replace", ['expected_version_id' => $v1, 'file' => new CURLFile(payload("P1\np2\n"), 'text/plain', 'race.md')], true);
    $res = $editor->post("/projects/{$pid}/files/{$file['id']}/replace", ['expected_version_id' => $v1, 'file' => new CURLFile(payload("p1\nP2\n"), 'text/plain', 'race.md')], true);
    ensure(strpos((string)$res['location'], '/conflicts/') !== false, 'Conflict created');
    $v2 = (int)$pdo->query("SELECT current_version_id FROM files WHERE id = {$file['id']}")->fetchColumn();
    $editor->get($res['location']);
    $second->get($res['location']);

    $mh = curl_multi_init();
    $handles = [];
    foreach ([$editor, $second] as $client) {
        $ch = curl_init($baseUrl . $res['location'] . '/resolve');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_COOKIEFILE => $client->jar,
            CURLOPT_POSTFIELDS => http_build_query(['_csrf_token' => $client->csrf, 'action' => 'mine', 'expected_current_version_id' => $v2]),
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running > 0);
    $codes = [];
    foreach ($handles as $ch) {
        $codes[] = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    ensure(!in_array(500, $codes, true), 'No server error: ' . implode(',', $codes));
    ensure((int)$pdo->query("SELECT COUNT(*) FROM file_versions WHERE file_id = {$file['id']}")->fetchColumn() === 3, 'Exactly one version added');
    ensure((int)$pdo->query("SELECT COUNT(*) FROM file_conflicts WHERE file_id = {$file['id']} AND resolved_at IS NULL")->fetchColumn() === 0, 'Conflict resolved once');
});

foreach ($tempFiles as $f) {
    @unlink($f);
}

echo "\n====================================================================\n";
echo " Feature E2E Summary: {$passed} Passed, {$failed} Failed\n";
echo "====================================================================\n";
exit($failed > 0 ? 1 : 0);
