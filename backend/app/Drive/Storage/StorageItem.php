<?php

namespace BitApps\FM\Drive\Storage;

\defined('ABSPATH') || exit();

/**
 * One file or folder on a drive; the path is relative to the drive root and uses '/' ('' is the root).
 */
final class StorageItem
{
    private string $path;

    private bool $isFolder;

    private int $size;

    private int $modified;

    private string $mime;

    private bool $locked;

    /**
     * Keeps the item values; $modified is a Unix time; a locked item cannot be read or written (such as a Google Doc).
     */
    public function __construct(string $path, bool $isFolder, int $size = 0, int $modified = 0, string $mime = '', bool $locked = false)
    {
        $this->locked   = $locked;
        $this->path     = $path;
        $this->isFolder = $isFolder;
        $this->size     = $size;
        $this->modified = $modified;
        $this->mime     = $mime;
    }

    /**
     * Returns the path relative to the drive root.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Returns the last path segment.
     */
    public function name(): string
    {
        $slash = strrpos($this->path, '/');

        return $slash === false ? $this->path : substr($this->path, $slash + 1);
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
     * Returns the last change as a Unix time, or 0 when unknown.
     */
    public function modified(): int
    {
        return $this->modified;
    }

    /**
     * Returns the MIME type the service reported, or '' when unknown.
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
}
