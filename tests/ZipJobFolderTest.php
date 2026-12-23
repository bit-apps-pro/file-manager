<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Providers\FileManager\Zip\ZipJobException;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Providers\FileManager\Zip\ZipJobId;
use UnexpectedValueException;

require_once __DIR__ . '/ZipJobTestCase.php';

/**
 * S4, S10: the jobs folder is hardened, and deletes stay inside it: links are refused or removed as links, never followed.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipJobFolderTest extends ZipJobTestCase
{
    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();
        $this->outside = $this->tempDir . '/outside';
        mkdir($this->outside);
        file_put_contents($this->outside . '/keep.txt', 'keep');
    }

    public function testPrepareCreatesAnOwnerOnlyHardenedFolder(): void
    {
        $this->folder->prepare();

        $this->assertSame(0700, fileperms($this->jobsDir) & 0777);
        $this->assertFileExists($this->jobsDir . '/index.php');
        $this->assertStringContainsString('Require all denied', file_get_contents($this->jobsDir . '/.htaccess'));
    }

    public function testDeleteRemovesAJobFolderAndItsContent(): void
    {
        $id  = $this->makeJobDir();
        $dir = $this->folder->jobDir($id);
        mkdir($dir . '/sub');
        file_put_contents($dir . '/sub/file', 'x');

        $this->folder->delete($id);

        $this->assertDirectoryDoesNotExist($dir);
    }

    public function testDeleteOfAMissingJobIsFine(): void
    {
        $this->folder->prepare();

        $this->folder->delete(ZipJobId::generate());

        $this->assertDirectoryExists($this->jobsDir);
    }

    public function testDeleteRefusesABadId(): void
    {
        $this->folder->prepare();
        mkdir($this->jobsDir . '/x');

        try {
            $this->folder->delete('../outside');
            $this->fail('A bad ID must be refused.');
        } catch (ZipJobException $e) {
            $this->assertSame(ZipJobException::INVALID_ID, $e->reason());
        }

        $this->assertFileExists($this->outside . '/keep.txt');
    }

    public function testDeleteRefusesAJobFolderThatIsALink(): void
    {
        $this->folder->prepare();
        $id = ZipJobId::generate();
        symlink($this->outside, $this->jobsDir . '/' . $id);

        $this->expectException(UnexpectedValueException::class);

        try {
            $this->folder->delete($id);
        } finally {
            $this->assertFileExists($this->outside . '/keep.txt');
        }
    }

    public function testDeleteRemovesLinksInsideAJobWithoutFollowingThem(): void
    {
        $id  = $this->makeJobDir();
        $dir = $this->folder->jobDir($id);
        symlink($this->outside, $dir . '/folder-link');
        symlink($this->outside . '/keep.txt', $dir . '/file-link');

        $this->folder->delete($id);

        $this->assertDirectoryDoesNotExist($dir);
        $this->assertFileExists($this->outside . '/keep.txt');
    }

    public function testDeleteRefusesWhenTheJobsFolderIsALink(): void
    {
        mkdir(\dirname($this->jobsDir), 0700, true);
        $id = ZipJobId::generate();
        mkdir($this->outside . '/' . $id);
        symlink($this->outside, $this->jobsDir);

        $this->expectException(UnexpectedValueException::class);

        try {
            $this->folder->delete($id);
        } finally {
            $this->assertDirectoryExists($this->outside . '/' . $id);
        }
    }

    public function testDeleteAllRefusesWhenTheJobsFolderIsALink(): void
    {
        mkdir(\dirname($this->jobsDir), 0700, true);
        symlink($this->outside, $this->jobsDir);

        $this->expectException(UnexpectedValueException::class);

        try {
            $this->folder->deleteAll();
        } finally {
            $this->assertFileExists($this->outside . '/keep.txt');
        }
    }

    public function testIdsListOnlyRealJobFolders(): void
    {
        $id = $this->makeJobDir();
        mkdir($this->jobsDir . '/not-a-job');
        mkdir($this->jobsDir . '/' . strtoupper(ZipJobId::generate()));
        touch($this->jobsDir . '/' . ZipJobId::generate());
        symlink($this->outside, $this->jobsDir . '/' . ZipJobId::generate());

        $this->assertSame([$id], $this->folder->ids());
    }

    public function testFreeBytesIsUnknownWhenTheHostDoesNotTell(): void
    {
        $this->freeSpace = false;

        $this->assertNull($this->folder->freeBytes());
    }

    public function testFreeBytesIsTheReportedSpace(): void
    {
        $this->freeSpace = 12345.0;

        $this->assertSame(12345, $this->folder->freeBytes());
    }

    public function testSystemDiskFreeSpaceReadsTheDisk(): void
    {
        $this->assertIsFloat(ZipJobFolder::systemDiskFreeSpace($this->tempDir));
    }

    public function testCustomIdCheck(): void
    {
        $folder = new ZipJobFolder($this->jobsDir, null, [BackupId::class, 'isValid']);
        $folder->prepare();
        $backupId = BackupId::create(1766246400);
        mkdir($folder->jobDir($backupId));

        $this->assertSame([$backupId], $folder->ids());
        foreach (['../x', ZipJobId::generate()] as $badId) {
            try {
                $folder->jobDir($badId);
                $this->fail('An ID in the wrong form must be refused: ' . $badId);
            } catch (ZipJobException $e) {
                $this->assertSame(ZipJobException::INVALID_ID, $e->reason());
            }
        }
    }

    /**
     * Creates an empty job folder and returns its ID.
     */
    private function makeJobDir(): string
    {
        $this->folder->prepare();
        $id = ZipJobId::generate();
        mkdir($this->folder->jobDir($id));

        return $id;
    }
}
