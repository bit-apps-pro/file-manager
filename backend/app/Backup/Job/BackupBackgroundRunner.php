<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Config;

\defined('ABSPATH') || exit();

/**
 * Keeps a backup moving without the browser: a non-blocking loopback request after every run, and a WP-Cron watchdog in case the loopback is lost.
 *
 * A loopback carries a token signed for one job and one tick, so an outside caller can never start work, and a token works once.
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
     * @var callable(): BackupJobs
     */
    private $jobsFactory;

    private float $runSeconds;

    private SitePause $pause;

    /**
     * @param null|callable(): BackupJobs $jobsFactory builds the site's backup jobs when work comes; defaults to BackupJobs::forSite()
     */
    public function __construct(?callable $jobsFactory = null, float $runSeconds = self::RUN_SECONDS, ?SitePause $pause = null)
    {
        $this->jobsFactory = $jobsFactory ?? [BackupJobs::class, 'forSite'];
        $this->runSeconds  = $runSeconds;
        $this->pause       = $pause ?? SitePause::forSite();
    }

    /**
     * Hooks the watchdog event.
     */
    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'onCron'], 10, 2);
    }

    /**
     * Schedules the watchdog and sends one loopback request for a running job.
     */
    public function kick(BackupJobRecord $job): void
    {
        $this->scheduleWatchdog($job);
        wp_remote_post(admin_url('admin-ajax.php'), [
            'blocking'  => false,
            'timeout'   => self::LOOPBACK_TIMEOUT,
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'headers'   => $this->pauseHeaders(),
            'body'      => [
                'action' => Config::withPrefix(self::LOOPBACK_ROUTE),
                'id'     => $job->id(),
                'tick'   => $job->tick(),
                'token'  => self::token($job->id(), $job->tick()),
            ],
        ]);
    }

    /**
     * Runs the job when the watchdog fires and it is still the running job; the tick only keeps the event arguments unique.
     */
    public function onCron(string $id, int $tick): void
    {
        $jobs    = ($this->jobsFactory)();
        $current = $jobs->status();
        if ($current !== null && $current->id() === $id && $current->isRunning()) {
            $this->runAndKick($jobs, $current);
        }
    }

    /**
     * Runs the job for a loopback request; returns false (and does nothing) unless the token is valid for the running job and its current tick.
     */
    public function onLoopback(string $id, int $tick, string $token): bool
    {
        if (!hash_equals(self::token($id, $tick), $token)) {
            return false;
        }

        $jobs    = ($this->jobsFactory)();
        $current = $jobs->status();
        if ($current === null || $current->id() !== $id || $current->tick() !== $tick || !$current->isRunning()) {
            return false;
        }

        ignore_user_abort(true);
        $this->runAndKick($jobs, $current);

        return true;
    }

    /**
     * Returns the loopback token of one job and tick.
     */
    public static function token(string $id, int $tick): string
    {
        return hash_hmac('sha256', 'backup-run|' . $id . '|' . $tick, wp_salt('auth'));
    }

    /**
     * Removes the watchdog and cancels a running backup.
     */
    public function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        ($this->jobsFactory)()->cancel();
    }

    /**
     * Also deletes the job record, the work folders and the backup settings (backups on drives stay).
     */
    public function uninstall(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        ($this->jobsFactory)()->purge();
        delete_option(BackupSettings::OPTION);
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
    private function runAndKick(BackupJobs $jobs, BackupJobRecord $before): void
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
    private function scheduleWatchdog(BackupJobRecord $job): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        wp_schedule_single_event(time() + self::WATCHDOG_SECONDS, self::CRON_HOOK, [$job->id(), $job->tick()]);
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
