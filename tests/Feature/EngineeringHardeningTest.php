<?php

namespace Tests\Feature;

use App\Core\View;
use App\Models\File;
use App\Models\FileVersion;
use App\Models\Project;
use App\Models\User;
use App\Services\ConflictResolution;
use App\Services\FileDelivery;
use App\Services\FileVersioning;
use App\Services\TextMerge;
use App\Services\UploadRejectedException;
use PHPUnit\Framework\TestCase;
use Tests\TestDatabase;

/**
 * Line endings and UTF-8 on merge, duplicate resolves, ZIP limits, folder paging
 * and the status-aware error page (mirrors section 6 of tests/run_tests.php).
 */
class EngineeringHardeningTest extends TestCase
{
    /** @var int */
    private $owner;

    /** @var int */
    private $projectId;

    protected function setUp(): void
    {
        TestDatabase::boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->owner = User::create('Asha', 'owner@example.com', 'password123');
        $this->projectId = Project::create('Hardening', '', $this->owner);
    }

    protected function tearDown(): void
    {
        TestDatabase::cleanupStorage();
        http_response_code(200);
    }

    private function payload($name, $content)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vc_eh_');
        file_put_contents($tmp, $content);
        return ['filename' => $name, 'mime' => 'text/plain', 'tmp_path' => $tmp];
    }

    /**
     * @return array [fileId, conflictId, currentVersionId]
     */
    private function conflict($name, $base, $theirs, $mine)
    {
        $r = FileVersioning::storeUpload($this->projectId, '', $this->payload($name, $base), $this->owner, null, false, false);
        $v1 = (int)File::findById($r['file_id'], $this->projectId)['current_version_id'];
        FileVersioning::replace($this->projectId, $r['file_id'], $this->payload($name, $theirs), $v1, $this->owner, null, false);
        $c = FileVersioning::replace($this->projectId, $r['file_id'], $this->payload($name, $mine), $v1, $this->owner, null, false);
        $this->assertSame(FileVersioning::CONFLICT, $c['result']);
        $v2 = (int)File::findById($r['file_id'], $this->projectId)['current_version_id'];
        return [$r['file_id'], $c['conflict_id'], $v2];
    }

    public function testLineEndingHelpers()
    {
        $this->assertSame("\r\n", TextMerge::lineEnding("a\r\nb\r\nc\n"));
        $this->assertSame("\n", TextMerge::lineEnding("a\nb\r\nc\n"));
        $this->assertSame("a\r\nb\r\n", TextMerge::withLineEnding("a\nb\r\n", "\r\n"));
        $this->assertSame("a\nb\n", TextMerge::withLineEnding("a\r\nb\r", "\n"));
    }

    public function testMergeKeepsCrlfOfCurrentVersion()
    {
        list($fileId, $cid, $v2) = $this->conflict('run.bat', "echo a\r\necho b\r\n", "echo A\r\necho b\r\n", "echo a\r\necho B\r\n");
        ConflictResolution::resolve($this->projectId, $cid, $this->owner, 'merged', $v2, "echo A\necho B\n");
        $cur = FileVersion::find(File::findById($fileId, $this->projectId)['current_version_id']);
        $this->assertSame("echo A\r\necho B\r\n", file_get_contents($cur['storage_path']));
        $this->assertSame(hash('sha256', "echo A\r\necho B\r\n"), $cur['sha256_hash']);
    }

    public function testInvalidUtf8MergeIsRejectedAndDuplicateResolveIsRefused()
    {
        list($fileId, $cid, $v2) = $this->conflict('notes.txt', "héllo\n", "héllo wörld\n", "héllo ✓\n");
        try {
            ConflictResolution::resolve($this->projectId, $cid, $this->owner, 'merged', $v2, "bad \xC3\x28\n");
            $this->fail('Invalid UTF-8 must be rejected');
        } catch (UploadRejectedException $e) {
            $this->assertSame(2, FileVersion::getLatestVersionNumber($fileId));
        }

        ConflictResolution::resolve($this->projectId, $cid, $this->owner, 'mine', $v2);
        $this->assertSame(3, FileVersion::getLatestVersionNumber($fileId));

        $this->expectException(UploadRejectedException::class);
        try {
            ConflictResolution::resolve($this->projectId, $cid, $this->owner, 'mine', $v2);
        } finally {
            $this->assertSame(3, FileVersion::getLatestVersionNumber($fileId), 'Duplicate resolve creates nothing');
        }
    }

    public function testZipLimits()
    {
        $entries = [['source' => 'x', 'name' => 'a', 'size' => 600], ['source' => 'y', 'name' => 'b', 'size' => 500]];
        FileDelivery::assertZipWithinLimits($entries, 1100, 2);
        FileDelivery::assertZipWithinLimits($entries, 0, 0);
        $this->expectException(UploadRejectedException::class);
        FileDelivery::assertZipWithinLimits($entries, 1099, 0);
    }

    public function testZipFileCountLimit()
    {
        $this->expectException(UploadRejectedException::class);
        FileDelivery::assertZipWithinLimits([['source' => 'x', 'name' => 'a', 'size' => 1], ['source' => 'y', 'name' => 'b', 'size' => 1]], 0, 1);
    }

    public function testFolderPagingCoversEveryItemOnce()
    {
        for ($i = 0; $i < 7; $i++) {
            FileVersioning::storeUpload($this->projectId, '', $this->payload(sprintf('f%02d.txt', $i), "x$i\n"), $this->owner, null, false, false);
        }
        File::createFolder($this->projectId, '', 'zeta', $this->owner);
        $this->assertSame(8, File::countInFolder($this->projectId, ''));
        $this->assertSame('zeta', File::findInProject($this->projectId, '', 3, 0)[0]['filename']);
        $seen = [];
        for ($page = 0; $page < 3; $page++) {
            foreach (File::findInProject($this->projectId, '', 3, $page * 3) as $row) {
                $seen[] = $row['filename'];
            }
        }
        $this->assertCount(8, array_unique($seen));
        $this->assertCount(8, $seen);
    }

    public function testSearchHonoursTheLimit()
    {
        for ($i = 0; $i < 5; $i++) {
            FileVersioning::storeUpload($this->projectId, '', $this->payload("note$i.txt", "n$i\n"), $this->owner, null, false, false);
        }
        $this->assertCount(5, File::searchInProject($this->projectId, 'note'));
        $this->assertCount(3, File::searchInProject($this->projectId, 'note', 3));
    }

    public function testErrorPageShowsFixedTextAndStatusReason()
    {
        View::setTemplatePath(dirname(__DIR__, 2) . '/templates');
        foreach ([404 => 'Page nahi mila (404)', 419 => '(419)', 429 => '(429)', 503 => '(503)'] as $code => $reason) {
            http_response_code($code);
            ob_start();
            View::render('errors/error', ['message' => '<script>x</script>']);
            $html = ob_get_clean();
            $this->assertStringContainsString('<h1>Khel khatam</h1>', $html);
            $this->assertStringContainsString('Khel khatam hua.', $html);
            $this->assertStringContainsString('Error aa gaya.', $html);
            $this->assertStringContainsString($reason, $html);
            $this->assertStringNotContainsString('<script>', $html);
        }
    }
}
