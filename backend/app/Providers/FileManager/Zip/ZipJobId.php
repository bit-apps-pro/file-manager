<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Creates and checks zip job IDs: 128 random bits as 32 lowercase hex characters, safe to use as a folder name.
 */
final class ZipJobId
{
    private const RANDOM_BYTES = 16;

    private const PATTERN = '/\A[a-f0-9]{32}\z/';

    /**
     * Returns a new random job ID.
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(self::RANDOM_BYTES));
    }

    /**
     * Tells whether a value has the exact job ID form (no separators, dots, uppercase or trailing newline).
     */
    public static function isValid(string $id): bool
    {
        return preg_match(self::PATTERN, $id) === 1;
    }

    /**
     * Returns the ID, or throws ZipJobException INVALID_ID before the value can reach a path.
     */
    public static function assertValid(string $id): string
    {
        if (!self::isValid($id)) {
            throw new ZipJobException(ZipJobException::INVALID_ID);
        }

        return $id;
    }
}
