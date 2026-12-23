<?php

namespace BitApps\FM\Drive\Cloud;

\defined('ABSPATH') || exit();

/**
 * Turns drive paths into service IDs by walking from the root folder, listing each folder at most once per request.
 *
 * Two items with the same name in one folder: the oldest keeps the name, each other gets "name (id:<first 6 of its ID>)"
 * before the extension, so a name never changes when a sibling is renamed or removed.
 */
final class PathResolver
{
    private const SEPARATOR = '/';

    private const SUFFIX_LENGTH = 6;

    /**
     * @var callable(string): CloudItem[]
     */
    private $listChildren;

    private string $rootId;

    /**
     * @var array<string, array<string, CloudItem>> folder ID => shown name => item
     */
    private array $listed = [];

    /**
     * @var array<string, true> IDs of the folders whose listing came from the service in this request
     */
    private array $fresh = [];

    private ?CloudCache $cache;

    /**
     * Uses the service's folder listing (folder ID to child items), the ID of the drive's root folder and the cache between requests.
     */
    public function __construct(callable $listChildren, string $rootId, ?CloudCache $cache = null)
    {
        $this->cache        = $cache;
        $this->listChildren = $listChildren;
        $this->rootId       = $rootId;
    }

    /**
     * Returns the ID of the root folder.
     */
    public function rootId(): string
    {
        return $this->rootId;
    }

    /**
     * Returns the ID of the item at the path, or null when there is none.
     */
    public function idOf(string $path): ?string
    {
        return $path === '' ? $this->rootId : $this->itemOf($path)?->id();
    }

    /**
     * Returns the item at a path below the root, or null when there is none.
     */
    public function itemOf(string $path): ?CloudItem
    {
        $folderId = $this->rootId;
        $item     = null;
        foreach (explode(self::SEPARATOR, $path) as $name) {
            if ($item !== null && !$item->isFolder()) {
                return null;
            }

            $item = $this->children($item === null ? $folderId : $item->id())[$name] ?? null;
            if ($item === null) {
                return null;
            }
        }

        return $item;
    }

    /**
     * Returns the items of a folder by the names the drive shows.
     *
     * @return array<string, CloudItem>
     */
    public function children(string $folderId): array
    {
        return $this->knownChildren($folderId) ?? $this->listed[$folderId] = self::shownNames($this->read($folderId));
    }

    /**
     * Returns the items of a folder as the service lists them in this request; changes must not trust an older listing.
     *
     * @return array<string, CloudItem>
     */
    public function freshChildren(string $folderId): array
    {
        if (!isset($this->fresh[$folderId])) {
            $this->listed[$folderId] = self::shownNames($this->read($folderId));
        }

        return $this->listed[$folderId];
    }

    /**
     * Drops the cached listing of a folder (all listings when the folder is not known), after a change inside it.
     */
    public function forget(string $folderPath): void
    {
        $item = $folderPath === '' ? null : $this->cachedItemOf($folderPath);
        if ($folderPath !== '' && $item === null) {
            $this->clear();

            return;
        }

        $folderId = $item === null ? $this->rootId : $item->id();
        unset($this->listed[$folderId], $this->fresh[$folderId]);
        $this->cache?->forgetListing($folderId);
    }

    /**
     * Drops every cached listing.
     */
    public function clear(): void
    {
        $this->listed = [];
        $this->fresh  = [];
        $this->cache?->clear();
    }

    /**
     * Reads a folder from the service and keeps the answer for the next requests.
     *
     * @return CloudItem[]
     */
    private function read(string $folderId): array
    {
        $items                  = ($this->listChildren)($folderId);
        $this->fresh[$folderId] = true;
        $this->cache?->keepListing($folderId, $items);

        return $items;
    }

    /**
     * Returns the items of a folder from this request's or the last requests' listing, or null when there is none.
     *
     * @return null|array<string, CloudItem>
     */
    private function knownChildren(string $folderId): ?array
    {
        $kept = isset($this->listed[$folderId]) ? null : $this->cache?->listing($folderId);
        if ($kept !== null) {
            $this->listed[$folderId] = self::shownNames($kept);
        }

        return $this->listed[$folderId] ?? null;
    }

    /**
     * Returns the item at a path using only cached listings, or null.
     */
    private function cachedItemOf(string $path): ?CloudItem
    {
        $folderId = $this->rootId;
        $item     = null;
        foreach (explode(self::SEPARATOR, $path) as $name) {
            $item = $this->knownChildren($folderId)[$name] ?? null;
            if ($item === null) {
                return null;
            }

            $folderId = $item->id();
        }

        return $item;
    }

    /**
     * Gives every item a unique shown name, keeping the service's order; the oldest of the same name keeps it.
     *
     * @param CloudItem[] $items
     *
     * @return array<string, CloudItem>
     */
    private static function shownNames(array $items): array
    {
        $names = self::namesById($items);
        $shown = [];
        foreach ($items as $item) {
            $shown[$names[$item->id()]] = $item;
        }

        return $shown;
    }

    /**
     * Returns item ID => shown name; a short ID suffix shared by two items of one name becomes the whole ID for both.
     *
     * @param CloudItem[] $items
     *
     * @return array<string, string>
     */
    private static function namesById(array $items): array
    {
        usort($items, static fn (CloudItem $a, CloudItem $b): int => [$a->created(), $a->id()] <=> [$b->created(), $b->id()]);

        $oldest = [];
        $short  = [];
        foreach ($items as $item) {
            if (!isset($oldest[$item->name()])) {
                $oldest[$item->name()] = $item->id();
            } else {
                $short[$item->name()][substr($item->id(), 0, self::SUFFIX_LENGTH)][] = $item->id();
            }
        }

        $names = [];
        foreach ($items as $item) {
            $prefix                = substr($item->id(), 0, self::SUFFIX_LENGTH);
            $names[$item->id()]    = $oldest[$item->name()] === $item->id()
                ? $item->name()
                : self::withSuffix($item->name(), \count($short[$item->name()][$prefix]) > 1 ? $item->id() : $prefix);
        }

        return $names;
    }

    /**
     * Returns the name with " (id:<id>)" before its extension.
     */
    private static function withSuffix(string $name, string $id): string
    {
        $dot = strrpos($name, '.');

        return $dot > 0
            ? substr($name, 0, $dot) . ' (id:' . $id . ')' . substr($name, $dot)
            : $name . ' (id:' . $id . ')';
    }
}
