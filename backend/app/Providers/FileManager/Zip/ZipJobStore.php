<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Site-level access to zip jobs: records in WordPress plus job folders on disk, with no user check (cleanup uses it directly).
 *
 * A job is deleted record first, then files: a crash in between leaves a folder with no record, which
 * orphanIds() finds; a record never points to files that are half deleted on purpose.
 */
final class ZipJobStore
{
    private ZipJobRecords $records;

    private ZipJobFolder $folder;

    /**
     * Uses the given record storage and jobs folder.
     */
    public function __construct(ZipJobRecords $records, ZipJobFolder $folder)
    {
        $this->records = $records;
        $this->folder  = $folder;
    }

    /**
     * Returns the store of the current site.
     */
    public static function forSite(): self
    {
        return new self(WpZipJobRecords::forCurrentSite(), ZipJobFolder::forSite());
    }

    /**
     * Returns the jobs folder.
     */
    public function folder(): ZipJobFolder
    {
        return $this->folder;
    }

    /**
     * Returns the user's job record, or null.
     */
    public function forUser(int $userId): ?ZipJobRecord
    {
        return $this->records->forUser($userId);
    }

    /**
     * Stores a record in its owner's slot.
     */
    public function save(ZipJobRecord $record): void
    {
        $this->records->save($record);
    }

    /**
     * Stores a record only while its owner's slot still holds the same job, so a step never brings back a cancelled job.
     */
    public function saveIfCurrent(ZipJobRecord $record): void
    {
        if ($this->isCurrent($record)) {
            $this->records->save($record);
        }
    }

    /**
     * Returns how many jobs on the site are still running.
     */
    public function runningCount(): int
    {
        return \count(array_filter($this->records->all(), static fn (ZipJobRecord $record) => $record->isRunning()));
    }

    /**
     * Returns the records (any status) that did not change since before the cut-off time.
     *
     * @return ZipJobRecord[]
     */
    public function olderThan(int $cutoff): array
    {
        return array_values(array_filter($this->records->all(), static fn (ZipJobRecord $record) => $record->updatedAt() < $cutoff));
    }

    /**
     * Returns the IDs of job folders that have no record and did not change since before the cut-off time.
     *
     * @return string[]
     */
    public function orphanIds(int $cutoff): array
    {
        $known = array_map(static fn (ZipJobRecord $record) => $record->id(), $this->records->all());

        return array_values(array_filter(
            $this->folder->ids(),
            fn ($id) => !\in_array($id, $known, true) && ($this->folder->modifiedAt($id) ?? 0) < $cutoff
        ));
    }

    /**
     * Deletes a job: its record (if its owner's slot still holds it), then its folder.
     */
    public function delete(ZipJobRecord $record): void
    {
        $this->deleteRecord($record);
        $this->folder->delete($record->id());
    }

    /**
     * Deletes a job's record only, if its owner's slot still holds it; the caller deletes the folder.
     */
    public function deleteRecord(ZipJobRecord $record): void
    {
        if ($this->isCurrent($record)) {
            $this->records->delete($record->ownerId());
        }
    }

    /**
     * Deletes all records and the whole jobs folder (deactivate and uninstall).
     */
    public function deleteAll(): void
    {
        $this->records->deleteAll();
        $this->folder->deleteAll();
    }

    /**
     * Tells whether the record's owner slot still holds this job (not cancelled or replaced).
     */
    public function isCurrent(ZipJobRecord $record): bool
    {
        $current = $this->records->forUser($record->ownerId());

        return $current !== null && $current->id() === $record->id();
    }
}
