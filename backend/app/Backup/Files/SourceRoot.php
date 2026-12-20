<?php

namespace BitApps\FM\Backup\Files;

\defined('ABSPATH') || exit();

/**
 * One place backup files come from: a folder, the folders inside it that belong to another source, and its site-relative name.
 */
final class SourceRoot
{
    private string $id;

    private string $root;

    private string $prefix;

    /**
     * @var string[]
     */
    private array $excludedRoots;

    private ?string $onlyName;

    /**
     * Keeps the source; $onlyName limits it to one file directly in the root (wp-config.php).
     *
     * @param string[] $excludedRoots absolute paths inside the root that another source covers
     */
    public function __construct(string $id, string $root, string $prefix, array $excludedRoots = [], ?string $onlyName = null)
    {
        $this->id            = $id;
        $this->root          = rtrim($root, '/');
        $this->prefix        = $prefix;
        $this->excludedRoots = array_map(static fn (string $path): string => rtrim($path, '/'), $excludedRoots);
        $this->onlyName      = $onlyName;
    }

    /**
     * Returns the source ID: wp-content, uploads, core or config.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the absolute root folder.
     */
    public function root(): string
    {
        return $this->root;
    }

    /**
     * Returns the site-relative name of the root ('' for core and config).
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Returns the one file name this source is limited to, or null.
     */
    public function onlyName(): ?string
    {
        return $this->onlyName;
    }

    /**
     * Tells whether an absolute path belongs to this source and to no other.
     */
    public function owns(string $path): bool
    {
        $path = rtrim($path, '/');
        if ($this->onlyName !== null) {
            return $path === $this->root . '/' . $this->onlyName;
        }

        if (!self::isInside($path, $this->root)) {
            return false;
        }

        foreach ($this->excludedRoots as $excluded) {
            if (self::isInside($path, $excluded)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the site-relative path of a path relative to the root.
     */
    public function sitePath(string $relative): string
    {
        if ($this->prefix === '' || $relative === '') {
            return $this->prefix . $relative;
        }

        return $this->prefix . '/' . $relative;
    }

    /**
     * Tells whether a path is the folder itself or below it.
     */
    private static function isInside(string $path, string $folder): bool
    {
        return $path === $folder || strpos($path, $folder . '/') === 0;
    }
}
