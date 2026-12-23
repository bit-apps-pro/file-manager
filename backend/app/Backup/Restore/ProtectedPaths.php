<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Providers\AccessControlProvider;

\defined('ABSPATH') || exit();

/**
 * The paths a restore never writes: this plugin's folder, private folder names at any depth, and the uploads root guard files.
 */
final class ProtectedPaths
{
    private const UPLOADS_ROOT_FILES = ['.htaccess', 'index.php'];

    /**
     * @var array<string, string[]> source ID => relative paths protected with everything below them
     */
    private array $prefixes;

    /**
     * @var string[]
     */
    private array $privateNames;

    /**
     * Keeps the protected relative paths per source and the private folder names.
     *
     * @param array<string, string[]> $prefixes
     * @param string[]                $privateNames
     */
    public function __construct(array $prefixes, array $privateNames)
    {
        $this->prefixes     = $prefixes;
        $this->privateNames = $privateNames;
    }

    /**
     * Returns the protected paths of the running site.
     */
    public static function forSite(): self
    {
        return self::forFolders(WP_CONTENT_DIR, (string) wp_upload_dir(null, false)['basedir'], plugin_dir_path(BITAPPS_FM_MAIN_FILE));
    }

    /**
     * Returns the protected paths for these folders; uploads inside wp-content belong to the wp-content source.
     */
    public static function forFolders(string $contentDir, string $uploadsDir, string $pluginDir): self
    {
        $content  = self::real($contentDir);
        $prefixes = [SiteSources::CONTENT => [], SiteSources::UPLOADS => []];
        $plugin   = self::relative(self::real($pluginDir), $content);
        if ($plugin !== null && $plugin !== '') {
            $prefixes[SiteSources::CONTENT][] = $plugin;
        }

        $uploads = self::relative(self::real($uploadsDir), $content);
        $source  = $uploads === null ? SiteSources::UPLOADS : SiteSources::CONTENT;
        foreach (self::UPLOADS_ROOT_FILES as $name) {
            $prefixes[$source][] = $uploads === null || $uploads === '' ? $name : $uploads . '/' . $name;
        }

        return new self($prefixes, AccessControlProvider::PRIVATE_DIR_NAMES);
    }

    /**
     * Tells whether a restore must leave this path (relative to its source root) alone.
     */
    public function isProtected(string $sourceId, string $relativePath): bool
    {
        if (array_intersect(explode('/', $relativePath), $this->privateNames) !== []) {
            return true;
        }

        foreach ($this->prefixes[$sourceId] ?? [] as $prefix) {
            if (self::relative($relativePath, $prefix) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the path relative to a folder ('' for the folder itself), or null when it is not inside.
     */
    private static function relative(string $path, string $folder): ?string
    {
        if ($path === $folder) {
            return '';
        }

        return strncmp($path, $folder . '/', \strlen($folder) + 1) === 0 ? substr($path, \strlen($folder) + 1) : null;
    }

    /**
     * Returns the real path, or the path without a trailing slash when it does not exist.
     */
    private static function real(string $path): string
    {
        return realpath($path) ?: rtrim($path, '/');
    }
}
