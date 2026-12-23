<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\Files\SkipRules;
use BitApps\FM\Config;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;

\defined('ABSPATH') || exit();

/**
 * Keeps the site's one backup job record in an option, and knows the private folder of the job files.
 */
final class BackupJobStore
{
    public const OPTION = 'bitapps_fm_backup_job';

    public const STALL_SECONDS = 1800;

    private ZipJobFolder $folder;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * Keeps the jobs folder and the clock.
     */
    public function __construct(ZipJobFolder $folder, callable $clock)
    {
        $this->folder = $folder;
        $this->clock  = $clock;
    }

    /**
     * Returns the store of this site: the .backupjobs folder below the plugin upload folder.
     */
    public static function forSite(): self
    {
        $folder = new ZipJobFolder(Config::uploadBaseDir() . DIRECTORY_SEPARATOR . SkipRules::BACKUP_JOBS_DIR, null, [BackupId::class, 'isValid']);

        return new self($folder, 'time');
    }

    /**
     * Returns the job, or null; a running job that has not changed for STALL_SECONDS comes back as stalled.
     */
    public function current(): ?BackupJobRecord
    {
        $record = BackupJobRecord::fromArray(get_option(self::OPTION, null));
        if ($record !== null && $record->isRunning() && ($this->clock)() - $record->updatedAt() > self::STALL_SECONDS) {
            return $record->withStatus(BackupJobRecord::STALLED);
        }

        return $record;
    }

    /**
     * Returns the job as last saved by any request; current() may repeat what this request read before it waited for the lock.
     */
    public function latest(): ?BackupJobRecord
    {
        wp_cache_delete(self::OPTION, 'options');

        return $this->current();
    }

    /**
     * Saves the job record (not autoloaded).
     */
    public function save(BackupJobRecord $record): void
    {
        update_option(self::OPTION, $record->toArray(), false);
    }

    /**
     * Deletes the job record.
     */
    public function clear(): void
    {
        delete_option(self::OPTION);
    }

    /**
     * Returns the folder that holds one work folder per backup.
     */
    public function folder(): ZipJobFolder
    {
        return $this->folder;
    }
}
