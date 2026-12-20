<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Providers\FileManager\Zip\FileOps;

/**
 * A per-drive file lock, so only one request at a time changes a drive's saved tokens.
 */
final class DriveLock
{
    private const WAIT_SECONDS = 15;

    private const POLL_MICROSECONDS = 200000;

    private ?DriveTempFolder $folder;

    private int $waitSeconds;

    /**
     * Keeps the lock files in the given private folder (the site's drive temp folder when null) and waits up to $waitSeconds for a busy lock.
     */
    public function __construct(?DriveTempFolder $folder = null, int $waitSeconds = self::WAIT_SECONDS)
    {
        $this->folder      = $folder;
        $this->waitSeconds = $waitSeconds;
    }

    /**
     * Runs $work while holding the drive's lock and returns its result; throws StorageException when the lock stays busy.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(int $driveId, callable $work)
    {
        $this->folder ??= DriveTempFolder::forSite();
        $handle = FileOps::createPrivateFile($this->folder->path() . DIRECTORY_SEPARATOR . 'drive-' . $driveId . '.lock', 'cb');

        try {
            $this->acquire($handle);

            return $work();
        } finally {
            FileOps::close($handle);
        }
    }

    /**
     * Takes the lock, trying again until the wait time is over.
     *
     * @param resource $handle
     */
    private function acquire($handle): void
    {
        $deadline = microtime(true) + $this->waitSeconds;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                throw new StorageException('The drive is busy. Try again in a moment.');
            }

            usleep(self::POLL_MICROSECONDS);
        }
    }
}
