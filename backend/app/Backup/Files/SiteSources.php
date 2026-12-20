<?php

namespace BitApps\FM\Backup\Files;

use BitApps\FM\Backup\BackupOptions;

\defined('ABSPATH') || exit();

/**
 * Finds where a backup's files come from (wp-content, uploads outside it, core, wp-config.php), so no file is taken twice.
 */
final class SiteSources
{
    public const CONTENT = 'wp-content';

    public const UPLOADS = 'uploads';

    public const CORE = 'core';

    public const CONFIG = 'config';

    private const CONFIG_FILE = 'wp-config.php';

    private const SETTINGS_FILE = 'wp-settings.php';

    private string $abspath;

    private string $contentDir;

    private string $uploadsDir;

    private ?string $wpConfigFile;

    /**
     * Keeps the site's folders.
     */
    public function __construct(string $abspath, string $contentDir, string $uploadsDir, ?string $wpConfigFile)
    {
        $this->abspath      = rtrim($abspath, '/');
        $this->contentDir   = rtrim($contentDir, '/');
        $this->uploadsDir   = rtrim($uploadsDir, '/');
        $this->wpConfigFile = $wpConfigFile;
    }

    /**
     * Returns the sources of the running site.
     */
    public static function forSite(): self
    {
        return new self(ABSPATH, WP_CONTENT_DIR, (string) wp_upload_dir(null, false)['basedir'], self::findWpConfig(ABSPATH));
    }

    /**
     * Finds wp-config.php the way WordPress does: in ABSPATH, or one folder up when that folder is not another WordPress.
     */
    public static function findWpConfig(string $abspath): ?string
    {
        $abspath = rtrim($abspath, '/');
        if (is_file($abspath . '/' . self::CONFIG_FILE)) {
            return $abspath . '/' . self::CONFIG_FILE;
        }

        $parent = \dirname($abspath);

        return is_file($parent . '/' . self::CONFIG_FILE) && !is_file($parent . '/' . self::SETTINGS_FILE) ? $parent . '/' . self::CONFIG_FILE : null;
    }

    /**
     * Returns the sources a backup with these options reads, in backup order.
     *
     * @return SourceRoot[]
     */
    public function for(BackupOptions $options): array
    {
        if (!$options->files()) {
            return [];
        }

        $wanted = [self::CONTENT => true, self::UPLOADS => true, self::CORE => $options->core(), self::CONFIG => $options->wpConfig()];

        return array_values(array_filter($this->all(), static fn (SourceRoot $source): bool => $wanted[$source->id()]));
    }

    /**
     * Returns the site-relative path of an absolute path, or null when no source holds it.
     */
    public function sitePath(string $path): ?string
    {
        foreach ($this->all() as $source) {
            if ($source->owns($path)) {
                return $source->sitePath(ltrim(substr(rtrim($path, '/'), \strlen($source->root())), '/'));
            }
        }

        return null;
    }

    /**
     * Returns the site-relative name of the uploads folder.
     */
    public function uploadsPrefix(): string
    {
        return (string) $this->sitePath($this->uploadsDir);
    }

    /**
     * Returns every source the site has, in backup order.
     *
     * @return SourceRoot[]
     */
    private function all(): array
    {
        $sources = [new SourceRoot(self::CONTENT, $this->contentDir, self::CONTENT)];
        if (!self::isInside($this->uploadsDir, $this->contentDir)) {
            $sources[] = new SourceRoot(self::UPLOADS, $this->uploadsDir, self::UPLOADS);
        }

        $sources[] = new SourceRoot(self::CORE, $this->abspath, '', array_filter([$this->contentDir, $this->uploadsDir, $this->wpConfigFile]));
        if ($this->wpConfigFile !== null) {
            $sources[] = new SourceRoot(self::CONFIG, \dirname($this->wpConfigFile), '', [], basename($this->wpConfigFile));
        }

        return $sources;
    }

    /**
     * Tells whether a path is the folder itself or below it.
     */
    private static function isInside(string $path, string $folder): bool
    {
        return $path === $folder || strpos($path, $folder . '/') === 0;
    }
}
