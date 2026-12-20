<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Encodes zip headers and end records (PKWARE APPNOTE 6.3), with ZIP64 fields for values at or above the threshold.
 */
final class ZipRecords
{
    public const ZIP64_LIMIT = 0xFFFFFFFF;

    private const MAX_UINT16 = 0xFFFF;

    private const SIGNATURE_LOCAL = 0x04034B50;

    private const SIGNATURE_CENTRAL = 0x02014B50;

    private const SIGNATURE_ZIP64_END = 0x06064B50;

    private const SIGNATURE_ZIP64_LOCATOR = 0x07064B50;

    private const SIGNATURE_END = 0x06054B50;

    private const VERSION_DEFAULT = 20;

    private const VERSION_ZIP64 = 45;

    private const MADE_BY_UNIX = 3 << 8;

    private const FLAG_UTF8 = 0x0800;

    private const ZIP64_EXTRA_ID = 0x0001;

    private const EXTRA_HEADER_SIZE = 4;

    private const ZIP64_LOCAL_EXTRA_SIZE = 16;

    private const ZIP64_END_RECORD_SIZE = 44;

    private const LOCAL_HEADER_SIZE = 30;

    private const LOCAL_CRC_OFFSET = 14;

    private const ATTRIBUTES_FOLDER = (040755 << 16) | 0x10;

    private const ATTRIBUTES_FILE = 0100644 << 16;

    // Deflate can grow incompressible data a little, so local headers switch to ZIP64 early (0xF0000000 for the default limit).
    private const LOCAL_ZIP64_MARGIN_DIVISOR = 16;

    private const DOS_MIN_YEAR = 1980;

    private const DOS_MAX_YEAR = 2107;

    private const DOS_MIN_DATETIME = (1 << 21) | (1 << 16);

    private const DOS_MAX_DATETIME = ((self::DOS_MAX_YEAR - self::DOS_MIN_YEAR) << 25) | (12 << 21) | (31 << 16) | (23 << 11) | (59 << 5) | 29;

    private int $zip64Threshold;

    /**
     * Sets the value at which ZIP64 fields start; only tests pass a lower value than ZIP64_LIMIT.
     */
    public function __construct(int $zip64Threshold = self::ZIP64_LIMIT)
    {
        if ($zip64Threshold < 1 || $zip64Threshold > self::ZIP64_LIMIT) {
            throw new ZipWriterException('The ZIP64 threshold must be between 1 and ' . self::ZIP64_LIMIT . '.');
        }

        $this->zip64Threshold = $zip64Threshold;
    }

    /**
     * Returns the value at which ZIP64 fields start.
     */
    public function zip64Threshold(): int
    {
        return $this->zip64Threshold;
    }

    /**
     * Tells whether an entry of this size needs a ZIP64 extra in its local header (decided before its data is written).
     */
    public function needsLocalZip64(int $size): bool
    {
        return $size >= $this->zip64Threshold - intdiv($this->zip64Threshold, self::LOCAL_ZIP64_MARGIN_DIVISOR);
    }

    /**
     * Encodes a local file header with CRC and sizes left as placeholders.
     */
    public function localHeader(ZipSourceEntry $entry, int $method, bool $zip64): string
    {
        $name  = $entry->name();
        $extra = $zip64 ? pack('vvPP', self::ZIP64_EXTRA_ID, self::ZIP64_LOCAL_EXTRA_SIZE, 0, 0) : '';
        $size  = $zip64 ? self::ZIP64_LIMIT : 0;

        return pack(
            'VvvvVVVVvv',
            self::SIGNATURE_LOCAL,
            $zip64 ? self::VERSION_ZIP64 : self::VERSION_DEFAULT,
            self::flags($name),
            $method,
            self::dosDateTime($entry->mtime()),
            0,
            $size,
            $size,
            \strlen($name),
            \strlen($extra)
        ) . $name . $extra;
    }

    /**
     * Returns the bytes that fill in a written local header, keyed by their offset from the header start.
     *
     * @return array<int, string>
     */
    public function localHeaderPatches(ZipSourceEntry $entry, bool $zip64, int $crc, int $compressedSize): array
    {
        $size = $entry->size();
        if (!$zip64 && ($this->needsZip64($compressedSize) || $this->needsZip64($size))) {
            throw new ZipWriterException('The entry grew past the size its local header allows: ' . $entry->name());
        }

        if (!$zip64) {
            return [self::LOCAL_CRC_OFFSET => pack('VVV', $crc, $compressedSize, $size)];
        }

        $zip64Sizes = self::LOCAL_HEADER_SIZE + \strlen($entry->name()) + self::EXTRA_HEADER_SIZE;

        return [
            self::LOCAL_CRC_OFFSET => pack('V', $crc),
            $zip64Sizes            => pack('PP', $size, $compressedSize),
        ];
    }

