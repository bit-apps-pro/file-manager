<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupLock;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Drive\Http\StorageException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/RestoreJobFixture.php';

/**
 * A restore runs in resumable phases; nothing live changes before the pause, and every failure after it is rolled back.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreRunnerTest extends TestCase
{
    use RestoreJobFixture;

    private const BACKUP_A_LENGTH = 600;

    protected function setUp(): void
    {
        $this->setUpRestoreFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testFullRestoreBringsBackFilesAndTables(): void
    {
        $this->startRestore(['safetyBackup' => false]);

        $record = $this->runRestore();

        $this->assertSame([RestoreJobRecord::WAITING, RestoreJobRecord::DECIDE], [$record->status(), $record->phase()]);
        $this->assertSame(str_repeat('a', self::BACKUP_A_LENGTH), file_get_contents($this->dir . '/site/wp-content/plugins/a/a.php'));
        $this->assertSame('added after the backup', file_get_contents($this->dir . '/site/wp-content/plugins/new.php'));
        $this->assertStringStartsWith('CREATE TABLE `bfmn', $this->tables()['wp_posts']);
        $this->assertSame('CREATE TABLE `wp_extra` (x)', $this->tables()['wp_extra']);
        $this->assertFileDoesNotExist($this->dir . '/site/.maintenance');
    }

    public function testNothingLiveChangesBeforeApply(): void
    {
        $tree   = $this->siteTree();
        $tables = $this->tables();
        $this->startRestore();

        $this->runRestore(0.0, static fn (RestoreJobRecord $record): bool => $record->phase() === RestoreJobRecord::APPLY_FILES);

        $this->assertSame($tree, $this->siteTree());
        $this->assertSame($tables, $this->tables());
    }

    public function testTheRunThatPausesTheSiteEndsBeforeAnyFileMoves(): void
    {
        $tree = $this->siteTree();
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore(0.0, static fn (RestoreJobRecord $record): bool => $record->phase() === RestoreJobRecord::APPLY_FILES);

        $record = $this->restoreRunner()->run(30.0);
        $paused = $this->siteTree();
        unset($paused['.maintenance']);

        $this->assertSame([RestoreJobRecord::RUNNING, RestoreJobRecord::APPLY_FILES], [$record->status(), $record->phase()]);
        $this->assertFileExists($this->dir . '/site/.maintenance');
        $this->assertSame($tree, $paused);
    }

    public function testSafetyBackupRunsFirstAndIsComplete(): void
    {
        $this->startRestore();

        $record = $this->runRestore();

        $safety = $this->jobs()->status();
        $this->assertSame(RestoreJobRecord::WAITING, $record->status());
        $this->assertSame($safety->id(), $record->safetyBackupId());
        $this->assertSame(BackupJobRecord::COMPLETE, $safety->status());
        $this->assertNotSame($this->backupId, $safety->id());
    }

    public function testSafetyBackupIsLoggedForTheAdminWhoStartedTheRestore(): void
    {
        $this->startRestore();
        $this->logged      = [];
        $this->currentUser = 0;

        $this->runRestore(0.0, static fn (RestoreJobRecord $record): bool => $record->phase() !== RestoreJobRecord::SAFETY);

        $this->assertSame(['backup.start', 'backup.complete'], array_column($this->logged, 'command'));
        $this->assertSame([7, 7], array_column($this->logged, 'userId'));
    }

    public function testSafetyBackupFailureStopsTheRestore(): void
    {
        $tree = $this->siteTree();
        $this->startRestore();
        $this->storage->uploadPartError = new RuntimeException('The drive is full.');

        $record = $this->runRestore();

        $this->assertSame(RestoreJobRecord::FAILED, $record->status());
        $this->assertStringStartsWith('The safety backup failed: ', $record->message());
        $this->assertSame($tree, $this->siteTree());
    }

    public function testDamagedPartFailsBeforeAnyLiveChange(): void
    {
        $tree                        = $this->siteTree();
        $tables                      = $this->tables();
        $part                        = 'bit-file-manager-backups/example.com/' . $this->backupId . '/wp-content-001.zip';
        $this->storage->items[$part] = substr_replace($this->storage->items[$part], 'X', 40, 1);
        $this->startRestore(['safetyBackup' => false]);

        $record = $this->runRestore();

        $this->assertSame(RestoreJobRecord::FAILED, $record->status());
        $this->assertSame('The backup could not be downloaded: The backup part wp-content-001.zip is damaged: the file does not match its checksum.', $record->message());
        $this->assertSame($tree, $this->siteTree());
        $this->assertSame($tables, $this->tables());
        $this->assertSame([], $this->tables('bfm'));
    }

    public function testFailureDuringFilesRollsBack(): void
    {
        $tree   = $this->siteTree();
        $tables = $this->tables();
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore(0.0, fn (): bool => file_get_contents($this->dir . '/site/wp-content/plugins/a/a.php') === str_repeat('a', self::BACKUP_A_LENGTH));
        $this->pauseFails = true;

        $record = $this->runRestore();

        $this->assertSame(RestoreJobRecord::FAILED, $record->status());
        $this->assertSame('The restore failed and was rolled back: The restore stopped because of an error.', $record->message());
        $this->assertSame($tree, $this->siteTree());
        $this->assertSame($tables, $this->tables());
        $this->assertSame([], $this->tables('bfm'));
    }

    public function testFailureAfterSwapRollsBackTablesAndFiles(): void
    {
        $tree             = $this->siteTree();
        $tables           = $this->tables();
        $this->flushFails = true;
        $this->startRestore(['safetyBackup' => false]);

        $record = $this->runRestore();

        $this->assertSame(RestoreJobRecord::FAILED, $record->status());
        $this->assertStringStartsWith('The restore failed and was rolled back: ', $record->message());
        $this->assertSame($tree, $this->siteTree());
        $this->assertSame($tables, $this->tables());
        $this->assertSame([], $this->tables('bfm'));
    }

    public function testKillDuringApplyResumesAndFinishes(): void
    {
        $this->startRestore(['safetyBackup' => false]);

        $record = $this->runRestore(0.0);

        $this->assertSame(RestoreJobRecord::WAITING, $record->status());
        $this->assertSame(str_repeat('a', self::BACKUP_A_LENGTH), file_get_contents($this->dir . '/site/wp-content/plugins/a/a.php'));
        $this->assertStringStartsWith('CREATE TABLE `bfmn', $this->tables()['wp_posts']);
    }

    public function testKeepDropsOldTablesAndFiles(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore();

        $record = $this->restoreJobs()->keep();

        $this->assertSame([RestoreJobRecord::COMPLETE, RestoreJobRecord::DONE], [$record->status(), $record->phase()]);
        $this->assertSame([], $this->tables('bfm'));
        $this->assertSame([], $this->restoreStore()->workFolder()->ids());
        $this->assertSame(str_repeat('a', self::BACKUP_A_LENGTH), file_get_contents($this->dir . '/site/wp-content/plugins/a/a.php'));
    }

    public function testKeepGivesBackCustomConstraintNames(): void
    {
        $this->db->objects['wp_posts']['create'] = "CREATE TABLE `wp_posts` (\n  `id` int NOT NULL,\n  CONSTRAINT `posts_self_fk` FOREIGN KEY (`id`) REFERENCES `wp_posts` (`id`)\n) ENGINE=InnoDB";
        $this->backupId = $this->jobs()->start($this->backupOptions(true, true, false))->id();
        $this->runToEnd();
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore();

        $this->restoreJobs()->keep();

        $this->assertCount(1, preg_grep('/^ALTER TABLE `wp_posts` \(no key checks\) DROP FOREIGN KEY `bfmn\w+_c1`, ADD CONSTRAINT `posts_self_fk` FOREIGN KEY \(`id`\) REFERENCES `\w+` \(`id`\)$/', $this->db->statements));
    }

    public function testUndoRestoresTheSiteBeforeTheRestore(): void
    {
        $tree   = $this->siteTree();
        $tables = $this->tables();
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore();

        $this->restoreJobs()->undo();
        $record = $this->runRestore();

        $this->assertSame([RestoreJobRecord::UNDONE, RestoreJobRecord::DONE], [$record->status(), $record->phase()]);
        $this->assertSame($tree, $this->siteTree());
        $this->assertSame($tables, $this->tables());
        $this->assertSame([], $this->tables('bfm'));
        $this->assertSame([], $this->restoreStore()->workFolder()->ids());
    }

    public function testCancelIsRefusedAfterApplyStarts(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore(0.0, static fn (RestoreJobRecord $record): bool => $record->phase() === RestoreJobRecord::APPLY_FILES);

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('The restore is changing the site now and cannot be cancelled.');

        $this->restoreJobs()->cancel();
    }

    public function testCancelWhileARunHoldsTheLockIsRefusedAfterApplyStarts(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore(0.0, static fn (RestoreJobRecord $record): bool => $record->phase() === RestoreJobRecord::APPLY_FILES);
        $lock = BackupLock::take($this->restoreStore()->folder(), false, BackupLock::RESTORE);
        $this->assertNotNull($lock);

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('The restore is changing the site now and cannot be cancelled.');

        $this->restoreJobs()->cancel();
    }

    public function testCancelBeforeApplyCleansUp(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore(0.0, static fn (RestoreJobRecord $record): bool => $record->phase() === RestoreJobRecord::IMPORT);

        $record = $this->restoreJobs()->cancel();

        $this->assertSame(RestoreJobRecord::CANCELLED, $record->status());
        $this->assertSame([], $this->tables('bfm'));
        $this->assertSame([], $this->restoreStore()->workFolder()->ids());
    }

    public function testCancelWhileARunHoldsTheLockStopsBeforeApply(): void
    {
        $tree = $this->siteTree();
        $this->startRestore(['safetyBackup' => false]);
        $this->storage->onDownloadRange = fn () => $this->restoreJobs()->cancel();

        $record = $this->restoreRunner()->run(30.0);

        $this->assertSame(RestoreJobRecord::CANCELLED, $record->status());
        $this->assertSame($tree, $this->siteTree());
        $this->assertSame([], $this->tables('bfm'));
        $this->assertSame([], $this->restoreStore()->workFolder()->ids());
    }

    public function testDriveErrorDuringFetchIsRetried(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->storage->downloadRangeError = new StorageException('The drive did not answer.');

        $record = $this->restoreRunner()->run(30.0);
        $this->assertSame(RestoreJobRecord::RUNNING, $record->status());
        $this->now += 31;

        $this->assertSame(RestoreJobRecord::WAITING, $this->runRestore()->status());
    }

    public function testStalledApplyIsRolledBack(): void
    {
        $tree = $this->siteTree();
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore(0.0, fn (): bool => file_get_contents($this->dir . '/site/wp-content/plugins/a/a.php') === str_repeat('a', self::BACKUP_A_LENGTH));
        $this->now += 1801;

        $record = $this->restoreRunner()->run(30.0);

        $this->assertSame(RestoreJobRecord::FAILED, $record->status());
        $this->assertSame('The restore failed and was rolled back: The restore stopped responding.', $record->message());
        $this->assertSame($tree, $this->siteTree());
    }

    public function testStalledUndoResumesAndFinishes(): void
    {
        $tree   = $this->siteTree();
        $tables = $this->tables();
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore();
        $this->restoreRunner()->decide(RestoreJobRecord::UNDO);
        $this->restoreRunner()->run(0.0);
        $this->now += 1801;

        $record = $this->runRestore();

        $this->assertSame([RestoreJobRecord::UNDONE, RestoreJobRecord::DONE], [$record->status(), $record->phase()]);
        $this->assertSame($tree, $this->siteTree());
        $this->assertSame($tables, $this->tables());
    }

    public function testStalledKeepResumesAndFinishes(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore();
        $this->restoreRunner()->decide(RestoreJobRecord::KEEP);
        $this->now += 1801;

        $record = $this->runRestore();

        $this->assertSame([RestoreJobRecord::COMPLETE, RestoreJobRecord::DONE], [$record->status(), $record->phase()]);
        $this->assertSame([], $this->tables('bfm'));
    }

    public function testUnchosenSourcesAreNotDownloaded(): void
    {
        $this->startRestore(['files' => false, 'safetyBackup' => false]);

        $this->runRestore();

        $databaseParts = \count(preg_grep('/^database-/', $this->backupFiles($this->backupId)));
        $this->assertSame($databaseParts, $this->storage->callCount('downloadRange'));
        $this->assertSame('changed after the backup', file_get_contents($this->dir . '/site/wp-content/plugins/a/a.php'));
    }
}
