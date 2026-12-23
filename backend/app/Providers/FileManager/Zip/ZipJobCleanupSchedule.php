<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use UnexpectedValueException;

\defined('ABSPATH') || exit();

/**
 * When zip job cleanup runs: daily by WP-Cron, before a job starts (at most every few minutes), and on deactivate and uninstall.
 *
 * Every value is per site: the cron event, the throttle transient, the job records and the jobs folder.
 */
final class ZipJobCleanupSchedule
{
    public const CRON_HOOK = 'bitapps_fm_zip_job_cleanup';

    public const RECURRENCE = 'daily';

    public const LAST_RUN_KEY = 'bitapps_fm_zip_job_cleanup_ran';

    public const THROTTLE_SECONDS = 300;

    /**
     * @var callable(): ZipJobStore
     */
    private $storeFactory;

    /**
     * @param null|callable(): ZipJobStore $storeFactory returns the current site's store; defaults to ZipJobStore::forSite()
     */
    public function __construct(?callable $storeFactory = null)
    {
        $this->storeFactory = $storeFactory ?? [ZipJobStore::class, 'forSite'];
    }

    /**
     * Hooks the daily cleanup and schedules it when missing (a site of a network that never ran activation, or a lost event).
     */
    public function register(): void
    {
        add_action(self::CRON_HOOK, [$this, 'run']);
        $this->schedule();
    }

    /**
     * Schedules the daily cleanup on the current site unless it is already scheduled.
     */
    public function schedule(): void
    {
        if (wp_next_scheduled(self::CRON_HOOK) === false) {
            wp_schedule_event(time(), self::RECURRENCE, self::CRON_HOOK);
        }
    }

    /**
     * Deletes the current site's old jobs and orphan job folders.
     */
    public function run(): void
    {
        (new ZipJobCleanup(($this->storeFactory)()))->run(time());
    }

    /**
     * Runs the cleanup unless it ran on this site in the last THROTTLE_SECONDS; called before a job starts.
     */
    public function runIfDue(): void
    {
        if (get_transient(self::LAST_RUN_KEY) !== false) {
            return;
        }

        set_transient(self::LAST_RUN_KEY, time(), self::THROTTLE_SECONDS);
        $this->run();
    }

    /**
     * Deletes all jobs and the schedule of the current site, or of every site for a network-wide deactivation.
     */
    public function deactivate(bool $networkWide): void
    {
        $this->forEachSite($networkWide, fn () => $this->purgeSite());
    }

    /**
     * Deletes all jobs, job records, the jobs folder and the schedule of every site.
     */
    public function uninstall(): void
    {
        $this->forEachSite(true, fn () => $this->purgeSite());
    }

    /**
     * Deletes the current site's schedule, throttle, job records and jobs folder; a folder that cannot be deleted is logged.
     */
    private function purgeSite(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        delete_transient(self::LAST_RUN_KEY);

        try {
            ($this->storeFactory)()->deleteAll();
        } catch (UnexpectedValueException $e) {
            error_log('Bit File Manager could not delete the zip jobs folder: ' . $e->getMessage());
        }
    }

    /**
     * Runs a task on the current site, or on every site of the network when asked and on multisite.
     */
    private function forEachSite(bool $allSites, callable $task): void
    {
        if (!$allSites || !is_multisite()) {
            $task();

            return;
        }

        foreach (get_sites(['fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id()]) as $siteId) {
            switch_to_blog((int) $siteId);

            try {
                $task();
            } finally {
                restore_current_blog();
            }
        }
    }
}