    /**
     * Encodes a central directory record, with a ZIP64 extra for each field at or above the threshold.
     */
    public function centralRecord(ZipSourceEntry $entry, int $method, bool $localZip64, int $crc, int $compressedSize, int $headerOffset): string
    {
        $name  = $entry->name();
        $size  = $entry->size();
        $extra = $this->zip64Extra([$size, $compressedSize, $headerOffset]);

        return pack(
            'VvvvvVVVVvvvvvVV',
            self::SIGNATURE_CENTRAL,
            self::MADE_BY_UNIX | self::VERSION_ZIP64,
            ($localZip64 || $extra !== '') ? self::VERSION_ZIP64 : self::VERSION_DEFAULT,
            self::flags($name),
            $method,
            self::dosDateTime($entry->mtime()),
            $crc,
            $this->field32($compressedSize),
            $this->field32($size),
            \strlen($name),
            \strlen($extra),
            0,
            0,
            0,
            $entry->isFolder() ? self::ATTRIBUTES_FOLDER : self::ATTRIBUTES_FILE,
            $this->field32($headerOffset)
        ) . $name . $extra;
    }

    /**
     * Encodes the records after the central directory: ZIP64 end record and locator when needed, then the end record.
     */
    public function endRecords(int $entryCount, int $centralOffset, int $centralSize): string
    {
        $zip64 = $entryCount >= self::MAX_UINT16 || $this->needsZip64($centralOffset) || $this->needsZip64($centralSize);
        $count = min($entryCount, self::MAX_UINT16);

        return ($zip64 ? $this->zip64EndRecords($entryCount, $centralOffset, $centralSize) : '')
            . pack('VvvvvVVv', self::SIGNATURE_END, 0, 0, $count, $count, $this->field32($centralSize), $this->field32($centralOffset), 0);
    }

    /**
     * Encodes the ZIP64 end record and its locator; the record starts right after the central directory.
     */
    private function zip64EndRecords(int $entryCount, int $centralOffset, int $centralSize): string
    {
        $version = self::MADE_BY_UNIX | self::VERSION_ZIP64;

        return pack('VPvvVVPPPP', self::SIGNATURE_ZIP64_END, self::ZIP64_END_RECORD_SIZE, $version, self::VERSION_ZIP64, 0, 0, $entryCount, $entryCount, $centralSize, $centralOffset)
            . pack('VVPV', self::SIGNATURE_ZIP64_LOCATOR, 0, $centralOffset + $centralSize, 1);
    }

    /**
     * Encodes the ZIP64 extra field holding, in spec order, each value that does not fit in 32 bits.
     *
     * @param int[] $values
     */
    private function zip64Extra(array $values): string
    {
        $data = '';
        foreach ($values as $value) {
            if ($this->needsZip64($value)) {
                $data .= pack('P', $value);
            }
        }

        return $data === '' ? '' : pack('vv', self::ZIP64_EXTRA_ID, \strlen($data)) . $data;
    }

    /**
     * Tells whether a size or offset must go into a ZIP64 field.
     */
    private function needsZip64(int $value): bool
    {
        return $value >= $this->zip64Threshold;
    }

    /**
     * Returns the 32-bit header value: the value itself, or 0xFFFFFFFF when it lives in a ZIP64 field.
     */
    private function field32(int $value): int
    {
        return $this->needsZip64($value) ? self::ZIP64_LIMIT : $value;
    }

    /**
     * Returns the general purpose flags: the UTF-8 flag only for valid UTF-8 names.
     */
    private static function flags(string $name): int
    {
        return ZipEntryName::isUtf8($name) ? self::FLAG_UTF8 : 0;
    }

    /**
     * Converts a Unix time to the MS-DOS date and time used in zip headers, clamped to the range DOS can hold.
     */
    private static function dosDateTime(int $timestamp): int
    {
        $date = getdate($timestamp);
        if ($date['year'] < self::DOS_MIN_YEAR) {
            return self::DOS_MIN_DATETIME;
        }

        if ($date['year'] > self::DOS_MAX_YEAR) {
            return self::DOS_MAX_DATETIME;
        }

        return (($date['year'] - self::DOS_MIN_YEAR) << 25) | ($date['mon'] << 21) | ($date['mday'] << 16)
                                                            | ($date['hours'] << 11) | ($date['minutes'] << 5) | ($date['seconds'] >> 1);
    }
}
