<?php

namespace BitApps\FM\Backup\Files;

\defined('ABSPATH') || exit();

/**
 * One place backup files come from: a folder and its site-relative name.
 */
final class SourceRoot
{
    private string $id;

    private string $root;

    private string $prefix;

    /**
     * Keeps the source.
     */
    public function __construct(string $id, string $root, string $prefix)
    {
        $this->id     = $id;
        $this->root   = rtrim($root, '/');
        $this->prefix = $prefix;
    }

    /**
     * Returns the source ID: wp-content or uploads.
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
     * Returns the site-relative name of the root.
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Tells whether an absolute path is the root or below it.
     */
    public function owns(string $path): bool
    {
        $path = rtrim($path, '/');

        return $path === $this->root || strpos($path, $this->root . '/') === 0;
    }

    /**
     * Returns the site-relative path of a path relative to the root.
     */
    public function sitePath(string $relative): string
    {
        return $relative === '' ? $this->prefix : $this->prefix . '/' . $relative;
    }
}
