<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Database\WpDatabaseReader;
use BitApps\FM\Backup\Job\BackgroundJobs;
use BitApps\FM\Backup\Job\BackupBusy;
use BitApps\FM\Backup\Job\BackupJobs;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Backup\ManifestSignature;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Drive\WpDriveRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipJobService;

\defined('ABSPATH') || exit();

/**
 * The site's one restore job: start it after the checks, step it, read its status, cancel it, and keep or undo it.
 */
final class RestoreJobs implements BackgroundJobs
{
    private const NOT_READABLE = 'This backup is not complete or its manifest cannot be read.';

    private RestoreJobStore $store;

    private RestoreRunner $runner;

    private BackupDrives $drives;

    private BackupJobs $backups;

    private RestoreCheck $check;

    private BackupSettings $settings;

    /**
     * Keeps the store, the runner, the drives, the backup jobs (one job per site), the checks and the backup settings for the safety backup.
     */
    public function __construct(RestoreJobStore $store, RestoreRunner $runner, BackupDrives $drives, BackupJobs $backups, RestoreCheck $check, BackupSettings $settings)
    {
        $this->store    = $store;
        $this->runner   = $runner;
        $this->drives   = $drives;
        $this->backups  = $backups;
        $this->check    = $check;
        $this->settings = $settings;
    }

    /**
     * Returns the restore jobs of the running site.
     */
    public static function forSite(): self
    {
        global $wpdb;

        $store   = RestoreJobStore::forSite();
        $backups = BackupJobs::forSite();
        $drives  = new WpDriveRecords();
        $runner  = new RestoreRunner($store, [StorageFactory::forSite(), 'forDrive'], $drives, WpDatabaseReader::forSite(), RestoreSite::forSite(), $backups, wp_salt('auth'), 'time');
        $check   = new RestoreCheck(
            static fn (): array => ['multisite' => is_multisite(), 'siteUrl' => home_url(), 'tablePrefix' => $wpdb->prefix],
            ManifestSignature::forSite(),
            static fn (): float => (float) ($store->workFolder()->freeBytes() ?? PHP_INT_MAX)
        );

        return new self($store, $runner, BackupDrives::forSite(), $backups, $check, new BackupSettings());
    }

    /**
     * Starts a restore of a backup on a drive; throws BackupBusy while a job holds the site, BackupRefused when a check fails, InvalidArgumentException for bad input.
     */
    public function start(int $driveId, string $backupId, array $input, string $typedId): RestoreJobRecord
    {
        $current = $this->store->current();
        if ($current !== null && ($current->isActive() || $current->status() === RestoreJobRecord::STALLED)) {
            throw new BackupBusy(BackupBusy::RESTORE_ACTIVE);
        }

        $backup = $this->backups->status();
        if ($backup !== null && $backup->isRunning()) {
            throw new BackupBusy(BackupBusy::BACKUP_BEFORE_RESTORE);
        }

        $manifest = $this->manifest($driveId, $backupId);
        $options  = RestoreOptions::fromInput($input, $manifest);
        $this->check->assertCanRestore($manifest, $options, $typedId);
        $safety = $options->safetyBackup() ? BackupOptions::fromInput(['driveId' => $driveId, 'database' => true, 'files' => true], $this->settings) : null;

        return $this->runner->begin($manifest, $options, $driveId, $safety);
    }

    /**
     * Returns the manifest of a backup that may be restored here with the default choices; throws like start() does for a bad backup.
     */
    public function assertRestorable(int $driveId, string $backupId): Manifest
    {
        $manifest = $this->manifest($driveId, $backupId);
        $this->check->assertCanRestore($manifest, RestoreOptions::fromInput([], $manifest), '');

        return $manifest;
    }

    /**
     * Runs one short browser step; returns the record, or null when there is no restore.
     */
    public function step(): ?RestoreJobRecord
    {
        return $this->runFor(ZipJobService::stepBudget((int) \ini_get('max_execution_time')));
    }

    /**
     * Works on the restore for up to $seconds (cron and loopback); returns the record, or null when there is no restore.
     */
    public function runFor(float $seconds): ?RestoreJobRecord
    {
        return $this->runner->run($seconds);
    }

    /**
     * Returns the restore record, or null when there was none.
     */
    public function status(): ?RestoreJobRecord
    {
        return $this->store->current();
    }

    /**
     * Cancels a restore that has not changed the site yet; returns the record, or null when there was none.
     */
    public function cancel(): ?RestoreJobRecord
    {
        return $this->runner->cancel();
    }

    /**
     * Keeps the restored site: drops the old tables and files.
     */
    public function keep(): RestoreJobRecord
    {
        $record = $this->runner->decide(RestoreJobRecord::KEEP);

        return $this->step() ?? $record;
    }

    /**
     * Undoes the restore: puts the old tables and files back.
     */
    public function undo(): RestoreJobRecord
    {
        $record = $this->runner->decide(RestoreJobRecord::UNDO);

        return $this->step() ?? $record;
    }

    /**
     * Returns the checked manifest of a complete backup; throws InvalidArgumentException for a bad ID and BackupRefused when it cannot be read.
     */
    private function manifest(int $driveId, string $backupId): Manifest
    {
        BackupId::assertValid($backupId);
        $manifest = $this->drives->catalog($driveId)->manifest($backupId);
        if ($manifest === null) {
            throw new BackupRefused(self::NOT_READABLE);
        }

        return $manifest;
    }
}
