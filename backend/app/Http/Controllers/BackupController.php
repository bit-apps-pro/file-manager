<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\BackupSettings;
use BitApps\FM\Backup\BackupSummary;
use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Backup\Job\BackupBusy;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupJobs;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveRecords;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Drive\WpDriveRecords;
use BitApps\FM\Http\Requests\Backups\BackupDeleteRequest;
use BitApps\FM\Http\Requests\Backups\BackupDownloadRequest;
use BitApps\FM\Http\Requests\Backups\BackupListRequest;
use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Requests\Backups\BackupSettingsRequest;
use BitApps\FM\Http\Requests\Backups\BackupStartRequest;
use BitApps\FM\Http\Services\Backups\BackupFileSender;
use BitApps\FM\Http\Services\ZipJob\PhpDownloadOutput;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use InvalidArgumentException;
use Throwable;

/**
 * REST routes of the backups screen and the download route; errors carry only safe messages, never server paths or secrets.
 */
final class BackupController
{
    private const HTTP_DRIVE_ERROR = 400;

    private const HTTP_BUSY = 409;

    private const HTTP_BAD_INPUT = 422;

    private const HTTP_FAILED = 500;

    private const FAILED = 'The backup action failed. Try again.';

    private const DRIVE_UNAVAILABLE = 'Choose a connected drive.';

    private BackupJobs $jobs;

    private DriveRecords $drives;

    /**
     * @var callable(DriveRecord): BackupCatalog
     */
    private $catalogFor;

    private BackupBackgroundRunner $background;

    private BackupSettings $settings;

    /**
     * Uses the given services, or the ones of this site.
     *
     * @param null|callable(DriveRecord): BackupCatalog $catalogFor
     */
    public function __construct(?BackupJobs $jobs = null, ?DriveRecords $drives = null, ?callable $catalogFor = null, ?BackupBackgroundRunner $background = null, ?BackupSettings $settings = null)
    {
        $this->jobs       = $jobs       ?? BackupJobs::forSite();
        $this->drives     = $drives     ?? new WpDriveRecords();
        $this->catalogFor = $catalogFor ?? [self::class, 'siteCatalog'];
        $this->background = $background ?? new BackupBackgroundRunner();
        $this->settings   = $settings   ?? new BackupSettings();
    }

    /**
     * Returns the drives, the backup settings and the current job.
     */
    public function get(BackupRequest $request)
    {
        return $this->respond(fn (): array => [
            'drives'   => array_map(static fn (DriveRecord $drive): array => ['id' => $drive->id(), 'name' => $drive->name(), 'status' => $drive->status()], $this->drives->all()),
            'settings' => $this->settings->get(),
            'job'      => self::jobView($this->jobs->status()),
        ]);
    }

    /**
     * Saves the part size and skip patterns.
     */
    public function settings(BackupSettingsRequest $request)
    {
        return $this->respond(fn (): array => $this->settings->save([
            'partSizeMb'   => $request->input('partSizeMb'),
            'skipPatterns' => (array) $request->input('skipPatterns', []),
        ]));
    }

    /**
     * Starts a backup and its background run.
     */
    public function start(BackupStartRequest $request)
    {
        return $this->respond(function () use ($request): array {
            $job = $this->jobs->start(BackupOptions::fromInput($request->all(), $this->settings));
            $this->background->kick($job);

            return $job->toPublicArray();
        });
    }

    /**
     * Runs one short step of the running backup.
     */
    public function step(BackupRequest $request)
    {
        return $this->respond(fn (): ?array => self::jobView($this->jobs->step()));
    }

    /**
     * Cancels the running backup.
     */
    public function cancel(BackupRequest $request)
    {
        return $this->respond(fn (): ?array => self::jobView($this->jobs->cancel()));
    }

    /**
     * Lists this site's backups on a drive.
     */
    public function list(BackupListRequest $request)
    {
        return $this->respond(fn (): array => [
            'backups' => array_map(static fn (BackupSummary $summary): array => $summary->toPublicArray(), $this->catalog($request->input('driveId'))->list()),
        ]);
    }

    /**
     * Deletes one backup from a drive; the ID is checked before the drive is touched.
     */
    public function delete(BackupDeleteRequest $request)
    {
        return $this->respond(function () use ($request): array {
            $backupId = BackupId::assertValid((string) $request->input('backupId'));
            $this->catalog($request->input('driveId'))->delete($backupId);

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
            (new BackupFileSender())->send($this->catalog($request->input('driveId')), $backupId, $file, new PhpDownloadOutput());
        } catch (Throwable $e) {
            return self::error($e);
        }

        exit;
    }

    /**
     * Returns the catalog of this site's backups on the drive of the site.
     */
    public static function siteCatalog(DriveRecord $drive): BackupCatalog
    {
        return new BackupCatalog(StorageFactory::forSite()->forDrive($drive), BackupPaths::siteFolder(home_url()), DriveTempFolder::forSite());
    }

    /**
     * Returns the catalog of a connected drive, or throws BackupRefused.
     *
     * @param mixed $driveId
     */
    private function catalog($driveId): BackupCatalog
    {
        $drive = $this->drives->find((int) $driveId);
        if ($drive === null || $drive->status() !== DriveStatus::CONNECTED) {
            throw new BackupRefused(self::DRIVE_UNAVAILABLE);
        }

        return ($this->catalogFor)($drive);
    }

    /**
     * Runs the action and answers its result, or the error it raised.
     */
    private function respond(callable $action): Response
    {
        try {
            return Response::success($action());
        } catch (Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * Turns a failure into an answer: known failures keep their safe message, anything else gets the fixed text.
     */
    private static function error(Throwable $e): Response
    {
        if ($e instanceof BackupBusy) {
            return Response::error([], self::HTTP_BUSY)->message($e->getMessage());
        }

        if ($e instanceof BackupRefused || $e instanceof InvalidArgumentException) {
            return Response::error([], self::HTTP_BAD_INPUT)->message($e->getMessage());
        }

        if ($e instanceof StorageException || $e instanceof SecretUnreadable) {
            return Response::error([], self::HTTP_DRIVE_ERROR)->message($e->getMessage());
        }

        return Response::error([], self::HTTP_FAILED)->message(self::FAILED);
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
     * Returns the job fields a screen may see, or null.
     */
    private static function jobView(?BackupJobRecord $job): ?array
    {
        return $job === null ? null : $job->toPublicArray();
    }
}
