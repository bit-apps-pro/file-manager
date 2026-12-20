<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupJobStore;
use BitApps\FM\Backup\Job\SitePause;
use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/BackupJobFixture.php';

/**
 * Background backup runs: a watchdog cron event and a signed, single-use loopback request.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackgroundRunnerTest extends TestCase
{
    use BackupJobFixture;

    private array $scheduled = [];

    private array $posts = [];

    private array $cleared = [];

    protected function setUp(): void
    {
        $this->setUpBackupFixture();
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
        $this->background(0.0)->onLoopback($record->id(), 0, BackupBackgroundRunner::token($record->id(), 0));

        $this->assertSame([[BackupBackgroundRunner::CRON_HOOK, [$record->id(), 0]], [BackupBackgroundRunner::CRON_HOOK, [$record->id(), 1]]], $this->scheduled);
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
        $this->assertSame(['action' => 'bitapps_fm_backups/run', 'id' => $record->id(), 'tick' => 0, 'token' => BackupBackgroundRunner::token($record->id(), 0)], $request['body']);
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

        $this->assertFalse($this->background(0.0)->onLoopback($record->id(), 0, str_repeat('0', 64)));
        $this->assertSame(0, $this->jobs()->status()->tick());
        $this->assertSame([], $this->scheduled);
    }

    public function testLoopbackWithOldTickDoesNothing(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $this->jobs()->runFor(0.0);

        $this->assertFalse($this->background(0.0)->onLoopback($record->id(), 0, BackupBackgroundRunner::token($record->id(), 0)));
        $this->assertSame(1, $this->jobs()->status()->tick());
    }

    public function testLoopbackRunsAndKicksAgain(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->assertTrue($this->background(0.0)->onLoopback($record->id(), 0, BackupBackgroundRunner::token($record->id(), 0)));

        $this->assertSame(1, $this->jobs()->status()->tick());
        $this->assertSame([BackupBackgroundRunner::CRON_HOOK, [$record->id(), 1]], $this->scheduled[0]);
        $this->assertSame(1, $this->posts[0][1]['body']['tick']);
    }

    public function testCronRunsAndStopsKickingWhenComplete(): void
    {
        $record = $this->jobs()->start($this->backupOptions());

        $this->background(30.0)->onCron($record->id(), 0);

        $this->assertSame(BackupJobRecord::COMPLETE, $this->jobs()->status()->status());
        $this->assertSame([], $this->scheduled);
        $this->assertSame([], $this->posts);
    }

    public function testCronForAnotherJobDoesNothing(): void
    {
        $this->jobs()->start($this->backupOptions());

        $this->background(30.0)->onCron('20261220-120000-abcdef', 0);

        $this->assertSame(0, $this->jobs()->status()->tick());
    }

    public function testBusyRunOnlyKeepsTheWatchdog(): void
    {
        $record = $this->jobs()->start($this->backupOptions());
        $lock   = fopen($this->dir . '/jobs/backup.lock', 'c');
        flock($lock, LOCK_EX);

        $this->background(0.0)->onCron($record->id(), 0);

        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertSame([[BackupBackgroundRunner::CRON_HOOK, [$record->id(), 0]]], $this->scheduled);
        $this->assertSame([], $this->posts);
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
        $this->options[BackupSettings::OPTION] = ['partSizeMb' => 100, 'skipPatterns' => []];

        $this->background(0.0)->uninstall();

        $this->assertArrayNotHasKey(BackupJobStore::OPTION, $this->options);
        $this->assertArrayNotHasKey(BackupSettings::OPTION, $this->options);
        $this->assertDirectoryDoesNotExist($this->dir . '/jobs');
    }

    /**
     * Returns a background runner over the test jobs, with this run length.
     */
    private function background(float $runSeconds): BackupBackgroundRunner
    {
        return new BackupBackgroundRunner(fn () => $this->jobs(), $runSeconds, $this->sitePause());
    }

    private function sitePause(): SitePause
    {
        return new SitePause($this->dir . '/site', fn (): int => $this->now);
    }
}
