<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Job\BackupBusy;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BackupJobFixture.php';

/**
 * Starting, stepping, stalling and cancelling the one backup job of a site.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupJobsTest extends TestCase
{
    use BackupJobFixture;

    protected function setUp(): void
    {
        $this->setUpBackupFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testStartCreatesARunningJob(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->assertSame(BackupJobRecord::RUNNING, $record->status());
        $this->assertSame(BackupJobRecord::SCAN, $record->phase());
        $this->assertSame([$record->id()], $this->jobFolder()->ids());
        $this->assertEquals($record, $this->jobs()->status());
        $this->assertSame(
            ['id', 'driveId', 'status', 'phase', 'percent', 'warningCount', 'message', 'startedAt', 'updatedAt'],
            array_keys($record->toPublicArray())
        );
    }

    public function testSecondStartIsBusy(): void
    {
        $this->jobs()->start($this->backupOptions());

        $this->expectException(BackupBusy::class);
        $this->expectExceptionMessage('A backup is already running.');
        $this->jobs()->start($this->backupOptions());
    }

    public function testBackupIsRefusedWhileARestoreIsActive(): void
    {
        $this->restoreStore()->save(RestoreJobRecord::started('20261220-160000-c0ffee', '20261220-153000-a1b2c3', $this->driveId, $this->now)->withStatus(RestoreJobRecord::WAITING));

        $this->expectException(BackupBusy::class);
        $this->expectExceptionMessage('A restore is in progress. Wait until it ends, or keep or undo it first.');
        $this->jobs()->start($this->backupOptions());
    }

    public function testBackupStartsAfterARestoreEnded(): void
    {
        $this->restoreStore()->save(RestoreJobRecord::started('20261220-160000-c0ffee', '20261220-153000-a1b2c3', $this->driveId, $this->now)->withStatus(RestoreJobRecord::COMPLETE));

        $this->assertSame(BackupJobRecord::RUNNING, $this->jobs()->start($this->backupOptions())->status());
    }

    public function testStalledJobIsReplaced(): void
    {
        $old = $this->jobs()->start($this->backupOptions());
        $this->jobs()->runFor(0.0);
        $this->now += 1801;
        $this->assertSame(BackupJobRecord::STALLED, $this->jobs()->status()->status());

        $new = $this->jobs()->start($this->backupOptions());

        $this->assertNotSame($old->id(), $new->id());
        $this->assertSame([$new->id()], $this->jobFolder()->ids());
    }

    public function testNotEnoughDiskRefused(): void
    {
        $this->diskFree = 2 * 1024 + 50 * 1048576 - 1;

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('Not enough free disk space for a backup part. Free some space or lower the part size.');
        $this->jobs()->start($this->backupOptions());
    }

    public function testEncryptedBackupNeedsOneMorePartOfDisk(): void
    {
        $this->sitePassphrase()->set('the test passphrase 1');
        $this->diskFree = 2 * 1024 + 50 * 1048576;
        $this->jobs()->start($this->backupOptions());
        $this->jobs()->cancel();

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('Not enough free disk space for a backup part. Free some space or lower the part size.');

        $this->jobs()->start($this->backupOptions(true, true, true));
    }

    public function testMultisiteRefused(): void
    {
        $this->multisite = true;

        $this->expectException(BackupRefused::class);
        $this->jobs()->start($this->backupOptions());
    }

    public function testDisconnectedDriveRefused(): void
    {
        $this->drives->save(new DriveRecord($this->driveId, 'Backups', 's3', DriveStatus::NEEDS_RECONNECT, [], '', [], 1));

        $this->expectException(BackupRefused::class);
        $this->jobs()->start($this->backupOptions());
    }

    public function testBusyLockReturnsRecordUnchanged(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $lock   = fopen($this->dir . '/jobs/backup.lock', 'c');
        flock($lock, LOCK_EX);
        $this->now += 5;

        $stepped = $this->jobs()->step();

        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertEquals($record, $stepped);
    }

    public function testStepAdvancesAndCountsTicks(): void
    {
        $this->jobs()->start($this->backupOptions());
        $this->now += 5;

        $first  = $this->jobs()->runFor(0.0);
        $second = $this->jobs()->runFor(0.0);

        $this->assertSame(1, $first->tick());
        $this->assertSame(2, $second->tick());
        $this->assertSame($this->now, $second->updatedAt());
    }

    public function testStepFinishesASmallBackup(): void
    {
        $this->jobs()->start($this->backupOptions());

        $this->assertSame(BackupJobRecord::COMPLETE, $this->jobs()->step()->status());
    }

    public function testNothingToStepOrCancelWithoutAJob(): void
    {
        $this->assertNull($this->jobs()->step());
        $this->assertNull($this->jobs()->runFor(1.0));
        $this->assertNull($this->jobs()->cancel());
        $this->assertNull($this->jobs()->status());
    }
}
