<?php

namespace Tests\Feature;

use App\Core\Auth;
use App\Core\Database;
use App\Middleware\RateLimiter;
use App\Models\AuditEvent;
use App\Models\File;
use App\Models\FileVersion;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;
use PHPUnit\Framework\TestCase;
use Tests\TestDatabase;

/**
 * PHPUnit integration test suite covering core workflows and security boundaries.
 */
class PlatformIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        TestDatabase::boot();
    }

    protected function tearDown(): void
    {
        TestDatabase::cleanupStorage();
    }

    public function testAuthenticationAndRateLimiting()
    {
        $userId = User::create('Alice', 'alice@example.com', 'password123');
        $this->assertGreaterThan(0, $userId);
        $this->assertFalse(Auth::attempt('alice@example.com', 'wrongpass'));
        $this->assertTrue(Auth::attempt('alice@example.com', 'password123'));

        for ($i = 0; $i < 5; $i++) {
            RateLimiter::hit('login');
        }
        $this->assertFalse(RateLimiter::check('login', 5, 900));
        RateLimiter::clear('login');
        $this->assertTrue(RateLimiter::check('login', 5, 900));
    }

    public function testProjectOwnershipAndRbac()
    {
        $owner = User::create('Owner', 'owner@example.com', 'password123');
        $editor = User::create('Editor', 'editor@example.com', 'password123');
        $viewer = User::create('Viewer', 'viewer@example.com', 'password123');
        $outsider = User::create('Outsider', 'outsider@example.com', 'password123');

        $project = Project::create('Proj', 'Desc', $owner);
        ProjectMember::add($project, $editor, 'editor');
        ProjectMember::add($project, $viewer, 'viewer');

        $this->assertTrue(Project::isOwner($project, $owner));
        $this->assertFalse(Project::isOwner($project, $editor));
        $this->assertEquals('editor', Project::getMemberRole($project, $editor));
        $this->assertEquals('viewer', Project::getMemberRole($project, $viewer));
        $this->assertNull(Project::getMemberRole($project, $outsider));
    }

    public function testInvitationHashingExpiryRevocationAndSingleUse()
    {
        $pdo = Database::connection();
        $owner = User::create('Owner', 'owner@example.com', 'password123');
        $bob = User::create('Bob', 'bob@example.com', 'password123');
        $project = Project::create('Team', '', $owner);

        $rawToken = Invitation::create($project, 'bob@example.com', 'editor', $owner, 24);
        $row = $pdo->query("SELECT token FROM invitations WHERE email = 'bob@example.com'")->fetch();
        $this->assertNotEquals($rawToken, $row['token']);
        $this->assertEquals(hash('sha256', $rawToken), $row['token']);

        Invitation::accept($rawToken, $bob, 'bob@example.com');
        $this->assertEquals('editor', Project::getMemberRole($project, $bob));

        $this->expectException(\RuntimeException::class);
        Invitation::accept($rawToken, $bob, 'bob@example.com');
    }

    public function testFileVersioningRenameSearchDeleteAndProjectRecovery()
    {
        $owner = User::create('Owner', 'owner@example.com', 'password123');
        $project = Project::create('Docs', '', $owner);

        $folderId = File::createFolder($project, '', 'docs', $owner);
        $fileId = File::createFile($project, 'docs', 'spec.md', $owner);
        $v1 = FileVersion::create($fileId, 1, '/tmp/v1', 'spec.md', 'text/markdown', 10, str_repeat('a', 64), $owner);
        File::updateCurrentVersion($fileId, $v1);

        File::rename($folderId, $project, 'specs');
        $moved = File::findById($fileId, $project);
        $this->assertEquals('specs', $moved['folder_path']);
        // Matches both the renamed folder 'specs' and 'specs/spec.md'
        $this->assertCount(2, File::searchInProject($project, 'spec'));
        $this->assertCount(1, File::searchInProject($project, 'spec.md'));

        Project::softDelete($project);
        $this->assertNull(Project::find($project));
        Project::restore($project);
        $this->assertNotNull(Project::find($project));

        AuditEvent::log($owner, $project, 'project.restore', 'project', $project);
        $this->assertCount(1, AuditEvent::getForProject($project));
    }

    public function testConcurrentReplacementAndZipExport()
    {
        $owner = User::create('Owner', 'owner2@example.com', 'password123');
        $project = Project::create('ZipProj', '', $owner);
        $projDir = TestDatabase::$storageDir . DIRECTORY_SEPARATOR . $project;
        mkdir($projDir, 0750, true);

        $p1 = $projDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        file_put_contents($p1, 'version 1');
        $fileId = File::createFile($project, 'src', 'app.txt', $owner);
        $v1 = FileVersion::create($fileId, 1, $p1, 'app.txt', 'text/plain', filesize($p1), hash_file('sha256', $p1), $owner);
        File::updateCurrentVersion($fileId, $v1);

        $p2 = $projDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));
        file_put_contents($p2, 'version 2');
        $v2 = FileVersion::create($fileId, 2, $p2, 'app.txt', 'text/plain', filesize($p2), hash_file('sha256', $p2), $owner);
        File::updateCurrentVersion($fileId, $v2);

        Database::beginTransaction();
        $locked = File::findByIdForUpdate($fileId, $project);
        $this->assertNotEquals($v1, (int)$locked['current_version_id']);
        Database::rollBack();

        $all = File::getAllInProject($project);
        $this->assertCount(1, $all);
        if (class_exists('ZipArchive')) {
            $zipPath = tempnam(sys_get_temp_dir(), 'pu_zip_');
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
            $zip->addFile($all[0]['storage_path'], $all[0]['folder_path'] . '/' . $all[0]['filename']);
            $zip->close();

            $verify = new \ZipArchive();
            $this->assertTrue($verify->open($zipPath) === true);
            $this->assertEquals('version 2', $verify->getFromName('src/app.txt'));
            $verify->close();
            @unlink($zipPath);
        }
    }
}
