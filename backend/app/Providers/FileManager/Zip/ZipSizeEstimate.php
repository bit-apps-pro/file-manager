<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use Generator;
use IteratorAggregate;

\defined('ABSPATH') || exit();

/**
 * Passes zip entries through unchanged and adds up the disk space the finished zip may need (worst case: all stored).
 *
 * Per entry: its bytes, fixed header room, and the name twice (local header and central directory), plus a margin.
 *
 * @implements IteratorAggregate<int, ZipSourceEntry>
 */
final class ZipSizeEstimate implements IteratorAggregate
{
    private const ENTRY_OVERHEAD_BYTES = 100;

    private const NAME_COPIES = 2;

    private const MARGIN_DIVISOR = 100;

    private iterable $entries;

    private int $bytes = 0;

    /**
     * @param iterable<ZipSourceEntry> $entries
     */
    public function __construct(iterable $entries)
    {
        $this->entries = $entries;
    }

    /**
     * Yields the entries and counts each one.
     *
     * @return Generator<int, mixed>
     */
    public function getIterator(): Generator
    {
        $this->bytes = 0;
        foreach ($this->entries as $entry) {
            if ($entry instanceof ZipSourceEntry) {
                $this->bytes += $entry->size() + self::ENTRY_OVERHEAD_BYTES + self::NAME_COPIES * \strlen($entry->name());
            }

            yield $entry;
        }
    }

    /**
     * Returns the estimate of the last full pass, with a 1 % margin.
     */
    public function bytes(): int
    {
        return $this->bytes + intdiv($this->bytes, self::MARGIN_DIVISOR);
    }
}
