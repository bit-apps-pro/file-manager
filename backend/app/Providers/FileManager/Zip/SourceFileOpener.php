<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Opens source files only when they are regular files inside the root, reached without any symbolic link.
 *
 * PHP has no O_NOFOLLOW, so the path is checked before and after fopen(), and the opened file must be the one
 * the path names after the open; a swap would have to undo itself between two checks to get through.
 */
final class SourceFileOpener
{
    private const FILE_TYPE_MASK = 0170000;

    private const FILE_TYPE_REGULAR = 0100000;

    private string $root;

    private string $realRoot;

    private string $rootFingerprint;

    /**
     * Resolves the root folder once; throws when it does not exist.
     */
    public function __construct(string $root)
    {
        clearstatcache(true);
        $realRoot = realpath($root);
        $stat     = $realRoot === false ? false : stat($realRoot);
        if ($stat === false || !is_dir($realRoot)) {
            throw new ZipWriterException('The zip source root does not exist: ' . $root);
        }

        $this->root            = self::withoutTrailingSeparator(self::normalize($root));
        $this->realRoot        = self::withoutTrailingSeparator(self::normalize($realRoot));
        $this->rootFingerprint = $realRoot . "\0" . $stat['dev'] . ':' . $stat['ino'];
    }

    /**
     * Returns the root's real path and identity, so a job can refuse a root that was swapped after it started.
     */
    public function rootFingerprint(): string
    {
        return $this->rootFingerprint;
    }

    /**
     * Opens a source file for reading after the root, symlink and identity checks.
     *
     * @return resource
     */
    public function open(string $path)
    {
        $realPath = $this->resolveInsideRoot($path);
        // Checked before fopen() too, because opening a FIFO or device could block the step.
        self::assertRegularFile(lstat($realPath), $path);
        $handle = FileOps::open($realPath, 'rb');

        try {
            $this->assertOpenedFileIsAtPath($handle, $path);
        } catch (ZipWriterException $e) {
            FileOps::close($handle);

            throw $e;
        }

        return $handle;
    }

    /**
     * Throws unless the open file is a regular file and, checked afresh, still the file the path names inside the root.
     *
     * @param resource $handle
     */
    private function assertOpenedFileIsAtPath($handle, string $path): void
    {
        $opened = fstat($handle);
        self::assertRegularFile($opened, $path);
        $realPath = $this->resolveInsideRoot($path);
        clearstatcache(true);
        $current = lstat($realPath);
        if ($current === false || $current['dev'] !== $opened['dev'] || $current['ino'] !== $opened['ino']) {
            throw new ZipWriterException('The zip source changed while it was opened: ' . $path);
        }
    }

    /**
     * Returns the real path, or throws unless it is exactly the given path below the real root (no link, no "..", no escape).
     */
    private function resolveInsideRoot(string $path): string
    {
        clearstatcache(true);
        $path   = self::normalize($path);
        $prefix = $this->root . '/';
        if (strpos($path, $prefix) !== 0 || is_link($path)) {
            throw new ZipWriterException('The zip source is outside the root or is a symbolic link: ' . $path);
        }

        $realPath = realpath($path);
        $expected = $this->realRoot . '/' . substr($path, \strlen($prefix));
        if ($realPath === false || self::normalize($realPath) !== $expected) {
            throw new ZipWriterException('The zip source leaves the root or passes a symbolic link: ' . $path);
        }

        return $realPath;
    }

    /**
     * Throws unless the stat result describes a regular file.
     *
     * @param array|false $stat
     */
    private static function assertRegularFile($stat, string $path): void
    {
        if ($stat === false || ($stat['mode'] & self::FILE_TYPE_MASK) !== self::FILE_TYPE_REGULAR) {
            throw new ZipWriterException('The zip source is not a regular file: ' . $path);
        }
    }

    /**
     * Uses "/" as the only separator on Windows; elsewhere a backslash is a normal name character.
     */
    private static function normalize(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    /**
     * Removes trailing "/" so the root "/" becomes "" and joins stay single-slashed.
     */
    private static function withoutTrailingSeparator(string $path): string
    {
        return rtrim($path, '/');
    }
}
