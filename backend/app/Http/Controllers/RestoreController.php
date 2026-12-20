<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Backup\Restore\RestoreJobs;
use BitApps\FM\Backup\Restore\RestoreRequests;
use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Requests\Restore\RestoreBackupRequest;
use BitApps\FM\Http\Requests\Restore\RestoreStartRequest;
use BitApps\FM\Http\Services\Backups\BackupResponse;

/**
 * REST routes of a restore on the Backups screen, and of the restore requests an admin approves; errors carry only safe messages.
 */
final class RestoreController
{
    private ?RestoreJobs $jobs;

    private ?RestoreRequests $requests;

    private ?BackupBackgroundRunner $background;

    /**
     * Uses the given services; the site's are built on first use, so each route builds only what it needs.
     */
    public function __construct(?RestoreJobs $jobs = null, ?RestoreRequests $requests = null, ?BackupBackgroundRunner $background = null)
    {
        $this->jobs       = $jobs;
        $this->requests   = $requests;
        $this->background = $background;
    }

    /**
     * Returns the backup, the checks, the default choices and the disk space, reading only the manifest.
     */
    public function preview(RestoreBackupRequest $request)
    {
        return BackupResponse::of(fn (): array => $this->jobs()->preview((int) $request->input('driveId'), (string) $request->input('backupId')));
    }

    /**
     * Starts a restore and its background run.
     */
    public function start(RestoreStartRequest $request)
    {
        return BackupResponse::of(fn (): array => $this->kicked($this->jobs()->start(
            (int) $request->input('driveId'),
            (string) $request->input('backupId'),
            (array) ($request->input('options') ?? []),
            (string) ($request->input('typedId') ?? ''),
            (string) ($request->input('passphrase') ?? '')
        )));
    }

    /**
     * Returns the current restore, its warnings and the pending restore request.
     */
    public function get(BackupRequest $request)
    {
        return BackupResponse::of(fn (): array => [
            'job'      => self::view($this->jobs()->status()),
            'request'  => $this->requests()->pending(),
            'warnings' => $this->jobs()->warnings(),
        ]);
    }

    /**
     * Runs one short step of the restore.
     */
    public function step(BackupRequest $request)
    {
        return BackupResponse::of(function (): ?array {
            $view = self::view($this->jobs()->step());

            return $view === null ? null : $view + ['pauseKey' => $this->jobs()->pauseKey()];
        });
    }

    /**
     * Cancels a restore that has not changed the site yet.
     */
    public function cancel(BackupRequest $request)
    {
        return BackupResponse::of(fn (): ?array => self::view($this->jobs()->cancel()));
    }

    /**
     * Keeps the restored site; the clean-up goes on in the background.
     */
    public function keep(BackupRequest $request)
    {
        return BackupResponse::of(fn (): array => $this->kicked($this->jobs()->keep()));
    }

    /**
     * Undoes the restore; putting the old site back goes on in the background.
     */
    public function undo(BackupRequest $request)
    {
        return BackupResponse::of(fn (): array => $this->kicked($this->jobs()->undo()));
    }

    /**
     * Starts the restore of the pending request, with the default choices.
     */
    public function approve(RestoreBackupRequest $request)
    {
        return BackupResponse::of(fn (): array => $this->kicked($this->requests()->approve((int) $request->input('driveId'), (string) $request->input('backupId'))));
    }

    /**
     * Removes the pending restore request.
     */
    public function reject(BackupRequest $request)
    {
        return BackupResponse::of(function (): array {
            $this->requests()->reject();

            return ['request' => null];
        });
    }

    /**
     * Sends the background run for a restore that still has work, and returns the fields a screen may see.
     */
    private function kicked(RestoreJobRecord $record): array
    {
        $this->background()->kick($record);

        return $record->toPublicArray();
    }

    /**
     * Returns the restore fields a screen may see, or null.
     */
    private static function view(?RestoreJobRecord $record): ?array
    {
        return $record === null ? null : $record->toPublicArray();
    }

    /**
     * Returns the site's restore jobs, built on first use.
     */
    private function jobs(): RestoreJobs
    {
        return $this->jobs ??= RestoreJobs::forSite();
    }

    /**
     * Returns the site's restore requests, built on first use.
     */
    private function requests(): RestoreRequests
    {
        return $this->requests ??= RestoreRequests::forSite();
    }

    /**
     * Returns the background runner, built on first use.
     */
    private function background(): BackupBackgroundRunner
    {
        return $this->background ??= new BackupBackgroundRunner();
    }
}
