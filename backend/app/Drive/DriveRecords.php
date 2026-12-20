<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

/**
 * Storage for drive records.
 */
interface DriveRecords
{
    /**
     * Returns the drive with this id, or null when there is none.
     */
    public function find(int $id): ?DriveRecord;

    /**
     * Returns every drive of this site, oldest first.
     *
     * @return DriveRecord[]
     */
    public function all(): array;

    /**
     * Stores the drive and returns it with its id and stored times.
     */
    public function save(DriveRecord $drive): DriveRecord;

    /**
     * Removes the drive with this id; cloud files are never touched.
     */
    public function delete(int $id): void;
}
