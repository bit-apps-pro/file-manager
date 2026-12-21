<?php

namespace BitApps\FM\Drive\Cloud;

\defined('ABSPATH') || exit();

/**
 * What one cloud drive told us a moment ago, kept between requests so browsing stays under the service's request limits.
 */
final class CloudCache
{
    private const LIFETIME_SECONDS = 60;

    private const MAX_ITEMS = 1000;

    private const KEY_PREFIX = 'bitapps_fm_cloud_';

    private string $scope;

    /**
     * Uses a scope that names the drive and its settings, so two drives never share answers.
     */
    public function __construct(string $scope)
    {
        $this->scope = $scope;
    }

    /**
     * Returns the kept items of a folder, or null when there are none.
     *
     * @return null|CloudItem[]
     */
    public function listing(string $folderId): ?array
    {
        $rows = get_transient($this->key('list', $folderId));

        return \is_array($rows) ? array_map([CloudItem::class, 'fromArray'], $rows) : null;
    }

    /**
     * Keeps the items of a folder, unless there are too many to store well.
     *
     * @param CloudItem[] $items
     */
    public function keepListing(string $folderId, array $items): void
    {
        if (\count($items) <= self::MAX_ITEMS) {
            set_transient($this->key('list', $folderId), array_map(static fn (CloudItem $item): array => $item->toArray(), $items), self::LIFETIME_SECONDS);
        }
    }

    /**
     * Forgets the items of a folder, after a change inside it.
     */
    public function forgetListing(string $folderId): void
    {
        delete_transient($this->key('list', $folderId));
    }

    /**
     * Returns a kept ID, or finds and keeps it.
     *
     * @param callable(): string $find
     */
    public function id(string $name, callable $find): string
    {
        $key  = $this->key('id', $name);
        $kept = get_transient($key);
        if (\is_string($kept) && $kept !== '') {
            return $kept;
        }

        $id = $find();
        set_transient($key, $id, self::LIFETIME_SECONDS);

        return $id;
    }

    /**
     * Forgets everything about the drive: a new generation makes the old keys unreachable until they expire.
     */
    public function clear(): void
    {
        set_transient($this->generationKey(), bin2hex(random_bytes(8)), 2 * self::LIFETIME_SECONDS);
    }

    /**
     * Returns the transient name of one kept answer in the current generation.
     */
    private function key(string $kind, string $id): string
    {
        return self::KEY_PREFIX . hash('sha256', implode('|', [$this->scope, (string) get_transient($this->generationKey()), $kind, $id]));
    }

    /**
     * Returns the transient name of the drive's generation.
     */
    private function generationKey(): string
    {
        return self::KEY_PREFIX . hash('sha256', $this->scope);
    }
}
