<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Restore\RestoreJobs;
use BitApps\FM\Backup\Restore\RestoreRequests;
use BitApps\FM\Config;

\defined('ABSPATH') || exit();

/**
 * Keeps a backup or a restore moving without the browser: a non-blocking loopback request after every run, and a WP-Cron watchdog in case the loopback is lost.
 *
 * A loopback carries a token signed for one job kind, one job and one tick, so an outside caller can never start work, and a token works once.
 */
final class BackupBackgroundRunner
{
    public const CRON_HOOK = 'bitapps_fm_backup_tick';

    public const RUN_SECONDS = 20.0;

    public const WATCHDOG_SECONDS = 60;

    public const LOOPBACK_ROUTE = 'backups/run';

    private const TIME_LIMIT_SHARE = 2 / 3;

    private const LOOPBACK_TIMEOUT = 0.01;

    /**
     * @var array<string, callable(): BackgroundJobs>
     */
    private array $factories;

    private float $runSeconds;

    private SitePause $pause;

    /**
     * @param null|callable(): BackupJobs  $backups  builds the site's backup jobs when work comes; defaults to BackupJobs::forSite()
     * @param null|callable(): RestoreJobs $restores builds the site's restore jobs when work comes; defaults to RestoreJobs::forSite()
     */
    public function __construct(?callable $backups = null, ?callable $restores = null, float $runSeconds = self::RUN_SECONDS, ?SitePause $pause = null)
    {
        $this->factories = [
            BackgroundJob::BACKUP  => $backups  ?? [BackupJobs::class, 'forSite'],
            BackgroundJob::RESTORE => $restores ?? [RestoreJobs::class, 'forSite'],
        ];
        $this->runSeconds = $runSeconds;
        $this->pause      = $pause ?? SitePause::forSite();
    }

    /**
     * Hooks the watchdog event.
     */
    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'onCron'], 10, 3);
    }

    /**
     * Schedules the watchdog and sends one loopback request for a running job; a job that waits for the admin gets neither.
     */
    public function kick(BackgroundJob $job): void
    {
        if (!$job->isRunning()) {
            return;
        }

        $this->scheduleWatchdog($job);
        wp_remote_post(admin_url('admin-ajax.php'), [
            'blocking'  => false,
            'timeout'   => self::LOOPBACK_TIMEOUT,
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'headers'   => $this->pauseHeaders(),
            'body'      => [
                'action' => Config::withPrefix(self::LOOPBACK_ROUTE),
                'kind'   => $job->kind(),
                'id'     => $job->id(),
                'tick'   => $job->tick(),
                'token'  => self::token($job->kind(), $job->id(), $job->tick()),
            ],
        ]);
    }

    /**
     * Runs the job when the watchdog fires and it is still the running job; the tick only keeps the event arguments unique.
     */
    public function onCron(string $kind, string $id, int $tick): void
    {
        $jobs    = $this->jobs($kind);
        $current = $jobs === null ? null : $jobs->status();
        if ($current !== null && $current->id() === $id && $current->isRunning()) {
            $this->runAndKick($jobs, $current);
        }
    }

    /**
     * Runs the job for a loopback request; returns false (and does nothing) unless the token is valid for the running job of this kind and its current tick.
     */
    public function onLoopback(string $kind, string $id, int $tick, string $token): bool
    {
        $jobs = $this->jobs($kind);
        if ($jobs === null || !hash_equals(self::token($kind, $id, $tick), $token)) {
            return false;
        }

        $current = $jobs->status();
        if ($current === null || $current->id() !== $id || $current->tick() !== $tick || !$current->isRunning()) {
            return false;
        }

        ignore_user_abort(true);
        $this->runAndKick($jobs, $current);

        return true;
    }

    /**
     * Returns the loopback token of one job kind, job and tick.
     */
    public static function token(string $kind, string $id, int $tick): string
    {
        return hash_hmac('sha256', $kind . '-run|' . $id . '|' . $tick, wp_salt('auth'));
    }

    /**
     * Removes the watchdog and cancels a running backup; a restore is left as it is, to be finished, kept or undone after reactivation.
     */
    public function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        ($this->factories[BackgroundJob::BACKUP])()->cancel();
    }

    /**
     * Also deletes the job record, the work folders, the backup settings and any restore request (backups on drives stay).
     */
    public function uninstall(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        ($this->factories[BackgroundJob::BACKUP])()->purge();
        delete_option(BackupSettings::OPTION);
        delete_option(RestoreRequests::OPTION);
        delete_option(BackupPassphrase::OPTION);
    }

    /**
     * Returns the jobs service of this kind, or null for an unknown kind.
     */
    private function jobs(string $kind): ?BackgroundJobs
    {
        $factory = $this->factories[$kind] ?? null;

        return $factory === null ? null : $factory();
    }

    /**
     * Returns the header that lets the loopback through our own site pause; none when the site is not paused by us.
     */
    private function pauseHeaders(): array
    {
        $key = $this->pause->key();

        return $key === null ? [] : [SitePause::KEY_HEADER => $key];
    }

    /**
     * Runs the job; sends the next loopback when this run moved it, or only keeps the watchdog when another request held it.
     */
    private function runAndKick(BackgroundJobs $jobs, BackgroundJob $before): void
    {
        $after = $jobs->runFor($this->runSeconds());
        if ($after === null || !$after->isRunning()) {
            return;
        }

        $after->tick() > $before->tick() ? $this->kick($after) : $this->scheduleWatchdog($after);
    }

    /**
     * Replaces the watchdog event with one for this tick; its arguments change with every tick, as WordPress refuses an identical event within 10 minutes.
     */
    private function scheduleWatchdog(BackgroundJob $job): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_schedule_single_event(time() + self::WATCHDOG_SECONDS, self::CRON_HOOK, [$job->kind(), $job->id(), $job->tick()]);
    }

    /**
     * Returns the run length, capped to two thirds of a PHP time limit.
     */
    private function runSeconds(): float
    {
        $limit = (int) \ini_get('max_execution_time');

        return $limit > 0 ? min($this->runSeconds, $limit * self::TIME_LIMIT_SHARE) : $this->runSeconds;
    }
}
