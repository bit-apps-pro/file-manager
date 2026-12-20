<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;
use Generator;
use IteratorAggregate;

\defined('ABSPATH') || exit();

/**
 * The checked targets of one folder download; iterating walks them through the volume driver and yields the zip entries.
 *
 * Only items the driver marks readable and not hidden are included; a hidden or unreadable folder is left out with
 * all its content, and a folder the disk refuses to list appears empty. Memory stays flat: one item at a time.
 *
 * @implements IteratorAggregate<int, ZipSourceEntry>
 */
final class ZipSource implements IteratorAggregate
{
    private LocalFileSystemDriver $volume;

    /**
     * @var ZipSourceEntry[]
     */
    private array $targets;

    private int $maxBytes;

    private int $entryCount = 0;

    private int $totalBytes = 0;

    /**
     * @param ZipSourceEntry[] $targets  checked top-level items, named relative to their parent folder
     * @param int              $maxBytes total size limit; 0 means no limit
     */
    public function __construct(LocalFileSystemDriver $volume, array $targets, int $maxBytes = 0)
    {
        $this->volume   = $volume;
        $this->targets  = $targets;
        $this->maxBytes = $maxBytes;
    }

    /**
     * Tells whether the driver lets the user see and read an item.
     */
    public static function isIncluded(array $stat): bool
    {
        return !empty($stat['read']) && empty($stat['hidden']) && isset($stat['name'], $stat['mime']);
    }

    /**
     * Builds the zip entry for an item from its elFinder stat.
     */
    public static function entryFromStat(string $name, string $path, array $stat): ZipSourceEntry
    {
        $isFolder = $stat['mime'] === 'directory';

        return new ZipSourceEntry($name, $path, $isFolder ? 0 : (int) ($stat['size'] ?? 0), (int) ($stat['ts'] ?? 0), $isFolder);
    }

    /**
     * Returns the volume root's absolute path, which the zip writer checks every source path against.
     */
    public function rootPath(): string
    {
        return $this->volume->getPath($this->volume->root());
    }

    /**
     * Returns the checked top-level items, before any walk.
     *
     * @return ZipSourceEntry[]
     */
    public function targets(): array
    {
        return $this->targets;
    }

    /**
     * Walks the targets depth first; every pass counts the totals again (keys are not unique: read values only).
     *
     * @throws ZipSourceException TOO_LARGE as soon as the total size passes the limit
     *
     * @return Generator<int, ZipSourceEntry>
     */
    public function getIterator(): Generator
    {
        $this->entryCount = 0;
        $this->totalBytes = 0;

        foreach ($this->targets as $target) {
            yield $this->counted($target);
            if ($target->isFolder()) {
                yield from $this->folderContent($target);
            }
        }
    }

    /**
     * Returns the number of entries of the last full pass.
     */
    public function entryCount(): int
    {
        return $this->entryCount;
    }

    /**
     * Returns the total file bytes of the last full pass.
     */
    public function totalBytes(): int
    {
        return $this->totalBytes;
    }

    /**
     * Yields the included items below a folder entry, each named below the folder's zip name.
     *
     * @return Generator<int, ZipSourceEntry>
     */
    private function folderContent(ZipSourceEntry $folder): Generator
    {
        foreach ($this->volume->streamFolder($folder->path()) as $path => $stat) {
            if (!self::isIncluded($stat)) {
                continue;
            }

            $entry = self::entryFromStat($folder->name() . $stat['name'], $path, $stat);
            yield $this->counted($entry);
            if ($entry->isFolder()) {
                yield from $this->folderContent($entry);
            }
        }
    }

    /**
     * Adds an entry to the totals and enforces the size limit.
     */
    private function counted(ZipSourceEntry $entry): ZipSourceEntry
    {
        ++$this->entryCount;
        $this->totalBytes += $entry->size();
        if ($this->maxBytes > 0 && $this->totalBytes > $this->maxBytes) {
            throw new ZipSourceException(ZipSourceException::TOO_LARGE);
        }

        return $entry;
    }
}
