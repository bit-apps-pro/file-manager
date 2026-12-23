<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * The "Max zip download size" setting: allowed values in megabytes and their size in bytes.
 */
final class ZipSizeLimit
{
    public const NO_LIMIT = 0;

    public const DEFAULT_MB = 2048;

    public const MAX_MB = 1048576;

    private const BYTES_PER_MB = 1048576;

    /**
     * Tells if a value is a whole number of megabytes from 0 (no limit) to MAX_MB; accepts an int or a numeric string.
     *
     * @param mixed $value
     */
    public static function isValidMb($value): bool
    {
        if (!\is_int($value) && !\is_string($value)) {
            return false;
        }

        $range = ['min_range' => self::NO_LIMIT, 'max_range' => self::MAX_MB];

        return filter_var($value, FILTER_VALIDATE_INT, ['options' => $range]) !== false;
    }

    /**
     * Returns a stored value as megabytes, or the default when it is missing or not valid.
     *
     * @param mixed $value
     */
    public static function mbOrDefault($value): int
    {
        return self::isValidMb($value) ? (int) $value : self::DEFAULT_MB;
    }

    /**
     * Converts megabytes to bytes; 0 stays 0 (no limit).
     */
    public static function toBytes(int $mb): int
    {
        return $mb * self::BYTES_PER_MB;
    }
}
