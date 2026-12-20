<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Builds the file name a zip job is offered under, only from the checked targets (never from client text).
 */
final class ZipName
{
    public const FALLBACK = 'files';

    public const EXTENSION = '.zip';

    public const MAX_CHARACTERS = 100;

    private const UNSAFE_CHARACTERS = '/[\x00-\x1F\x7F\/\\\\]+/';

    private const NON_ASCII_BYTES = '/[\x80-\xFF]/';

    private const REPLACEMENT = '_';

    private const DOTS_ONLY = '/^\.*$/';

    /**
     * Returns "<name>.zip": the one target's name, else the shared parent folder's name, else "files.zip".
     *
     * @param ZipSourceEntry[] $targets  the top-level items of the zip
     * @param string           $rootPath the volume root, whose real folder name is never used
     */
    public static function forTargets(array $targets, string $rootPath): string
    {
        return self::clean(self::baseName($targets, $rootPath)) . self::EXTENSION;
    }

    /**
     * Picks the name before cleaning.
     *
     * @param ZipSourceEntry[] $targets
     */
    private static function baseName(array $targets, string $rootPath): string
    {
        if (\count($targets) === 1) {
            return rtrim(reset($targets)->name(), '/');
        }

        $parents = array_unique(array_map(static fn (ZipSourceEntry $target) => \dirname($target->path()), $targets));
        $parent  = reset($parents);

        return \count($parents) === 1 && $parent !== rtrim($rootPath, '/\\') ? basename($parent) : self::FALLBACK;
    }

    /**
     * Replaces separators and control characters, keeps valid UTF-8 only, and shortens long names.
     */
    private static function clean(string $name): string
    {
        $name = preg_replace(self::UNSAFE_CHARACTERS, self::REPLACEMENT, $name);
        if (preg_match('//u', $name) !== 1) {
            $name = preg_replace(self::NON_ASCII_BYTES, self::REPLACEMENT, $name);
        }

        preg_match('/^.{0,' . self::MAX_CHARACTERS . '}/us', $name, $match);
        $name = trim($match[0]);

        return preg_match(self::DOTS_ONLY, $name) === 1 ? self::FALLBACK : $name;
    }
}
