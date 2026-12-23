<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;

\defined('ABSPATH') || exit();

/**
 * The lock files of backup and restore jobs, in the jobs folder, so they outlive any job's own folder.
 */
final class BackupLock
{
    public const BACKUP = 'backup.lock';

    public const RESTORE = 'restore.lock';

    /**
     * Takes a lock (BACKUP or RESTORE); returns null when another request holds it and $wait is false.
     *
     * @return null|resource
     */
    public static function take(ZipJobFolder $folder, bool $wait, string $name = self::BACKUP)
    {
        $folder->prepare();
        $lock = FileOps::createPrivateFile($folder->baseDir() . DIRECTORY_SEPARATOR . $name, 'cb');
        if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            FileOps::close($lock);

            return;
        }

        return $lock;
    }

    /**
     * Releases a lock from take().
     *
     * @param resource $lock
     */
    public static function release($lock): void
    {
        FileOps::close($lock);
    }
}
