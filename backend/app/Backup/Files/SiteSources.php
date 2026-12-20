<?php

namespace BitApps\FM\Backup\Files;

use BitApps\FM\Backup\BackupOptions;

\defined('ABSPATH') || exit();

/**
 * Finds where a backup's files come from (wp-content, and uploads when it sits outside wp-content), so no file is taken twice.
 */
final class SiteSources
{
    public const CONTENT = 'wp-content';

    public const UPLOADS = 'uploads';

    private string $contentDir;

    private string $uploadsDir;

    /**
     * Keeps the site's folders.
     */
    public function __construct(string $contentDir, string $uploadsDir)
    {
        $this->contentDir = rtrim($contentDir, '/');
        $this->uploadsDir = rtrim($uploadsDir, '/');
    }

    /**
     * Returns the sources of the running site.
     */
    public static function forSite(): self
    {
        return new self(WP_CONTENT_DIR, (string) wp_upload_dir(null, false)['basedir']);
    }

    /**
     * Returns the sources a backup with these options reads, in backup order.
     *
     * @return SourceRoot[]
     */
    public function for(BackupOptions $options): array
    {
        return $options->files() ? $this->all() : [];
    }

    /**
     * Returns the root folder of every source the site has, by source ID.
     *
     * @return array<string, string>
     */
    public function roots(): array
    {
        $roots = [];
        foreach ($this->all() as $source) {
            $roots[$source->id()] = $source->root();
        }

        return $roots;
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
