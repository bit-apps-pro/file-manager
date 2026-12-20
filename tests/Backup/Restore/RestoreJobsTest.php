<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Job\BackupBusy;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestoreJobFixture.php';

/**
 * Starting a restore is refused while another job holds the site; keep and undo only answer a waiting restore.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreJobsTest extends TestCase
{
    use RestoreJobFixture;

    protected function setUp(): void
    {
        $this->setUpRestoreFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testStartCreatesARunningRestore(): void
    {
        $record = $this->startRestore();

        $this->assertSame([RestoreJobRecord::RUNNING, RestoreJobRecord::SAFETY], [$record->status(), $record->phase()]);
        $this->assertSame($this->backupId, $record->backupId());
        $this->assertSame([$record->id()], $this->restoreStore()->workFolder()->ids());
    }

    public function testSecondStartIsBusy(): void
    {
        $this->startRestore();

        $this->expectException(BackupBusy::class);
        $this->expectExceptionMessage('A restore is in progress. Wait until it ends, or keep or undo it first.');
        $this->startRestore();
    }

    public function testStartIsBusyWhileABackupRuns(): void
    {
        $this->jobs()->start($this->backupOptions());

        $this->expectException(BackupBusy::class);
        $this->expectExceptionMessage('A backup is running. Wait until it ends.');
        $this->startRestore();
    }

    public function testBadBackupIdIsRefusedBeforeTheDrive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->restoreJobs()->start($this->driveId, '../x', [], '');
    }

    public function testMissingBackupIsRefused(): void
    {
        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('This backup is not complete or its manifest cannot be read.');

        $this->restoreJobs()->start($this->driveId, '20261220-153000-ffffff', [], '');
    }

    public function testKeepIsRefusedWhileTheRestoreRuns(): void
    {
        $this->startRestore();

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('Keep or undo is possible only while the restore waits for your choice.');
        $this->restoreJobs()->keep();
    }

    public function testUndoWaitsWhenTheSiteCannotBePaused(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore();
        file_put_contents($this->dir . '/site/.maintenance', '<?php $upgrading = 1;');

        try {
            $this->restoreJobs()->undo();
            $this->fail('Undo ran without a pause.');
        } catch (BackupRefused $e) {
            $this->assertSame('The site could not be paused: another maintenance is running. Nothing was changed.', $e->getMessage());
        }

        $this->assertSame(RestoreJobRecord::WAITING, $this->restoreJobs()->status()->status());
    }
}
