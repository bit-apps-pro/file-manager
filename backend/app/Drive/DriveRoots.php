<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Drive\Elfinder\RemoteVolumeDriver;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\FileRoot;
use InvalidArgumentException;

/**
 * Turns the drives a user may see into file manager roots; a drive that cannot be built is marked and left out.
 */
final class DriveRoots
{
    private DriveRecords $records;

    private StorageFactory $factory;

    private DriveAccess $access;

    /**
     * Uses the saved drives, the storage factory and the access rules.
     */
    public function __construct(DriveRecords $records, StorageFactory $factory, DriveAccess $access)
    {
        $this->records = $records;
        $this->factory = $factory;
        $this->access  = $access;
    }

    /**
     * Returns a root for each drive the user (id 0 = guest) may use, in the drives' saved order.
     *
     * @param string[] $roles
     *
     * @return FileRoot[]
     */
    public function forUser(int $userId, array $roles): array
    {
        $roots = [];
        foreach ($this->records->all() as $drive) {
            $granted = $this->access->commandsFor($drive, $userId, $roles);
            $storage = $granted === [] ? null : $this->storageOf($drive);
            if ($storage !== null) {
                $roots[] = FileRoot::forDrive($drive, $storage, $granted, $this->disabledCommands($granted));
            }
        }

        return $roots;
    }

    /**
     * Returns every command any drive grants the user (id 0 = guest), without building storage.
     *
     * @param string[] $roles
     *
     * @return string[]
     */
    public function grantedCommands(int $userId, array $roles): array
    {
        $granted = [];
        foreach ($this->records->all() as $drive) {
            $granted[] = $this->access->commandsFor($drive, $userId, $roles);
        }

        return array_values(array_unique(array_merge([], ...$granted)));
    }

    /**
     * Builds the drive's storage; on unreadable secrets or broken settings saves the matching status and returns null.
     */
    private function storageOf(DriveRecord $drive): ?Storage
    {
        try {
            return $this->factory->forDrive($drive);
        } catch (SecretUnreadable $e) {
            $this->records->save($drive->withStatus(DriveStatus::NEEDS_RECONNECT));
        } catch (InvalidArgumentException $e) {
            $this->records->save($drive->withStatus(DriveStatus::ERROR));
        }

        return null;
    }

    /**
     * Returns the commands to turn off on the drive: every plugin command not granted, plus the ones a drive never runs.
     *
     * @param string[] $granted
     *
     * @return string[]
     */
    private function disabledCommands(array $granted): array
    {
        return array_values(array_unique(array_merge($this->access->notGranted($granted), RemoteVolumeDriver::ALWAYS_DISABLED)));
    }
}
