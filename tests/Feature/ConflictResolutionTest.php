<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileConflict;
use App\Models\FileVersion;
use App\Models\Project;
use App\Models\User;
use App\Services\ConflictResolution;
use App\Services\FileVersioning;
use App\Services\TextMerge;
use App\Services\UploadRejectedException;
use PHPUnit\Framework\TestCase;
use Tests\TestDatabase;

/**
 * Edit conflicts: stale replacements are kept and resolved, never lost
 * (mirrors section 5 of tests/run_tests.php).
 */
class ConflictResolutionTest extends TestCase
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
        $this->projectId = Project::create('Conflicts', '', $this->owner);
    }

    protected function tearDown(): void
    {
        TestDatabase::cleanupStorage();
    }

    private function payload($content)
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vc_cf_');
        file_put_contents($tmp, $content);
        return ['filename' => 'notes.txt', 'mime' => 'text/plain', 'tmp_path' => $tmp];
    }

    private function content($fileId)
    {
        $file = File::findById($fileId, $this->projectId);
        return file_get_contents(FileVersion::find($file['current_version_id'])['storage_path']);
    }

    public function testMergeCombinesSeparateEditsAndMarksOverlaps()
    {
        $base = "a\nb\nc\nd\ne\n";
        $clean = TextMerge::merge3($base, "A\nb\nc\nd\ne\n", "a\nb\nc\nd\nE\n");
        $this->assertSame(0, $clean['conflicts']);
        $this->assertSame("A\nb\nc\nd\nE\n", $clean['text']);

        $overlap = TextMerge::merge3($base, "a\nX\nc\nd\ne\n", "a\nY\nc\nd\ne\n");
        $this->assertSame(1, $overlap['conflicts']);
        $this->assertTrue(TextMerge::hasConflictMarkers($overlap['text']));
    }

    public function testStaleReplaceBecomesConflictAndMergeSavesNewVersion()
    {
        $r = FileVersioning::storeUpload($this->projectId, '', $this->payload("a\nb\nc\n"), $this->owner, null, false, false);
        $v1 = (int)File::findById($r['file_id'], $this->projectId)['current_version_id'];
        FileVersioning::replace($this->projectId, $r['file_id'], $this->payload("A\nb\nc\n"), $v1, $this->owner, null, false);

        $conflict = FileVersioning::replace($this->projectId, $r['file_id'], $this->payload("a\nb\nC\n"), $v1, $this->owner, null, false);
        $this->assertSame(FileVersioning::CONFLICT, $conflict['result']);
        $this->assertSame(2, FileVersion::getLatestVersionNumber($r['file_id']));

        $v2 = (int)File::findById($r['file_id'], $this->projectId)['current_version_id'];
        $result = ConflictResolution::resolve($this->projectId, $conflict['conflict_id'], $this->owner, 'merged', $v2, "A\nb\nC\n");
        $this->assertSame(3, $result['version_number']);
        $this->assertSame("A\nb\nC\n", $this->content($r['file_id']));
        $this->assertNull(FileConflict::findOpen($conflict['conflict_id'], $this->projectId, $this->owner));
    }

    public function testMarkersMustBeRemovedBeforeSaving()
    {
        $r = FileVersioning::storeUpload($this->projectId, '', $this->payload("x\n"), $this->owner, null, false, false);
        $v1 = (int)File::findById($r['file_id'], $this->projectId)['current_version_id'];
        FileVersioning::replace($this->projectId, $r['file_id'], $this->payload("y\n"), $v1, $this->owner, null, false);
        $conflict = FileVersioning::replace($this->projectId, $r['file_id'], $this->payload("z\n"), $v1, $this->owner, null, false);
        $v2 = (int)File::findById($r['file_id'], $this->projectId)['current_version_id'];

        $this->expectException(UploadRejectedException::class);
        ConflictResolution::resolve($this->projectId, $conflict['conflict_id'], $this->owner, 'merged', $v2, "<<<<<<< theirs\ny\n=======\nz\n>>>>>>> yours\n");
    }
}
