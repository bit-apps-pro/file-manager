<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\Job\BackupJobRecord;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/BackupJobFixture.php';

/**
 * The log rows of a backup: one start row and exactly one end row, with the user who started it.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupLogTest extends TestCase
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

    public function testStartAndCompleteAreLoggedForTheUserWhoStarted(): void
    {
        $id                = $this->jobs()->start($this->backupOptions())->id();
        $this->currentUser = 0;

        $this->runToEnd(0.0);
        $this->runner()->run(1.0);

        $this->assertSame(['backup.start', 'backup.complete'], array_column($this->logged, 'command'));
        $this->assertSame([7, 7], array_column($this->logged, 'userId'));
        $this->assertSame(['s3', 's3'], array_column($this->logged, 'service'));
        $this->assertSame(['Backups', 'Backups'], array_column($this->logged, 'drive'));
        $this->assertSame(['Backup ID: ' . $id], $this->logged[0]['notes']);
        $this->assertSame(['Backup ID: ' . $id], $this->logged[1]['notes']);
    }

    public function testFailureIsLoggedOnceWithItsMessage(): void
    {
        $id                             = $this->jobs()->start($this->backupOptions())->id();
        $this->storage->uploadPartError = new RuntimeException('down');
        $this->currentUser              = 0;

        $this->runToEnd();

        $this->assertSame(['backup.start', 'backup.failed'], array_column($this->logged, 'command'));
        $this->assertSame(7, $this->logged[1]['userId']);
        $this->assertSame(['Backup ID: ' . $id, 'The backup stopped because of an error. Try again.'], $this->logged[1]['notes']);
    }

    public function testCancelIsLoggedOnceForTheCurrentUser(): void
    {
        $id = $this->jobs()->start($this->backupOptions())->id();

        $this->jobs()->cancel();
        $this->jobs()->cancel();

        $this->assertSame(['backup.start', 'backup.cancelled'], array_column($this->logged, 'command'));
        $this->assertNull($this->logged[1]['userId']);
        $this->assertSame(['Backup ID: ' . $id], $this->logged[1]['notes']);
    }

    public function testCompleteAfterALostSaveIsLogged(): void
    {
        $running = $this->jobs()->start($this->backupOptions());
        $this->runToEnd();
        $this->store()->save($running);
        $this->logged = [];

        $this->runner()->run(30.0);

        $this->assertSame(['backup.complete'], array_column($this->logged, 'command'));
        $this->assertSame(['Backup ID: ' . $running->id()], $this->logged[0]['notes']);
    }

    public function testWarningsWithoutTheirTextsAreCounted(): void
    {
        $record       = $this->jobs()->start($this->backupOptions());
        $this->logged = [];

        $this->backupLog()->completed($record, [], 3, null);

        $this->assertSame(['Backup ID: ' . $record->id(), 'Warnings: 3'], $this->logged[0]['notes']);
    }

    public function testFailureOfARemovedDriveNamesItsNumber(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $this->jobFolder()->delete($record->id());
        $this->drives->delete($this->driveId);

        $this->runner()->run(30.0);

        $this->assertSame('backup.failed', $this->logged[1]['command']);
        $this->assertSame(['', '#' . $this->driveId], [$this->logged[1]['service'], $this->logged[1]['drive']]);
    }

    public function testCompleteSaysHowLongTheSiteWasPaused(): void
    {
        $id = $this->jobs()->start($this->pausingOptions())->id();

        $this->runToEnd(0.0, function (BackupJobRecord $record): void {
            $this->now += $record->phase() === BackupJobRecord::DATABASE ? 2 : 0;
        });

        $notes = $this->logged[1]['notes'];
        $this->assertSame('Backup ID: ' . $id, $notes[0]);
        $this->assertMatchesRegularExpression('/^The site was paused for about [1-9][0-9]* s\.$/', $notes[1]);
        $this->assertCount(2, $notes);
    }

    public function testAShortPauseCountsAsOneSecond(): void
    {
        $this->jobs()->start($this->pausingOptions());

        $this->runToEnd();

        $this->assertSame('The site was paused for about 1 s.', $this->logged[1]['notes'][1]);
    }

    public function testCompleteSaysWhyTheSiteWasNotPaused(): void
    {
        file_put_contents($this->dir . '/site/.maintenance', '<?php $upgrading = 1;');
        $id = $this->jobs()->start($this->pausingOptions())->id();

        $this->runToEnd();

        $this->assertSame(['Backup ID: ' . $id, 'The site was not paused: another maintenance is running.'], $this->logged[1]['notes']);
    }

    public function testCompleteListsTenWarningsAndCountsTheRest(): void
    {
        $record       = $this->jobs()->start($this->backupOptions());
        $this->logged = [];
        $warnings     = array_map(static fn (int $number): string => 'Warning ' . $number, range(1, 12));

        $this->backupLog()->completed($record, $warnings, 15, null);

        $this->assertSame(
            array_merge(['Backup ID: ' . $record->id()], \array_slice($warnings, 0, 10), ['and 5 more']),
            $this->logged[0]['notes']
        );
    }

    public function testStartedByIsKeptAndOldRecordsStillLoad(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $stored = $record->toArray();

        $this->assertSame(7, BackupJobRecord::fromArray($stored)->startedBy());
        $this->assertArrayNotHasKey('startedBy', $record->toPublicArray());
        unset($stored['startedBy']);
        $this->assertSame(0, BackupJobRecord::fromArray($stored)->startedBy());
    }

    /**
     * Returns options for a full backup that pauses the site.
     */
    private function pausingOptions(): BackupOptions
    {
        return new BackupOptions($this->driveId, true, true, true, [], 1024);
    }
}
