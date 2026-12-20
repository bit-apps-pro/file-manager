<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Providers\FileManager\Zip\FileOps;
use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * An append-only file of JSON lines, one per change to the live files, read backwards to undo them.
 */
final class RestoreJournal
{
    private const MAX_LINE_BYTES = 8192;

    private const LINE_END = "\n";

    private string $file;

    /**
     * Keeps the journal file path.
     */
    public function __construct(string $file)
    {
        $this->file = $file;
    }

    /**
     * Appends one entry and flushes it, so it is on disk before the change it describes.
     */
    public function append(array $entry): void
    {
        $handle = FileOps::open($this->file, 'ab');

        try {
            FileOps::write($handle, json_encode($entry, JSON_THROW_ON_ERROR) . self::LINE_END);
            FileOps::flush($handle);
        } finally {
            FileOps::close($handle);
        }
    }

    /**
     * Returns the journal size in bytes (0 when there is no journal).
     */
    public function size(): int
    {
        clearstatcache(true, $this->file);

        return is_file($this->file) ? (int) filesize($this->file) : 0;
    }

    /**
     * Returns the last entry, or null when the journal is empty.
     */
    public function last(): ?array
    {
        $found = $this->before($this->size());

        return $found === null ? null : $found[0];
    }

    /**
     * Returns the entry of the line that ends at $offset and the offset where that line starts, or null at the start.
     *
     * @return null|array{0: array, 1: int}
     */
    public function before(int $offset): ?array
    {
        if ($offset <= 0) {
            return null;
        }

        $start  = max(0, $offset - self::MAX_LINE_BYTES);
        $handle = FileOps::open($this->file, 'rb');

        try {
            FileOps::seek($handle, $start);
            $chunk = FileOps::readExactly($handle, $offset - $start);
        } finally {
            FileOps::close($handle);
        }

        $lineStart = strrpos($chunk, self::LINE_END, -2);
        if ($lineStart === false && $start > 0) {
            throw new RuntimeException('The restore journal is damaged.');
        }

        $from  = $lineStart === false ? 0 : $lineStart + 1;
        $entry = json_decode(substr($chunk, $from, -1), true);
        if (!\is_array($entry) || substr($chunk, -1) !== self::LINE_END) {
            throw new RuntimeException('The restore journal is damaged.');
        }

        return [$entry, $start + $from];
    }
}
