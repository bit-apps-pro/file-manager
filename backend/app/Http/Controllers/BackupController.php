<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\BackupDrives;
use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\BackupSummary;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Encryption\EncryptionSettings;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupJobs;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Http\Requests\Backups\BackupDeleteRequest;
use BitApps\FM\Http\Requests\Backups\BackupDownloadRequest;
use BitApps\FM\Http\Requests\Backups\BackupListRequest;
use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Requests\Backups\BackupSettingsRequest;
use BitApps\FM\Http\Requests\Backups\BackupStartRequest;
use BitApps\FM\Http\Services\Backups\BackupFileSender;
use BitApps\FM\Http\Services\Backups\BackupResponse;
use BitApps\FM\Http\Services\Backups\DecryptToolSender;
use BitApps\FM\Http\Services\ZipJob\PhpDownloadOutput;
use InvalidArgumentException;
use Throwable;

/**
 * REST routes of the backups screen and the download route; errors carry only safe messages, never server paths or secrets.
 */
final class BackupController
{
    private ?BackupJobs $jobs;

    private ?BackupDrives $drives;

    private ?BackupBackgroundRunner $background;

    private BackupSettings $settings;

    private ?BackupPassphrase $passphrase;

    /**
     * Uses the given services; the site's jobs, drives, runner and passphrase are built on first use, so each route builds only what it needs.
     */
    public function __construct(?BackupJobs $jobs = null, ?BackupDrives $drives = null, ?BackupBackgroundRunner $background = null, ?BackupSettings $settings = null, ?BackupPassphrase $passphrase = null)
    {
        $this->jobs       = $jobs;
        $this->drives     = $drives;
        $this->background = $background;
        $this->settings   = $settings ?? new BackupSettings();
        $this->passphrase = $passphrase;
    }

    /**
     * Returns the drives, the backup settings and the current job.
     */
    public function get(BackupRequest $request)
    {
        return BackupResponse::of(fn (): array => [
            'drives'   => array_map(static fn (DriveRecord $drive): array => ['id' => $drive->id(), 'name' => $drive->name(), 'status' => $drive->status()], $this->drives()->all()),
            'settings' => $this->encryptionSettings()->view(),
            'job'      => $this->jobView($this->jobs()->status()),
        ]);
    }

    /**
     * Saves the part size, skip patterns, encryption and a passphrase change; the passphrase is used exactly as typed.
     */
    public function settings(BackupSettingsRequest $request)
    {
        return BackupResponse::of(fn (): array => $this->encryptionSettings()->save(
            [
                'partSizeMb'   => $request->input('partSizeMb'),
                'skipPatterns' => (array) $request->input('skipPatterns', []),
                'encrypt'      => $request->input('encrypt', false),
            ],
            (string) ($request->input('passphrase') ?? ''),
            filter_var($request->input('removePassphrase', false), FILTER_VALIDATE_BOOLEAN)
        ));
    }

    /**
     * Starts a backup and its background run.
     */
    public function start(BackupStartRequest $request)
    {
        return BackupResponse::of(function () use ($request): array {
            $job = $this->jobs()->start(BackupOptions::fromInput($request->all(), $this->settings));
            $this->background()->kick($job);

            return $this->jobView($job);
        });
    }

    /**
     * Runs one short step of the running backup.
     */
    public function step(BackupRequest $request)
    {
        return BackupResponse::of(fn (): ?array => $this->jobView($this->jobs()->step()));
    }

    /**
     * Cancels the running backup.
     */
    public function cancel(BackupRequest $request)
    {
        return BackupResponse::of(fn (): ?array => $this->jobView($this->jobs()->cancel()));
    }

    /**
     * Lists this site's backups on a drive.
     */
    public function list(BackupListRequest $request)
    {
        return BackupResponse::of(fn (): array => [
            'backups' => array_map(static fn (BackupSummary $summary): array => $summary->toPublicArray(), $this->drives()->catalog((int) $request->input('driveId'))->list()),
        ]);
    }

    /**
     * Deletes one backup from a drive; the ID is checked before the drive is touched.
     */
    public function delete(BackupDeleteRequest $request)
    {
        return BackupResponse::of(function () use ($request): array {
            $backupId = BackupId::assertValid((string) $request->input('backupId'));
            $this->drives()->delete((int) $request->input('driveId'), $backupId);

            return ['backupId' => $backupId];
        });
    }

    /**
     * Sends one backup file (redirect or relay) and ends the request; errors before the first byte are JSON.
     */
    public function download(BackupDownloadRequest $request)
    {
        try {
            $backupId = BackupId::assertValid((string) $request->input('backupId'));
            $file     = self::checkedFile((string) $request->input('file'));
            (new BackupFileSender())->send($this->drives()->catalog((int) $request->input('driveId')), $backupId, $file, new PhpDownloadOutput());
        } catch (Throwable $e) {
            return BackupResponse::error($e);
        }

        exit;
    }

    /**
     * Sends the command-line decrypt script for encrypted backups as a download.
     */
    public function decryptTool(BackupRequest $request)
    {
        try {
            (new DecryptToolSender())->send(new PhpDownloadOutput());
        } catch (Throwable $e) {
            return BackupResponse::error($e);
        }

        exit;
    }

    /**
     * Returns the file name, or throws InvalidArgumentException when it is not a backup file name.
     */
    private static function checkedFile(string $file): string
    {
        if (!BackupPaths::isBackupFile($file)) {
            throw new InvalidArgumentException('This is not a file of a backup.');
        }

        return $file;
    }

    /**
     * Returns the job fields the admin screen may see, with the pause key while the job runs, or null.
     */
    private function jobView(?BackupJobRecord $job): ?array
    {
        return $job === null ? null : $job->toPublicArray() + ['pauseKey' => $job->isRunning() ? $this->jobs()->pauseKey($job) : null];
    }

    /**
     * Returns the site's backup jobs, built on first use.
     */
    private function jobs(): BackupJobs
    {
        return $this->jobs ??= BackupJobs::forSite();
    }

    /**
     * Returns the site's backup drives, built on first use.
     */
    private function drives(): BackupDrives
    {
        return $this->drives ??= BackupDrives::forSite();
    }

    /**
     * Returns the background runner, built on first use.
     */
    private function background(): BackupBackgroundRunner
    {
        return $this->background ??= new BackupBackgroundRunner();
    }

    /**
     * Returns the settings with the site's passphrase.
     */
    private function encryptionSettings(): EncryptionSettings
    {
        return new EncryptionSettings($this->settings, $this->passphrase ??= BackupPassphrase::forSite());
    }
}
