<?php

namespace BitApps\FM\Backup;

use BitApps\FM\Backup\Job\BackupLog;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveRecords;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Drive\WpDriveRecords;

\defined('ABSPATH') || exit();

/**
 * The drives backups can use: every saved drive, and the backup catalog of a connected one.
 */
final class BackupDrives
{
    private const NOT_CONNECTED = 'Choose a connected drive.';

    private DriveRecords $drives;

    /**
     * @var callable(DriveRecord): BackupCatalog
     */
    private $catalogFor;

    private ?BackupLog $log;

    /**
     * Keeps the drive records, the catalog maker and the backup log (null logs nothing).
     *
     * @param callable(DriveRecord): BackupCatalog $catalogFor
     */
    public function __construct(DriveRecords $drives, callable $catalogFor, ?BackupLog $log = null)
    {
        $this->drives     = $drives;
        $this->catalogFor = $catalogFor;
        $this->log        = $log;
    }

    /**
     * Returns the drives of this site, with catalogs of this site's backups on them.
     */
    public static function forSite(): self
    {
        return new self(new WpDriveRecords(), static fn (DriveRecord $drive): BackupCatalog => new BackupCatalog(
            StorageFactory::forSite()->forDrive($drive),
            BackupPaths::siteFolder(home_url()),
            DriveTempFolder::forSite()
        ), BackupLog::forSite());
    }

    /**
     * Returns every saved drive.
     *
     * @return DriveRecord[]
     */
    public function all(): array
    {
        return $this->drives->all();
    }

    /**
     * Returns the backup catalog of a connected drive, or throws BackupRefused for a drive that is missing or not connected.
     */
    public function catalog(int $driveId): BackupCatalog
    {
        $drive = $this->drives->find($driveId);
        if ($drive === null || $drive->status() !== DriveStatus::CONNECTED) {
            throw new BackupRefused(self::NOT_CONNECTED);
        }

        return ($this->catalogFor)($drive);
    }

    /**
     * Deletes one backup from a connected drive and logs it.
     */
    public function delete(int $driveId, string $backupId): void
    {
        $this->catalog($driveId)->delete($backupId);
        $this->log?->deleted($driveId, $backupId);
    }
}
