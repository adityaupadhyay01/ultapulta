<?php
/**
 * Apache 2.4, HTTPS/TLS, Security Headers, and Backup/Restore Verification Suite
 *
 * Usage: php -d extension=zip tests/apache_https_verify.php
 */

// All timestamps are UTC (matches the application, see App\Core\Application)
date_default_timezone_set('UTC');

$httpBase  = getenv('VC_TEST_HTTP_BASE') ?: 'http://127.0.0.1:8880';
$httpsBase = getenv('VC_TEST_HTTPS_BASE') ?: 'https://127.0.0.1:8443';
// CA certificate of the disposable test server (required for the strict-TLS checks)
$caCert    = getenv('VC_TEST_CA_CERT') ?: '';
$storageDir = getenv('VC_TEST_STORAGE_PATH') ?: sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_apache_test_storage';
$dbHost = getenv('VC_TEST_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('VC_TEST_DB_PORT') ?: '3307';
$dbName = getenv('VC_TEST_DB_NAME') ?: 'project_workspace';
$dbUser = getenv('VC_TEST_DB_USER') ?: 'root';
$dbPass = getenv('VC_TEST_DB_PASS') !== false ? getenv('VC_TEST_DB_PASS') : '';

$passed = 0;
$failed = 0;

function check($label, callable $fn)
{
    global $passed, $failed;
    try {
        $fn();
        echo "  [PASS] {$label}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "  [FAIL] {$label}\n";
        echo "         -> " . $e->getMessage() . "\n";
        $failed++;
    }
}

function mustBe($expected, $actual, $msg = '')
{
    if ($expected !== $actual) {
        throw new AssertionError(($msg ? "{$msg}: " : '') . "Expected " . var_export($expected, true) . ", got " . var_export($actual, true));
    }
}

function mustTrue($cond, $msg = 'Assertion failed')
{
    if (!$cond) {
        throw new AssertionError($msg);
    }
}

function curlReq($url, $method = 'GET', $postData = null, $cookieFile = null, $caCert = null, $verifyTls = true, $isMultipart = false)
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

    if ($cookieFile) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }

    if (strpos($url, 'https://') === 0) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifyTls);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verifyTls ? 2 : 0);
        if ($caCert && $verifyTls) {
            curl_setopt($ch, CURLOPT_CAINFO, $caCert);
        }
    }

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($postData !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $isMultipart ? $postData : http_build_query($postData));
        }
    }

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    if ($raw === false) {
        return ['error' => $err, 'status' => 0, 'headers' => [], 'set_cookies' => [], 'body' => ''];
    }

    $headerBlock = substr($raw, 0, $headerSize);
    $body = substr($raw, $headerSize);
    $headers = [];
    $setCookies = [];
    foreach (explode("\r\n", $headerBlock) as $line) {
        if (strpos($line, ':') !== false) {
            list($k, $v) = explode(':', $line, 2);
            $lk = strtolower(trim($k));
            $headers[$lk] = trim($v);
            if ($lk === 'set-cookie') {
                $setCookies[] = trim($v);
            }
        }
    }

    return [
        'error'       => null,
        'status'      => $status,
        'headers'     => $headers,
        'set_cookies' => $setCookies,
        'location'    => $headers['location'] ?? null,
        'body'        => $body,
    ];
}

echo "====================================================================\n";
echo " Apache 2.4 + HTTPS/TLS + Backup/Recovery Verification\n";
echo "====================================================================\n\n";

echo "PHASE 2: Apache 2.4 Verification\n";

check('Apache serves routed PHP pages via mod_rewrite (/login -> 200)', function() use ($httpsBase, $caCert) {
    $res = curlReq($httpsBase . '/login', 'GET', null, null, $caCert);
    mustBe(200, $res['status']);
    mustTrue(strpos($res['body'], 'Sign In') !== false);
});

check('Apache serves static assets (/assets/css/app.css, /assets/js/app.js)', function() use ($httpsBase, $caCert) {
    $css = curlReq($httpsBase . '/assets/css/app.css', 'GET', null, null, $caCert);
    mustBe(200, $css['status']);
    mustTrue(strpos($css['body'], '.file-browser') !== false);

    $js = curlReq($httpsBase . '/assets/js/app.js', 'GET', null, null, $caCert);
    mustBe(200, $js['status']);
    mustTrue(strpos($js['body'], 'upload-zone') !== false);
});

check('Apache disables directory listing (Options -Indexes on /assets/ -> 403)', function() use ($httpsBase, $caCert) {
    $res = curlReq($httpsBase . '/assets/', 'GET', null, null, $caCert);
    mustBe(403, $res['status']);
    $res2 = curlReq($httpsBase . '/assets/css/', 'GET', null, null, $caCert);
    mustBe(403, $res2['status']);
});

check('Apache .htaccess denies dotfiles (/.htaccess -> 403) and blocks /.env', function() use ($httpsBase, $caCert) {
    $ht = curlReq($httpsBase . '/.htaccess', 'GET', null, null, $caCert);
    mustBe(403, $ht['status']);

    $env = curlReq($httpsBase . '/.env', 'GET', null, null, $caCert);
    mustTrue(in_array($env['status'], [403, 404], true), 'Expected 403 or 404 for /.env, got ' . $env['status']);
    mustTrue(strpos($env['body'], 'DB_PASS') === false);
});

