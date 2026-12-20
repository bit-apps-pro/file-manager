<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Builds safe zip entry names: relative, no dot parts, no backslash or control characters (no "zip slip").
 */
final class ZipEntryName
{
    public const MAX_LENGTH = 0xFFFF;

    private const SEPARATOR = '/';

    private const REPLACEMENT = '_';

    private const UNSAFE_CHARACTERS = '/[\x00-\x1F\x7F\\\\]/';

    private const DRIVE_PREFIX = '/^([A-Za-z]):/';

    private const FORBIDDEN_PARTS = ['', '.', '..'];

    /**
     * Returns the cleaned zip name (folders end with "/"), or throws when the name could leave the extract folder.
     */
    public static function clean(string $name, bool $isFolder): string
    {
        if ($isFolder && substr($name, -1) === self::SEPARATOR) {
            $name = substr($name, 0, -1);
        }

        $parts = explode(self::SEPARATOR, $name);
        foreach ($parts as $index => $part) {
            if (\in_array($part, self::FORBIDDEN_PARTS, true)) {
                throw new ZipWriterException('Refused zip entry name with an empty, "." or ".." part: ' . self::printable($name));
            }

            $parts[$index] = preg_replace(self::UNSAFE_CHARACTERS, self::REPLACEMENT, $part);
        }

        $parts[0] = preg_replace(self::DRIVE_PREFIX, '$1' . self::REPLACEMENT, $parts[0]);
        $clean    = implode(self::SEPARATOR, $parts) . ($isFolder ? self::SEPARATOR : '');

        if (\strlen($clean) > self::MAX_LENGTH) {
            throw new ZipWriterException('Refused zip entry name longer than ' . self::MAX_LENGTH . ' bytes.');
        }

        return $clean;
    }

    /**
     * Tells whether a name is valid UTF-8, which decides the zip UTF-8 flag.
     */
    public static function isUtf8(string $name): bool
    {
        return preg_match('//u', $name) === 1;
    }

    /**
     * Makes a name safe to show in an error message.
     */
    private static function printable(string $name): string
    {
        return json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
