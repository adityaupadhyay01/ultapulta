<?php

namespace Tests\Feature;

use App\Core\Logger;
use App\Models\DuplicateNameException;
use App\Models\File;
use App\Models\Project;
use App\Models\User;
use PHPUnit\Framework\TestCase;
use Tests\TestDatabase;

/**
 * Regression tests for the 0.9 P0 fixes: folder existence, unique live names,
 * upload-limit handling and structured logging.
 *
 * The same scenarios are mirrored in tests/run_tests.php (PHP 7.1+ runner).
 */
class FileIntegrityTest extends TestCase
{
    /** @var int */
    private $ownerId;

    /** @var int */
    private $projectId;

    protected function setUp(): void
    {
        TestDatabase::boot();
        $this->ownerId = User::create('Owner', 'owner@example.com', 'password123');
        $this->projectId = Project::create('Integrity', '', $this->ownerId);
    }

    protected function tearDown(): void
    {
        TestDatabase::cleanupStorage();
        Logger::configure(null);
    }

    public function testLockFolderPathRequiresLiveExistingFolder()
    {
        $this->assertTrue(File::lockFolderPath($this->projectId, ''));
        $this->assertFalse(File::lockFolderPath($this->projectId, 'ghost'));

        $docsId = File::createFolder($this->projectId, '', 'docs', $this->ownerId);
        File::createFolder($this->projectId, 'docs', 'specs', $this->ownerId);
        $this->assertTrue(File::lockFolderPath($this->projectId, 'docs/specs'));

        File::softDeleteRecursive($docsId, $this->projectId);
        $this->assertFalse(File::lockFolderPath($this->projectId, 'docs'));
        $this->assertFalse(File::lockFolderPath($this->projectId, 'docs/specs'));
    }

    public function testDatabaseRejectsDuplicateLiveNameCaseInsensitively()
    {
        File::createFile($this->projectId, '', 'report.pdf', $this->ownerId);

        $this->expectException(DuplicateNameException::class);
        File::createFile($this->projectId, '', 'REPORT.pdf', $this->ownerId);
    }

    public function testSoftDeletedNameCanBeReused()
    {
        $first = File::createFile($this->projectId, '', 'report.pdf', $this->ownerId);
        File::softDeleteRecursive($first, $this->projectId);

        $second = File::createFile($this->projectId, '', 'report.pdf', $this->ownerId);
        $this->assertGreaterThan($first, $second);
    }

    public function testOversizedPostIsDetected()
    {
        $server = ['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => (string)(9 * 1024 * 1024)];
        $this->assertTrue(isOversizedPost($server, [], [], 8 * 1024 * 1024));
        $this->assertFalse(isOversizedPost($server, ['a' => 'b'], [], 8 * 1024 * 1024));
        $this->assertSame(8388608, iniSizeToBytes('8M'));
    }

    public function testLoggerRedactsTokensAndOmitsArguments()
    {
        $logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vc_phpunit_log_' . bin2hex(random_bytes(4)) . '.log';
        Logger::configure($logFile, 'info');

        $leaky = function ($secret) {
            throw new \RuntimeException('boom');
        };
        try {
            $leaky('TopSecretValue');
        } catch (\RuntimeException $e) {
            Logger::exception($e, 'test.exception');
        }

        $contents = (string)file_get_contents($logFile);
        @unlink($logFile);

        $this->assertStringContainsString('"msg":"test.exception"', $contents);
        $this->assertFalse(strpos($contents, 'TopSecretValue') !== false);
        $this->assertSame('/invitations/[redacted]/accept', Logger::redactUri('/invitations/abc123/accept'));
    }
}