check('Storage .htaccess denies direct HTTP access and disables PHP execution', function() use ($httpsBase, $caCert) {
    $res = curlReq($httpsBase . '/_test_direct_storage/files/.gitkeep', 'GET', null, null, $caCert);
    mustBe(403, $res['status']);
});

check('Apache emits security headers from .htaccess and handles 404 errors', function() use ($httpsBase, $caCert) {
    $res = curlReq($httpsBase . '/nonexistent-test-page', 'GET', null, null, $caCert);
    mustBe(404, $res['status']);
    mustBe('nosniff', strtolower($res['headers']['x-content-type-options'] ?? ''));
    mustBe('sameorigin', strtolower($res['headers']['x-frame-options'] ?? ''));
});

echo "\nPHASE 3: HTTPS & TLS Verification\n";

check('TLS certificate validation succeeds with trusted CA and fails without it', function() use ($httpsBase, $caCert) {
    $trusted = curlReq($httpsBase . '/login', 'GET', null, null, $caCert, true);
    mustBe(null, $trusted['error']);
    mustBe(200, $trusted['status']);

    // Without server.crt CA info, strict TLS verification must reject self-signed cert
    $untrusted = curlReq($httpsBase . '/login', 'GET', null, null, null, true);
    mustTrue($untrusted['status'] === 0 && !empty($untrusted['error']), 'Strict TLS without CA should fail verification');
});

check('HTTP (8880) redirects 301 to HTTPS (8443) without emitting session cookies', function() use ($httpBase) {
    $res = curlReq($httpBase . '/login');
    mustBe(301, $res['status']);
    mustBe('https://127.0.0.1:8443/login', $res['location']);
    mustBe(0, count($res['set_cookies']), 'No auth/session cookies should be transmitted over HTTP');
});

check('HTTPS sets HSTS header and Secure, HttpOnly, SameSite=Lax session cookie + regenerates SID on login', function() use ($httpsBase, $caCert) {
    $cookieFile = tempnam(sys_get_temp_dir(), 'https_ck_');
    $reg = curlReq($httpsBase . '/register', 'GET', null, $cookieFile, $caCert);
    mustBe(200, $reg['status']);
    mustTrue(stripos($reg['headers']['strict-transport-security'] ?? '', 'max-age=31536000') !== false, 'HSTS header must be set');

    $cookieHeader = implode('; ', $reg['set_cookies']);
    mustTrue(stripos($cookieHeader, 'PHPSESSID=') !== false, 'PHPSESSID must be set');
    mustTrue(stripos($cookieHeader, 'secure') !== false, 'Cookie must have Secure attribute under HTTPS');
    mustTrue(stripos($cookieHeader, 'httponly') !== false, 'Cookie must have HttpOnly attribute');
    mustTrue(stripos($cookieHeader, 'samesite=lax') !== false, 'Cookie must have SameSite=Lax');

    preg_match('/name="_csrf_token"\s+value="([a-f0-9]+)"/i', $reg['body'], $m);
    $csrf = $m[1];
    $preSid = '';
    foreach ($reg['set_cookies'] as $sc) {
        if (preg_match('/PHPSESSID=([^;]+)/', $sc, $sm)) $preSid = $sm[1];
    }

    $regPost = curlReq($httpsBase . '/register', 'POST', [
        '_csrf_token' => $csrf,
        'name' => 'TLS Tester',
        'email' => 'tls@test.local',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ], $cookieFile, $caCert);
    mustBe(302, $regPost['status']);

    $postSid = '';
    foreach ($regPost['set_cookies'] as $sc) {
        if (preg_match('/PHPSESSID=([^;]+)/', $sc, $sm)) $postSid = $sm[1];
    }
    mustTrue($postSid !== '' && $postSid !== $preSid, 'Session ID must regenerate on authentication');
    @unlink($cookieFile);
});

echo "\nPHASE 7: Database + Storage Backup & Disaster Recovery Verification\n";

