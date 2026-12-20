<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Job\BackgroundJob;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupJobStore;
use BitApps\FM\Backup\Job\SitePause;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Backup\Restore\RestoreRequests;
use BitApps\FM\Tests\Backup\Restore\RestoreJobFixture;
use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/Restore/RestoreJobFixture.php';

/**
 * Background backup and restore runs: a watchdog cron event and a signed, single-use loopback request.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackgroundRunnerTest extends TestCase
{
    use RestoreJobFixture;

    private array $scheduled = [];

    private array $posts = [];

    private array $cleared = [];

    protected function setUp(): void
    {
        $this->setUpRestoreFixture();
        $this->scheduled = [];
        $this->posts     = [];
        $this->cleared   = [];
        WP_Mock::userFunction('wp_salt')->andReturn('test-auth-salt');
        WP_Mock::userFunction('admin_url')->andReturn('https://example.com/wp-admin/admin-ajax.php');
        WP_Mock::userFunction('wp_schedule_single_event')->andReturnUsing(function (int $time, string $hook, array $args): bool {
            $this->scheduled[] = [$hook, $args];

            return true;
        });
        WP_Mock::userFunction('wp_remote_post')->andReturnUsing(function (string $url, array $request): array {
            $this->posts[] = [$url, $request];

            return [];
        });
        WP_Mock::userFunction('wp_clear_scheduled_hook')->andReturnUsing(function (string $hook): int {
            $this->cleared[] = $hook;

            return 1;
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testKickSchedulesTickWithChangingArgs(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $this->background(0.0)->kick($record);
        $this->background(0.0)->onLoopback(BackgroundJob::BACKUP, $record->id(), 0, BackupBackgroundRunner::token(BackgroundJob::BACKUP, $record->id(), 0));

        $this->assertSame([[BackupBackgroundRunner::CRON_HOOK, [BackgroundJob::BACKUP, $record->id(), 0]], [BackupBackgroundRunner::CRON_HOOK, [BackgroundJob::BACKUP, $record->id(), 1]]], $this->scheduled);
    }

    public function testNewWatchdogReplacesTheOldOne(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->background(0.0)->kick($record);

        $this->assertSame([BackupBackgroundRunner::CRON_HOOK], $this->cleared);
        $this->assertCount(1, $this->scheduled);
    }

    public function testKickSendsASignedNonBlockingLoopback(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->background(0.0)->kick($record);

        [$url, $request] = $this->posts[0];
        $this->assertSame('https://example.com/wp-admin/admin-ajax.php', $url);
        $this->assertFalse($request['blocking']);
        $this->assertSame(['action' => 'bitapps_fm_backups/run', 'kind' => BackgroundJob::BACKUP, 'id' => $record->id(), 'tick' => 0, 'token' => BackupBackgroundRunner::token(BackgroundJob::BACKUP, $record->id(), 0)], $request['body']);
        $this->assertSame([], $request['headers']);
    }

    public function testKickDuringAPauseSendsThePauseKey(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $this->sitePause()->begin();

        $this->background(0.0)->kick($record);

        $this->assertSame([SitePause::KEY_HEADER => $this->sitePause()->key()], $this->posts[0][1]['headers']);
    }

    public function testLoopbackWithBadTokenDoesNothing(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->assertFalse($this->background(0.0)->onLoopback(BackgroundJob::BACKUP, $record->id(), 0, str_repeat('0', 64)));
        $this->assertSame(0, $this->jobs()->status()->tick());
        $this->assertSame([], $this->scheduled);
    }

    public function testLoopbackWithOldTickDoesNothing(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $this->jobs()->runFor(0.0);

        $this->assertFalse($this->background(0.0)->onLoopback(BackgroundJob::BACKUP, $record->id(), 0, BackupBackgroundRunner::token(BackgroundJob::BACKUP, $record->id(), 0)));
        $this->assertSame(1, $this->jobs()->status()->tick());
    }

    public function testLoopbackRunsAndKicksAgain(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->assertTrue($this->background(0.0)->onLoopback(BackgroundJob::BACKUP, $record->id(), 0, BackupBackgroundRunner::token(BackgroundJob::BACKUP, $record->id(), 0)));

        $this->assertSame(1, $this->jobs()->status()->tick());
        $this->assertSame([BackupBackgroundRunner::CRON_HOOK, [BackgroundJob::BACKUP, $record->id(), 1]], $this->scheduled[0]);
        $this->assertSame(1, $this->posts[0][1]['body']['tick']);
    }

    public function testCronRunsAndStopsKickingWhenComplete(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->background(30.0)->onCron(BackgroundJob::BACKUP, $record->id(), 0);

        $this->assertSame(BackupJobRecord::COMPLETE, $this->jobs()->status()->status());
        $this->assertSame([], $this->scheduled);
        $this->assertSame([], $this->posts);
    }

    public function testCronForAnotherJobDoesNothing(): void
    {
        $this->jobs()->start($this->backupOptions());

        $this->background(30.0)->onCron(BackgroundJob::BACKUP, '20261220-120000-abcdef', 0);

        $this->assertSame(0, $this->jobs()->status()->tick());
    }

    public function testBusyRunOnlyKeepsTheWatchdog(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $lock   = fopen($this->dir . '/jobs/backup.lock', 'c');
        flock($lock, LOCK_EX);

        $this->background(0.0)->onCron(BackgroundJob::BACKUP, $record->id(), 0);

        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertSame([[BackupBackgroundRunner::CRON_HOOK, [BackgroundJob::BACKUP, $record->id(), 0]]], $this->scheduled);
        $this->assertSame([], $this->posts);
    }

    public function testRestoreIsKickedAndCarriesThePauseKey(): void
    {
        $this->startRestore();
        $record = $this->runRestore(0.0, fn (): bool => $this->sitePause()->key() !== null);

        $this->background(0.0)->kick($record);

        [, $request] = $this->posts[0];
        $this->assertSame([SitePause::KEY_HEADER => $this->sitePause()->key()], $request['headers']);
        $this->assertSame(['action' => 'bitapps_fm_backups/run', 'kind' => BackgroundJob::RESTORE, 'id' => $record->id(), 'tick' => $record->tick(), 'token' => BackupBackgroundRunner::token(BackgroundJob::RESTORE, $record->id(), $record->tick())], $request['body']);
        $this->assertSame([[BackupBackgroundRunner::CRON_HOOK, [BackgroundJob::RESTORE, $record->id(), $record->tick()]]], $this->scheduled);
    }

    public function testWaitingRestoreIsNotKicked(): void
    {
        $this->startRestore();
        $record = $this->runRestore(30.0, fn (RestoreJobRecord $record): bool => $record->phase() !== RestoreJobRecord::SAFETY);

        $this->background(30.0)->onCron(BackgroundJob::RESTORE, $record->id(), $record->tick());
        $waiting = $this->restoreJobs()->status();
        $this->background(0.0)->kick($waiting);

        $this->assertSame(RestoreJobRecord::WAITING, $waiting->status());
        $this->assertSame([], $this->scheduled);
        $this->assertSame([], $this->posts);
        $this->assertFalse($this->background(0.0)->onLoopback(BackgroundJob::RESTORE, $waiting->id(), $waiting->tick(), BackupBackgroundRunner::token(BackgroundJob::RESTORE, $waiting->id(), $waiting->tick())));
    }

    public function testBackupTokenDoesNotRunARestore(): void
    {
        $record = $this->startRestore();
        $token  = BackupBackgroundRunner::token(BackgroundJob::BACKUP, $record->id(), 0);

        $this->assertFalse($this->background(0.0)->onLoopback(BackgroundJob::RESTORE, $record->id(), 0, $token));
        $this->assertFalse($this->background(0.0)->onLoopback(BackgroundJob::BACKUP, $record->id(), 0, $token));
        $this->assertSame(0, $this->restoreJobs()->status()->tick());
    }

    public function testUnknownKindDoesNothing(): void
    {
        $record = $this->startRestore();

        $this->assertFalse($this->background(0.0)->onLoopback('other', $record->id(), 0, BackupBackgroundRunner::token('other', $record->id(), 0)));
        $this->background(0.0)->onCron('other', $record->id(), 0);

        $this->assertSame(0, $this->restoreJobs()->status()->tick());
    }

    public function testWatchdogRunsARestoreAfterTheTabCloses(): void
    {
        $record = $this->startRestore();

        $this->background(30.0)->onCron(BackgroundJob::RESTORE, $record->id(), 0);

        $after = $this->restoreJobs()->status();
        $this->assertGreaterThan(0, $after->tick());
        $this->assertSame([BackupBackgroundRunner::CRON_HOOK, [BackgroundJob::RESTORE, $record->id(), $after->tick()]], $this->scheduled[0]);
        $this->assertSame(BackgroundJob::RESTORE, $this->posts[0][1]['body']['kind']);
    }

    public function testDeactivateClearsHookAndCancels(): void
    {
        $this->jobs()->start($this->backupOptions());

        $this->background(0.0)->deactivate();

        $this->assertSame([BackupBackgroundRunner::CRON_HOOK], $this->cleared);
        $this->assertSame(BackupJobRecord::CANCELLED, $this->jobs()->status()->status());
    }

    public function testUninstallDeletesOptionsAndFolder(): void
    {
        $this->jobs()->start($this->backupOptions());
        $this->options[BackupSettings::OPTION]   = ['partSizeMb' => 100, 'skipPatterns' => []];
        $this->options[RestoreRequests::OPTION]  = ['backupId' => $this->backupId];

        $this->background(0.0)->uninstall();

        $this->assertArrayNotHasKey(BackupJobStore::OPTION, $this->options);
        $this->assertArrayNotHasKey(BackupSettings::OPTION, $this->options);
        $this->assertArrayNotHasKey(RestoreRequests::OPTION, $this->options);
        $this->assertDirectoryDoesNotExist($this->dir . '/jobs');
    }

    public function testUninstallDeletesThePassphrase(): void
    {
        $this->options[BackupPassphrase::OPTION] = 'v1:sealed';

        $this->background(0.0)->uninstall();

        $this->assertArrayNotHasKey(BackupPassphrase::OPTION, $this->options);
    }

    /**
     * Returns a background runner over the test jobs, with this run length.
     */
    private function background(float $runSeconds): BackupBackgroundRunner
    {
        return new BackupBackgroundRunner(fn () => $this->jobs(), fn () => $this->restoreJobs(), $runSeconds, $this->sitePause());
    }

    /**
     * Returns the test site's pause.
     */
    private function sitePause(): SitePause
    {
        return new SitePause($this->dir . '/site', fn (): int => $this->now);
    }
}
