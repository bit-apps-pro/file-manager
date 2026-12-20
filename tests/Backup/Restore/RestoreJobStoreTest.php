<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Backup\Restore\RestoreJobStore;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';

/**
 * The restore job record lives in a signed file, so it survives the database swap.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreJobStoreTest extends TestCase
{
    use BackupTempDir;

    private const ID = '20261220-160000-c0ffee';

    private const BACKUP_ID = '20261220-153000-a1b2c3';

    private int $now = 1797760800;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testRecordRoundTripsThroughTheSignedFile(): void
    {
        $record = RestoreJobRecord::started(self::ID, self::BACKUP_ID, 4, $this->now)
            ->withProgress(RestoreJobRecord::FETCH, 10, 40, 2)
            ->withSafetyBackup('20261220-155900-beef01')
            ->touched($this->now + 5, 3);

        $this->store()->save($record);

        $this->assertEquals($record, $this->store()->current());
        $this->assertTrue(is_file($this->dir . '/jobs/' . RestoreJobStore::FILE));
    }

    public function testNoFileIsNoJob(): void
    {
        $this->assertNull($this->store()->current());
    }

    public function testTamperedFileReadsAsNoJob(): void
    {
        $this->store()->save(RestoreJobRecord::started(self::ID, self::BACKUP_ID, 4, $this->now));
        $file = $this->dir . '/jobs/' . RestoreJobStore::FILE;
        file_put_contents($file, str_replace('"running"', '"complete"', (string) file_get_contents($file)));

        $this->assertNull($this->store()->current());
    }

    public function testOtherSiteKeysReadAsNoJob(): void
    {
        $this->store()->save(RestoreJobRecord::started(self::ID, self::BACKUP_ID, 4, $this->now));

        $this->assertNull((new RestoreJobStore($this->folder(), 'other-secret', fn (): int => $this->now))->current());
    }

    public function testRunningJobStallsAfterHalfAnHour(): void
    {
        $this->store()->save(RestoreJobRecord::started(self::ID, self::BACKUP_ID, 4, $this->now));
        $this->now += 1801;

        $this->assertSame(RestoreJobRecord::STALLED, $this->store()->current()->status());
    }

    public function testWaitingJobNeverStalls(): void
    {
        $this->store()->save(RestoreJobRecord::started(self::ID, self::BACKUP_ID, 4, $this->now)->withStatus(RestoreJobRecord::WAITING));
        $this->now += 86400;

        $record = $this->store()->current();
        $this->assertSame(RestoreJobRecord::WAITING, $record->status());
        $this->assertTrue($record->isActive());
    }

    public function testClearRemovesTheJob(): void
    {
        $this->store()->save(RestoreJobRecord::started(self::ID, self::BACKUP_ID, 4, $this->now));

        $this->store()->clear();

        $this->assertNull($this->store()->current());
    }

    public function testPublicArrayHasNoPaths(): void
    {
        $record = RestoreJobRecord::started(self::ID, self::BACKUP_ID, 4, $this->now)->withProgress(RestoreJobRecord::IMPORT, 50, 200, 1);

        $this->assertSame(
            ['id', 'backupId', 'driveId', 'status', 'phase', 'percent', 'warningCount', 'message', 'safetyBackupId', 'startedAt', 'updatedAt'],
            array_keys($record->toPublicArray())
        );
        $this->assertSame(25, $record->toPublicArray()['percent']);
    }

    public function testRecordWithABadIdIsNoRecord(): void
    {
        $this->assertNull(RestoreJobRecord::fromArray(['id' => '../x', 'backupId' => self::BACKUP_ID]));
        $this->assertNull(RestoreJobRecord::fromArray(['id' => self::ID, 'backupId' => 'x']));
    }

    /**
     * Returns the store over the temp jobs folder.
     */
    private function store(): RestoreJobStore
    {
        return new RestoreJobStore($this->folder(), 'restore-test-secret', fn (): int => $this->now);
    }

    /**
     * Returns the temp jobs folder.
     */
    private function folder(): ZipJobFolder
    {
        return new ZipJobFolder($this->dir . '/jobs', null, [BackupId::class, 'isValid']);
    }
}