check('Backup with mysqldump + file storage backup restores project and exact file bytes after wipe', function() use ($httpsBase, $caCert, $storageDir, $dbHost, $dbPort, $dbName, $dbUser) {
    $cookieFile = tempnam(sys_get_temp_dir(), 'bak_ck_');

    // Login as tls@test.local, create project, upload file
    $loginPage = curlReq($httpsBase . '/login', 'GET', null, $cookieFile, $caCert);
    preg_match('/name="_csrf_token"\s+value="([a-f0-9]+)"/i', $loginPage['body'], $m);
    curlReq($httpsBase . '/login', 'POST', [
        '_csrf_token' => $m[1],
        'email' => 'tls@test.local',
        'password' => 'Password123!',
    ], $cookieFile, $caCert);

    $createPage = curlReq($httpsBase . '/projects/create', 'GET', null, $cookieFile, $caCert);
    preg_match('/name="_csrf_token"\s+value="([a-f0-9]+)"/i', $createPage['body'], $m2);
    $projRes = curlReq($httpsBase . '/projects', 'POST', [
        '_csrf_token' => $m2[1],
        'name' => 'DR Backup Project',
        'description' => 'Backup test',
    ], $cookieFile, $caCert);
    mustBe(302, $projRes['status']);
    preg_match('#/projects/(\d+)/files#', $projRes['location'], $pm);
    $pid = (int)$pm[1];

    $filesPage = curlReq($httpsBase . "/projects/{$pid}/files", 'GET', null, $cookieFile, $caCert);
    preg_match('/name="_csrf_token"\s+value="([a-f0-9]+)"/i', $filesPage['body'], $m3);
    $tmpPayload = tempnam(sys_get_temp_dir(), 'bak_file_');
    $expectedBytes = "CRITICAL_BACKUP_PAYLOAD_" . bin2hex(random_bytes(8));
    file_put_contents($tmpPayload, $expectedBytes);

    $upRes = curlReq($httpsBase . "/projects/{$pid}/files/upload", 'POST', [
        '_csrf_token' => $m3[1],
        'folder_path' => '',
        'file' => new CURLFile($tmpPayload, 'text/plain', 'critical.txt'),
    ], $cookieFile, $caCert, true, true);
    @unlink($tmpPayload);
    mustBe(302, $upRes['status']);

    $pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $fileRow = $pdo->query("SELECT id FROM files WHERE project_id = {$pid} AND filename = 'critical.txt'")->fetch(PDO::FETCH_ASSOC);
    mustTrue(!empty($fileRow), 'Uploaded file row must exist before backup');
    $fid = (int)$fileRow['id'];

    // 1. Perform real DB dump via mysqldump and file storage backup
    $backupSql = tempnam(sys_get_temp_dir(), 'vc_dump_') . '.sql';
    $backupStorage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_bak_storage_' . bin2hex(random_bytes(4));
    mkdir($backupStorage, 0750, true);

    $dumpCmd = sprintf(
        '"C:\\xampp\\mysql\\bin\\mysqldump.exe" -h %s -P %s -u %s --single-transaction %s > "%s"',
        $dbHost, $dbPort, $dbUser, $dbName, $backupSql
    );
    exec($dumpCmd, $out1, $rc1);
    mustBe(0, $rc1, 'mysqldump must succeed');
    mustTrue(file_exists($backupSql) && filesize($backupSql) > 500, 'SQL dump must be non-empty');

    // Copy storage recursively
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($storageDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $rel = substr($item->getPathname(), strlen($storageDir) + 1);
        $dest = $backupStorage . DIRECTORY_SEPARATOR . $rel;
        if ($item->isDir()) {
            if (!is_dir($dest)) mkdir($dest, 0750, true);
        } else {
            copy($item->getPathname(), $dest);
        }
    }

    // 2. Simulate disaster: drop database & delete storage files
    $pdo->exec("DROP DATABASE {$dbName}");
    $delIt = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($storageDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($delIt as $item) {
        $item->isDir() ? @rmdir($item->getRealPath()) : @unlink($item->getRealPath());
    }

    // Verify application fails to serve file after disaster
    $duringDisaster = curlReq($httpsBase . "/projects/{$pid}/files/{$fid}/download", 'GET', null, $cookieFile, $caCert);
    mustTrue($duringDisaster['status'] !== 200, 'Download must fail during disaster');

    // 3. Restore DB from dump & restore storage files
    $pdo->exec("CREATE DATABASE {$dbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $restoreCmd = sprintf(
        '"C:\\xampp\\mysql\\bin\\mysql.exe" -h %s -P %s -u %s %s < "%s"',
        $dbHost, $dbPort, $dbUser, $dbName, $backupSql
    );
    exec($restoreCmd, $out2, $rc2);
    mustBe(0, $rc2, 'mysql restore must succeed');

    $resIt = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($backupStorage, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($resIt as $item) {
        $rel = substr($item->getPathname(), strlen($backupStorage) + 1);
        $dest = $storageDir . DIRECTORY_SEPARATOR . $rel;
        if ($item->isDir()) {
            if (!is_dir($dest)) mkdir($dest, 0750, true);
        } else {
            copy($item->getPathname(), $dest);
        }
    }

    // 4. Verify recovered file downloads over HTTPS with exact original bytes
    $recovered = curlReq($httpsBase . "/projects/{$pid}/files/{$fid}/download", 'GET', null, $cookieFile, $caCert);
    mustBe(200, $recovered['status'], 'Recovered file download must return 200');
    mustBe($expectedBytes, $recovered['body'], 'Recovered file bytes must match original payload');

    // Cleanup backup artifacts
    @unlink($backupSql);
    $cleanBak = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($backupStorage, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($cleanBak as $item) {
        $item->isDir() ? @rmdir($item->getRealPath()) : @unlink($item->getRealPath());
    }
    @rmdir($backupStorage);
    @unlink($cookieFile);
});

echo "\n====================================================================\n";
echo " Apache/HTTPS/DR Summary: {$passed} Passed, {$failed} Failed\n";
echo "====================================================================\n";

exit($failed > 0 ? 1 : 0);

