<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use UnexpectedValueException;

\defined('ABSPATH') || exit();

/**
 * Deletes zip jobs and orphan job folders that did not change for an hour; a job that a step or a download holds stays.
 *
 * A finished zip is kept for that hour, so a broken download can resume with a Range request.
 */
final class ZipJobCleanup
{
    public const MAX_AGE_SECONDS = 3600;

    private ZipJobStore $store;

    /**
     * Cleans the given store.
     */
    public function __construct(ZipJobStore $store)
    {
        $this->store = $store;
    }

    /**
     * Deletes the jobs (any status) and orphan folders unchanged since MAX_AGE_SECONDS before $now.
     */
    public function run(int $now): void
    {
        $cutoff = $now - self::MAX_AGE_SECONDS;
        foreach ($this->store->olderThan($cutoff) as $record) {
            $this->deleteSafely($record->id(), fn () => $this->store->deleteRecord($record));
        }

        foreach ($this->store->orphanIds($cutoff) as $id) {
            $this->deleteSafely($id, static fn () => null);
        }
    }

    /**
     * Deletes one job and logs a failure, so one folder that cannot be deleted does not stop the rest.
     */
    private function deleteSafely(string $id, callable $deleteRecord): void
    {
        try {
            $this->deleteUnlessBusy($id, $deleteRecord);
        } catch (UnexpectedValueException|ZipWriterException $e) {
            error_log('Bit File Manager could not clean up zip job ' . $id . ': ' . $e->getMessage());
        }
    }

    /**
     * Deletes the record under the job lock and the folder after the lock is released (Windows cannot delete an open lock file); skips a busy job.
     */
    private function deleteUnlessBusy(string $id, callable $deleteRecord): void
    {
        try {
            $this->withJobLock($id, $deleteRecord);
        } catch (ZipJobBusyException $e) {
            return;
        }

        $this->store->folder()->delete($id);
    }

    /**
     * Runs a task under the job lock; a job with no folder (a failed job) has no lock to take.
     */
    private function withJobLock(string $id, callable $task): void
    {
        $folder = $this->store->folder();
        if ($folder->has($id)) {
            ResumableZipWriter::whileLocked($folder->jobDir($id), $task);
        } else {
            $task();
        }
    }
}
