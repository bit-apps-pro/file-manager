<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Storage for zip job records: one slot per user, which also enforces one job per user.
 */
interface ZipJobRecords
{
    /**
     * Returns the user's job record, or null when the user has none (or the stored value is damaged).
     */
    public function forUser(int $userId): ?ZipJobRecord;

    /**
     * Stores the record in its owner's slot, replacing any record there.
     */
    public function save(ZipJobRecord $record): void;

    /**
     * Empties the user's slot.
     */
    public function delete(int $userId): void;

    /**
     * Empties every slot of this site, damaged ones included.
     */
    public function deleteAll(): void;

    /**
     * Returns every stored record of this site.
     *
     * @return ZipJobRecord[]
     */
    public function all(): array;
}
