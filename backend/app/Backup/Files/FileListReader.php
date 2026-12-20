<?php

namespace BitApps\FM\Backup\Files;

use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use Generator;
use JsonException;
use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Cuts the backup file list into batches, one per zip part, and reads a batch's entries without holding them all in memory.
 */
final class FileListReader
{
    private string $listFile;

    /**
     * Keeps the list file.
     */
    public function __construct(string $listFile)
    {
        $this->listFile = $listFile;
    }

    /**
     * Returns the next batch from a list offset: one source, at least one item, then items while their bytes plus $entryBytes each stay within $maxBytes; null at the end.
     *
     * @return null|array{sourceId: string, from: int, to: int, bytes: int, count: int}
     */
    public function nextBatch(int $offset, int $maxBytes, int $entryBytes = 0): ?array
    {
        $handle = FileOps::open($this->listFile, 'rb');
        $batch  = ['sourceId' => null, 'from' => $offset, 'to' => $offset, 'bytes' => 0, 'count' => 0];

        try {
            FileOps::seek($handle, $offset);
            while (($line = fgets($handle)) !== false) {
                $item = self::decode($line);
                if ($batch['sourceId'] !== null && ($item['s'] !== $batch['sourceId'] || $batch['bytes'] + $item['size'] + ($batch['count'] + 1) * $entryBytes > $maxBytes)) {
                    break;
                }

                $batch['sourceId'] = $item['s'];
                $batch['bytes'] += $item['size'];
                ++$batch['count'];
                $batch['to'] = FileOps::tell($handle);
            }
        } finally {
            FileOps::close($handle);
        }

        return $batch['count'] === 0 ? null : $batch;
    }

    /**
     * Yields the entries of the list between two offsets that nextBatch() returned.
     *
     * @return Generator<ZipSourceEntry>
     */
    public function entries(int $from, int $to): Generator
    {
        $handle = FileOps::open($this->listFile, 'rb');

        try {
            FileOps::seek($handle, $from);
            while (FileOps::tell($handle) < $to && ($line = fgets($handle)) !== false) {
                yield ZipSourceEntry::fromArray(self::decode($line));
            }
        } finally {
            FileOps::close($handle);
        }
    }

    /**
     * Decodes one list line, or throws when the list is damaged.
     */
    private static function decode(string $line): array
    {
        try {
            $item = json_decode($line, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('The backup file list is damaged.', 0, $e);
        }

        if (!\is_array($item) || !\is_string($item['s'] ?? null) || !\is_int($item['size'] ?? null)) {
            throw new RuntimeException('The backup file list is damaged.');
        }

        return $item;
    }
}
