<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Database\WpDatabaseReader;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Backup\Restore\RestoreJobStore;
use BitApps\FM\Drive\DriveRecords;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Drive\WpDriveRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipJobService;

\defined('ABSPATH') || exit();

/**
 * The site's one backup job: start it, step it from the browser or the background, read its status, cancel it.
 */
final class BackupJobs implements BackgroundJobs
{
    public const DISK_MARGIN_BYTES = 50 * BackupSettings::BYTES_PER_MB;

    private const LOCAL_PART_COPIES = 2;

    private BackupJobStore $store;

    private BackupRunner $runner;

    private DriveRecords $drives;

    private RestoreJobStore $restores;

    /**
     * @var callable(): int
     */
    private $currentUserId;

    /**
     * Keeps the store, the runner, the drives and the restore job store (one job per site).
     *
     * @param callable(): int $currentUserId the user who starts a backup
     */
    public function __construct(BackupJobStore $store, BackupRunner $runner, DriveRecords $drives, RestoreJobStore $restores, callable $currentUserId)
    {
        $this->store         = $store;
        $this->runner        = $runner;
        $this->drives        = $drives;
        $this->restores      = $restores;
        $this->currentUserId = $currentUserId;
    }

    /**
     * Returns the backup jobs of the running site.
     */
    public static function forSite(): self
    {
        $store   = BackupJobStore::forSite();
        $drives  = new WpDriveRecords();
        $runner  = new BackupRunner($store, [StorageFactory::forSite(), 'forDrive'], $drives, WpDatabaseReader::forSite(), BackupSite::forSite(), wp_salt('auth'), 'time', null, BackupLog::forSite());

        return new self($store, $runner, $drives, RestoreJobStore::forSite(), 'get_current_user_id');
    }

    /**
     * Starts a backup; throws BackupBusy while a backup runs or a restore is active, and BackupRefused on a multisite network, a drive that is not connected, or a full disk.
     */
    public function start(BackupOptions $options): BackupJobRecord
    {
        $restore = $this->restores->current();
        if ($restore !== null && ($restore->isActive() || $restore->status() === RestoreJobRecord::STALLED)) {
            throw new BackupBusy(BackupBusy::RESTORE_ACTIVE);
        }

        return $this->startSafetyBackup($options, $this->currentUserId());
    }

    /**
     * Starts the backup a restore takes of the site first; the same checks as start(), except the restore that asks for it. $startedBy is the user the log names, as a restore step may run without one.
     */
    public function startSafetyBackup(BackupOptions $options, int $startedBy): BackupJobRecord
    {
        if (is_multisite()) {
            throw new BackupRefused('Backups are not available on a multisite network.');
        }

        $current = $this->store->current();
        if ($current !== null && $current->isRunning()) {
            throw new BackupBusy();
        }

        $drive = $this->drives->find($options->driveId());
        if ($drive === null || $drive->status() !== DriveStatus::CONNECTED) {
            throw new BackupRefused('Choose a connected drive for the backup.');
        }

        $free   = $this->store->folder()->freeBytes();
        $copies = self::LOCAL_PART_COPIES + ($options->encrypt() ? 1 : 0);
        if ($free !== null && $free < $copies * $options->partSize() + self::DISK_MARGIN_BYTES) {
            throw new BackupRefused('Not enough free disk space for a backup part. Free some space or lower the part size.');
        }

        if ($current !== null && $current->status() === BackupJobRecord::STALLED) {
            $this->runner->cancel();
        }

        return $this->runner->begin($options, $startedBy);
    }

    /**
     * Runs one short browser step; returns the record, or null when no backup is running.
     */
    public function step(): ?BackupJobRecord
    {
        return $this->runFor(ZipJobService::stepBudget((int) \ini_get('max_execution_time')));
    }

    /**
     * Works on the running backup for up to $seconds (cron and loopback); returns the record, or null when no backup is running.
     */
    public function runFor(float $seconds): ?BackupJobRecord
    {
        $current = $this->store->current();

        return $current !== null && $current->isRunning() ? $this->runner->run($seconds) : null;
    }

    /**
     * Returns the backup job record, or null when there was none.
     */
    public function status(): ?BackupJobRecord
    {
        return $this->store->current();
    }

    /**
     * Returns the ID of the user of this request, or 0 when there is none.
     */
    public function currentUserId(): int
    {
        return ($this->currentUserId)();
    }

    /**
     * Returns the key that lets the backup screen's calls through this backup's site pause.
     */
    public function pauseKey(BackupJobRecord $record): string
    {
        return $this->runner->pauseKey($record);
    }

    /**
     * Cancels a running or stalled backup; returns the record, or null when there was none.
     */
    public function cancel(): ?BackupJobRecord
    {
        return $this->runner->cancel();
    }

    /**
     * Cancels a running backup, then deletes the job record and every work folder (for uninstall).
     */
    public function purge(): void
    {
        $this->runner->cancel();
        $this->store->clear();
        $this->store->folder()->deleteAll();
    }
}
