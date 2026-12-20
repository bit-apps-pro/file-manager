<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\Files\SiteSources;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * Checks a zip entry name from a backup part: only plain relative names in the part's own layout pass, and a bad name is refused, never cleaned.
 */
final class RestorePath
{
    public const MAX_BYTES = 4096;

    private const DATABASE_SOURCE = 'database';

    private const DATABASE_NAME = '/^database(\/\d{6}\.sql)?\z/';

    private const FILE_SOURCES = [SiteSources::CONTENT, SiteSources::UPLOADS];

    private const UNSAFE_CHARACTERS = '/[\x00-\x1F\x7F\\\\]/';

    private const DRIVE_LETTER = '/^[A-Za-z]:/';

    private const FOLDER_SUFFIX = '/';

    /**
     * Returns the checked name without a folder's trailing slash, or throws InvalidArgumentException for anything unsafe.
     */
    public static function check(string $sourceId, string $name): string
    {
        $path = substr($name, -1) === self::FOLDER_SUFFIX ? substr($name, 0, -1) : $name;
        if (!self::isPlainRelative($path) || \strlen($name) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Unsafe entry name.');
        }

        $fitsSource = $sourceId                      === self::DATABASE_SOURCE
            ? preg_match(self::DATABASE_NAME, $path) === 1
            : \in_array($sourceId, self::FILE_SOURCES, true);
        if (!$fitsSource) {
            throw new InvalidArgumentException('Entry name outside its part.');
        }

        return $path;
    }

    /**
     * Tells whether a path is valid UTF-8 with no control characters or backslashes, no drive letter, and only real, non-empty segments.
     */
    private static function isPlainRelative(string $path): bool
    {
        if ($path === '' || preg_match('//u', $path) !== 1 || preg_match(self::UNSAFE_CHARACTERS, $path) === 1 || preg_match(self::DRIVE_LETTER, $path) === 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
