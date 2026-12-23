<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\Database\WpDatabaseReader;
use BitApps\FM\Backup\Encryption\BackupEncryption;
use BitApps\FM\Backup\Encryption\BackupKey;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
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

    private BackupPassphrase $passphrase;

    /**
     * Keeps the store, the runner, the drives, the backup jobs (one job per site), the checks, the backup settings for the safety backup and the saved passphrase.
     */
    public function __construct(RestoreJobStore $store, RestoreRunner $runner, BackupDrives $drives, BackupJobs $backups, RestoreCheck $check, BackupSettings $settings, BackupPassphrase $passphrase)
    {
        $this->store      = $store;
        $this->runner     = $runner;
        $this->drives     = $drives;
        $this->backups    = $backups;
        $this->check      = $check;
        $this->settings   = $settings;
        $this->passphrase = $passphrase;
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
        $site    = RestoreSite::forSite();
        $runner  = new RestoreRunner($store, [StorageFactory::forSite(), 'forDrive'], $drives, WpDatabaseReader::forSite(), $site, $backups, wp_salt('auth'), 'time');
        $check   = new RestoreCheck(
            static fn (): array => ['multisite' => is_multisite(), 'siteUrl' => home_url(), 'tablePrefix' => $wpdb->prefix],
            ManifestSignature::forSite(),
            static fn (): float => (float) ($store->workFolder()->freeBytes() ?? PHP_INT_MAX)
        );

        return new self($store, $runner, BackupDrives::forSite(), $backups, $check, new BackupSettings(), $site->passphrase());
    }

    /**
     * Starts a restore of a backup on a drive; an encrypted backup uses the typed passphrase, else the saved one, which is never saved by a restore.
     *
     * Throws BackupBusy while a job holds the site, BackupRefused when a check fails (all before the work folder is made), InvalidArgumentException for bad input.
     */
    public function start(int $driveId, string $backupId, array $input, string $typedId, string $passphrase = ''): RestoreJobRecord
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
        $chosen = $manifest->isEncrypted() ? $this->passphraseFor($manifest, $passphrase) : null;
        $safety = $options->safetyBackup() ? BackupOptions::fromInput(['driveId' => $driveId, 'database' => true, 'files' => true], $this->settings) : null;
        if ($safety !== null && $safety->encrypt()) {
            $this->passphrase->forNewBackup();
        }

        return $this->runner->begin($manifest, $options, $driveId, $safety, $chosen);
    }

    /**
     * Returns what the restore screen shows before a start: the backup, the checks, the default choices and the disk space; it reads only the manifest.
     *
     * The refusal leaves out the signature check: 'signed' reports it, and the admin may still confirm an unsigned backup by typing its ID.
     */
    public function preview(int $driveId, string $backupId): array
    {
        $manifest = $this->manifest($driveId, $backupId);
        $defaults = RestoreOptions::fromInput([], $manifest);

        return [
            'backup'     => [
                'id'               => $manifest->id(),
                'createdAt'        => $manifest->createdAt(),
                'size'             => $manifest->totalSize(),
                'siteUrl'          => $manifest->siteUrl(),
                'wordpressVersion' => $manifest->wordpressVersion(),
                'warningCount'     => $manifest->warningCount(),
            ],
            'signed'         => $this->check->isSigned($manifest),
            'sameSite'       => $this->check->isSameSite($manifest),
            'encrypted'      => $manifest->isEncrypted(),
            'passphraseFits' => $manifest->isEncrypted() ? $this->savedPassphraseFits($manifest) : null,
            'contents'       => $manifest->contents(),
            'defaults'       => $defaults->toArray(),
            'needsBytes'     => $this->check->neededBytes($manifest, $defaults),
            'freeBytes'      => (int) min($this->check->freeBytes(), PHP_INT_MAX),
            'refusal'        => $this->refusal($manifest, RestoreOptions::fromInput(['trustUnsigned' => true], $manifest), $manifest->id()),
        ];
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
     * Throws BackupRefused when the backup is encrypted and the saved passphrase is missing, unreadable or wrong: an AI request cannot carry a passphrase.
     */
    public function assertSavedPassphraseFits(Manifest $manifest): void
    {
        if ($manifest->isEncrypted() && !$this->savedPassphraseFits($manifest)) {
            throw new BackupRefused(BackupEncryption::AI_NEEDS_SCREEN);
        }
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
     * Returns the key that lets the admin's restore steps through the site pause, or null when the site is not paused by us.
     */
    public function pauseKey(): ?string
    {
        return $this->runner->pauseKey();
    }

    /**
     * Returns the warnings of the current restore, for the admin to read before keep or undo.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        return $this->runner->warnings();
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
     * Returns why this backup cannot be restored here with these choices and typed ID, or null when it can.
     */
    private function refusal(Manifest $manifest, RestoreOptions $options, string $typedId): ?string
    {
        try {
            $this->check->assertCanRestore($manifest, $options, $typedId);
        } catch (BackupRefused $e) {
            return $e->getMessage();
        }

        return null;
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

    /**
     * Returns the passphrase for an encrypted backup: the typed one, else the saved one; throws BackupRefused when there is none or it does not fit.
     */
    private function passphraseFor(Manifest $manifest, string $typed): string
    {
        if (!BackupEncryption::isAvailable()) {
            throw new BackupRefused(BackupEncryption::NO_SODIUM);
        }

        $passphrase = $typed !== '' ? $typed : $this->passphrase->readable();
        if ($passphrase === null) {
            throw new BackupRefused(BackupEncryption::NEEDED);
        }

        if (!BackupKey::fits($passphrase, $manifest->keyParams())) {
            throw new BackupRefused($typed !== '' ? BackupEncryption::WRONG : BackupEncryption::NEEDED);
        }

        return $passphrase;
    }

    /**
     * Tells whether this server can decrypt and the saved passphrase opens the encrypted backup.
     */
    private function savedPassphraseFits(Manifest $manifest): bool
    {
        $saved = $this->passphrase->readable();

        return BackupEncryption::isAvailable() && $saved !== null && BackupKey::fits($saved, $manifest->keyParams());
    }
}
