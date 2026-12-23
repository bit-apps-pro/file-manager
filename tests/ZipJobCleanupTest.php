<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\ZipJobCleanup;
use BitApps\FM\Providers\FileManager\Zip\ZipJobId;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecord;

/**
 * Cleanup of old zip jobs and orphan job folders: age cut-off, busy jobs, and paths outside the jobs folder.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipJobCleanupTest extends ZipJobTestCase
{
    private const USER_C = 9;

    private string $savedErrorLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedErrorLog = (string) \ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->savedErrorLog);
        parent::tearDown();
    }

    public function testOldRunningFinishedAndFailedJobsAreDeleted(): void
    {
        $this->startJob(self::USER_A);
        $finished = $this->service(self::USER_B)->step($this->startJob(self::USER_B)->id());
        $this->saveFailedJob(self::USER_C, time());
        $this->assertSame(ZipJobRecord::FINISHED, $finished->status());

        $this->cleanup()->run(time() + ZipJobCleanup::MAX_AGE_SECONDS + 5);

        $this->assertSame([], $this->records->all());
        $this->assertSame([], $this->jobFolders());
    }

    public function testJobUnchangedForExactlyTheMaxAgeIsKept(): void
    {
        $record = $this->startJob();

        $this->cleanup()->run($record->updatedAt() + ZipJobCleanup::MAX_AGE_SECONDS);

        $this->assertNotNull($this->store->forUser(self::USER_A));
        $this->assertSame([$record->id()], $this->jobFolders());
    }

    public function testBusyJobIsSkippedAndDeletedOnceReleased(): void
    {
        $record = $this->startJob();
        $writer = ResumableZipWriter::open($this->folder->jobDir($record->id()), self::SECRET);

        try {
            $this->cleanup()->run(time() + ZipJobCleanup::MAX_AGE_SECONDS + 5);
            $this->assertNotNull($this->store->forUser(self::USER_A));
            $this->assertSame([$record->id()], $this->jobFolders());
        } finally {
            $writer->close();
        }

        $this->cleanup()->run(time() + ZipJobCleanup::MAX_AGE_SECONDS + 5);

        $this->assertNull($this->store->forUser(self::USER_A));
        $this->assertSame([], $this->jobFolders());
    }

    public function testOldOrphanFolderIsDeletedAndNewOneKept(): void
    {
        $old = $this->makeOrphan(time() - ZipJobCleanup::MAX_AGE_SECONDS - 5);
        $new = $this->makeOrphan(time());

        $this->cleanup()->run(time());

        $this->assertSame([$new], $this->jobFolders());
        $this->assertDirectoryDoesNotExist($this->folder->jobDir($old));
    }

    public function testBusyOrphanFolderIsKept(): void
    {
        $id   = $this->makeOrphan(time() - ZipJobCleanup::MAX_AGE_SECONDS - 5);
        $lock = fopen($this->folder->jobDir($id) . '/job.lock', 'c');
        flock($lock, LOCK_EX);

        try {
            $this->cleanup()->run(time());
        } finally {
            fclose($lock);
        }

        $this->assertSame([$id], $this->jobFolders());
    }

    public function testLinksInsideJobFoldersAreDeletedWithoutTouchingTheirTargets(): void
    {
        $outside = $this->makeOutsideFolder();
        $record  = $this->startJob();
        symlink($outside, $this->folder->jobDir($record->id()) . '/dir-link');
        $orphan = $this->makeOrphan(time());
        symlink($outside . '/secret.txt', $this->folder->jobDir($orphan) . '/file-link');
        mkdir($this->tempDir . '/uploads/keep');
        file_put_contents($this->tempDir . '/uploads/keep/k.txt', 'k');

        $this->cleanup()->run(time() + ZipJobCleanup::MAX_AGE_SECONDS + 5);

        $this->assertSame([], $this->jobFolders());
        $this->assertSame('secret', file_get_contents($outside . '/secret.txt'));
        $this->assertFileExists($this->tempDir . '/uploads/keep/k.txt');
        $this->assertDirectoryExists($this->jobsDir);
    }

    public function testJobFolderThatIsALinkIsRefusedAndOtherJobsAreStillDeleted(): void
    {
        $outside = $this->makeOutsideFolder();
        $linked  = ZipJobRecord::create(ZipJobId::generate(), self::USER_B, 'l.zip', time(), $this->root, self::TARGETS);
        $this->store->save($linked);
        $this->startJob(self::USER_A);
        symlink($outside, $this->folder->jobDir($linked->id()));

        $this->cleanup()->run(time() + ZipJobCleanup::MAX_AGE_SECONDS + 5);

        $this->assertSame([], $this->records->all());
        $this->assertSame([], $this->jobFolders());
        $this->assertTrue(is_link($this->folder->jobDir($linked->id())));
        $this->assertSame('secret', file_get_contents($outside . '/secret.txt'));
    }

    /**
     * Returns a cleanup over the test store.
     */
    private function cleanup(): ZipJobCleanup
    {
        return new ZipJobCleanup($this->store);
    }

    /**
     * Stores a failed job record (failed jobs have no folder).
     */
    private function saveFailedJob(int $userId, int $now): void
    {
        $record = ZipJobRecord::create(ZipJobId::generate(), $userId, 'f.zip', $now, $this->root, self::TARGETS);
        $this->store->save($record->withStatus(ZipJobRecord::FAILED, $now));
    }

    /**
     * Creates a job folder with no record, last changed at the given time, and returns its ID.
     */
    private function makeOrphan(int $modifiedAt): string
    {
        $this->folder->prepare();
        $id = ZipJobId::generate();
        mkdir($this->folder->jobDir($id), 0700);
        file_put_contents($this->folder->jobDir($id) . '/archive.zip', 'zip');
        touch($this->folder->jobDir($id), $modifiedAt);

        return $id;
    }

    /**
     * Creates a folder outside the jobs folder with one file, and returns its path.
     */
    private function makeOutsideFolder(): string
    {
        $outside = $this->tempDir . '/outside';
        mkdir($outside, 0700);
        file_put_contents($outside . '/secret.txt', 'secret');

        return $outside;
    }
}
