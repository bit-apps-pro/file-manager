<?php

namespace BitApps\FM\Drive\Cloud;

\defined('ABSPATH') || exit();

/**
 * A file or folder as a cloud service lists it: its ID, name, size, times and whether it is locked.
 */
final class CloudItem
{
    private string $id;

    private string $name;

    private bool $isFolder;

    private int $size;

    private int $modified;

    private string $mime;

    private bool $locked;

    private int $created;

    /**
     * Keeps the item values; times are Unix seconds (0 when unknown); a locked item has no content to read or write.
     */
    public function __construct(string $id, string $name, bool $isFolder, int $size = 0, int $modified = 0, string $mime = '', bool $locked = false, int $created = 0)
    {
        $this->id       = $id;
        $this->name     = $name;
        $this->isFolder = $isFolder;
        $this->size     = $size;
        $this->modified = $modified;
        $this->mime     = $mime;
        $this->locked   = $locked;
        $this->created  = $created;
    }

    /**
     * Returns the service's ID of the item.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the item's name in the service.
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Tells whether the item is a folder.
     */
    public function isFolder(): bool
    {
        return $this->isFolder;
    }

    /**
     * Returns the size in bytes (0 for folders).
     */
    public function size(): int
    {
        return $this->size;
    }

    /**
     * Returns the last change time.
     */
    public function modified(): int
    {
        return $this->modified;
    }

    /**
     * Returns the MIME type the service gives, or an empty string.
     */
    public function mime(): string
    {
        return $this->mime;
    }

    /**
     * Tells whether the item can be neither read nor written.
     */
    public function locked(): bool
    {
        return $this->locked;
    }

    /**
     * Returns the creation time, which orders items with the same name.
     */
    public function created(): int
    {
        return $this->created;
    }

    /**
     * Returns the item as plain values, for the cache between requests.
     */
    public function toArray(): array
    {
        return [$this->id, $this->name, $this->isFolder, $this->size, $this->modified, $this->mime, $this->locked, $this->created];
    }

    /**
     * Returns the item kept with toArray().
     */
    public static function fromArray(array $values): self
    {
        return new self(...$values);
    }
}
