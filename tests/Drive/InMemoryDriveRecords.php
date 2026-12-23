<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveRecords;

/**
 * Drive records kept in an array, for tests.
 */
final class InMemoryDriveRecords implements DriveRecords
{
    /**
     * @var array<int, DriveRecord>
     */
    private array $drives = [];

    private int $lastId = 0;

    /**
     * Returns the drive with this id, or null.
     */
    public function find(int $id): ?DriveRecord
    {
        return $this->drives[$id] ?? null;
    }

    /**
     * Returns every drive, oldest first.
     */
    public function all(): array
    {
        return array_values($this->drives);
    }

    /**
     * Stores the drive and gives a new drive the next id.
     */
    public function save(DriveRecord $drive): DriveRecord
    {
        $id                 = $drive->id() ?? ++$this->lastId;
        $saved              = $drive->withId($id);
        $this->drives[$id]  = $saved;

        return $saved;
    }

    /**
     * Removes the drive with this id.
     */
    public function delete(int $id): void
    {
        unset($this->drives[$id]);
    }
}
