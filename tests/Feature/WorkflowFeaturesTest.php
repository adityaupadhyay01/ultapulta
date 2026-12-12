<?php

namespace Tests\Feature;

use App\Middleware\RateLimiter;
use App\Models\Checkpoint;
use App\Models\File;
use App\Models\FileVersion;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Services\CheckpointRestore;
use App\Services\FileVersioning;
use App\Services\UploadRejectedException;
use PHPUnit\Framework\TestCase;
use Tests\TestDatabase;

/**
 * Feature tests for the 1.0 workflows (mirrors section 4 of tests/run_tests.php).
 */
class WorkflowFeaturesTest extends TestCase
{
    /** @var int */
    private $owner;

    /** @var int */
    private $projectId;

    protected function setUp(): void
    {
        TestDatabase::boot();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->owner = User::create('Owner', 'owner@example.com', 'password123');
        $this->projectId = Project::create('Workflow', '', $this->owner);
    }

    protected function tearDown(): void
    {
        TestDatabase::cleanupStorage();
    }

    private function upload($folder, $name, $content, $note = null, $createFolders = true)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vc_pu_');
        file_put_contents($tmp, $content);
        return FileVersioning::storeUpload(
            $this->projectId,
            $folder,
            ['filename' => $name, 'mime' => 'text/plain', 'tmp_path' => $tmp],
            $this->owner,
            $note,
            $createFolders,
            false
        );
    }

    public function testUploadVersioningIdenticalSkipAndNotes()
    {
        $first = $this->upload('', 'a.txt', 'one', 'Initial');
        $this->assertSame('created', $first['result']);
        $this->assertSame('versioned', $this->upload('', 'a.txt', 'two', 'Second')['result']);
        $this->assertSame('unchanged', $this->upload('', 'a.txt', 'two')['result']);

        $history = FileVersion::getForFile($first['file_id']);
        $this->assertCount(2, $history);
        $this->assertSame('Second', $history[0]['note']);
    }

    public function testFolderUploadCreatesNestedFoldersAndMissingFolderIsRejected()
    {
        $this->upload('a/b/c', 'deep.txt', 'x');
        $this->assertTrue(File::lockFolderPath($this->projectId, 'a/b/c'));

        $this->expectException(UploadRejectedException::class);
        $this->upload('missing', 'x.txt', 'x', null, false);
    }

    public function testTrashRestoreKeepsHistory()
    {
        $r = $this->upload('docs', 'spec.md', 'v1');
        $this->upload('docs', 'spec.md', 'v2');
        $docs = File::findTrash($this->projectId);
        $this->assertSame([], $docs);

        $folder = null;
        foreach (File::findInProject($this->projectId, '') as $row) {
            if ($row['filename'] === 'docs') {
                $folder = $row;
            }
        }
        File::softDeleteRecursive($folder['id'], $this->projectId, $this->owner);
        $this->assertSame(1, File::countTrash($this->projectId));

        File::restoreFromTrash($folder['id'], $this->projectId);
        $this->assertSame(0, File::countTrash($this->projectId));
        $this->assertSame(2, FileVersion::getLatestVersionNumber($r['file_id']));
    }

    public function testCheckpointRestoreIsNonDestructive()
    {
        $r = $this->upload('', 'app.js', 'good');
        $cp = Checkpoint::create($this->projectId, 'Good state', null, $this->owner);
        $this->upload('', 'app.js', 'broken');

        $summary = CheckpointRestore::restore($this->projectId, Checkpoint::find($cp['id'], $this->projectId), $this->owner);
        $this->assertSame(1, $summary['restored_versions']);
        $this->assertSame(3, FileVersion::getLatestVersionNumber($r['file_id']));

        $file = File::findById($r['file_id'], $this->projectId);
        $this->assertSame('good', file_get_contents(FileVersion::find($file['current_version_id'])['storage_path']));
        $this->assertNotNull(Checkpoint::find($summary['safety_checkpoint'], $this->projectId));
    }

    public function testInvitationForUnregisteredEmailAcceptedAfterRegistration()
    {
        $token = Invitation::create($this->projectId, 'later@example.com', 'viewer', $this->owner);
        $user = User::create('Later', 'later@example.com', 'password123');
        Invitation::accept($token, $user, 'later@example.com');
        $this->assertSame('viewer', Project::getMemberRole($this->projectId, $user));

        $this->expectException(\RuntimeException::class);
        Invitation::accept($token, $user, 'later@example.com');
    }

    public function testOwnSuccessfulLoginDoesNotResetVictimFailures()
    {
        $victim = RateLimiter::accountKey('victim@example.com');
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('login_failed', $victim);
        }
        RateLimiter::clear('login_failed', RateLimiter::accountKey('attacker@example.com'));
        $this->assertFalse(RateLimiter::check('login_failed', 5, 900, $victim));
    }
}
