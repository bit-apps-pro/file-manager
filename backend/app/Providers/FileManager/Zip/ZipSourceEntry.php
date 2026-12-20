<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use JsonException;

\defined('ABSPATH') || exit();

/**
 * One item to put in the zip: its zip name, its absolute source path, and the size and mtime from the scan.
 */
final class ZipSourceEntry
{
    private string $name;

    private string $path;

    private int $size;

    private int $mtime;

    private bool $isFolder;

    /**
     * Validates the item and cleans its zip name; folders must have size 0.
     */
    public function __construct(string $name, string $path, int $size, int $mtime, bool $isFolder)
    {
        if ($size < 0 || ($isFolder && $size !== 0)) {
            throw new ZipWriterException('Refused zip entry with an invalid size: ' . $size);
        }

        $this->name     = ZipEntryName::clean($name, $isFolder);
        $this->path     = $path;
        $this->size     = $size;
        $this->mtime    = $mtime;
        $this->isFolder = $isFolder;
    }

    /**
     * Rebuilds an entry from one line written by toJsonLine().
     */
    public static function fromJsonLine(string $line): self
    {
        try {
            $data = json_decode($line, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ZipWriterException('The zip job entry list is damaged.', 0, $e);
        }

        if (!\is_array($data)) {
            throw new ZipWriterException('The zip job entry list is damaged.');
        }

        return self::fromArray($data);
    }

    /**
     * Rebuilds an entry from toArray() data.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            self::decodeBytes($data['name'] ?? null),
            self::decodeBytes($data['path'] ?? null),
            (int) ($data['size'] ?? -1),
            (int) ($data['mtime'] ?? 0),
            (bool) ($data['folder'] ?? false)
        );
    }

    /**
     * Encodes the entry as one JSON line; names and paths are base64, so any byte (even a newline) stays inside the line.
     */
    public function toJsonLine(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Returns a JSON-safe array of the entry.
     */
    public function toArray(): array
    {
        return [
            'name'   => base64_encode($this->name),
            'path'   => base64_encode($this->path),
            'size'   => $this->size,
            'mtime'  => $this->mtime,
            'folder' => $this->isFolder,
        ];
    }

    /**
     * Returns the cleaned zip name (folders end with "/").
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Returns the absolute source path.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Returns the size found by the scan; exactly this many bytes are zipped.
     */
    public function size(): int
    {
        return $this->size;
    }

    /**
     * Returns the modification time (Unix seconds).
     */
    public function mtime(): int
    {
        return $this->mtime;
    }

    /**
     * Tells whether the entry is a folder.
     */
    public function isFolder(): bool
    {
        return $this->isFolder;
    }

    /**
     * Decodes a base64 field or throws.
     *
     * @param mixed $value
     */
    private static function decodeBytes($value): string
    {
        $bytes = \is_string($value) ? base64_decode($value, true) : false;
        if ($bytes === false) {
            throw new ZipWriterException('The zip job entry list is damaged.');
        }

        return $bytes;
    }
}
