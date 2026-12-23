<?php

namespace BitApps\FM\Drive\Elfinder;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

use BitApps\FM\Config;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\ZipJobCleanupSchedule;
use RuntimeException;

/**
 * The private local folder that holds drive files for the length of one request (downloads, uploads, edits).
 */
final class DriveTempFolder
{
    public const DIR_NAME = '.drivetmp';

    private const FILE_PREFIX = 'drv-';

    private const SWEEP_AGE_SECONDS = 3600;

    private const UNUSABLE = 'The drive temp folder cannot be used. Ask the site admin to check the uploads folder permissions.';

    private const DENY_ALL = "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";

    private string $dir;

    /**
     * Uses the given folder.
     */
    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/\\');
    }

    /**
     * Returns the temp folder of the current site, below the plugin upload folder.
     */
    public static function forSite(): self
    {
        return new self(Config::uploadBaseDir() . DIRECTORY_SEPARATOR . self::DIR_NAME);
    }

    /**
     * Hooks the sweep onto the plugin's daily cleanup event.
     */
    public static function registerSweep(): void
    {
        add_action(ZipJobCleanupSchedule::CRON_HOOK, [self::class, 'sweepSite']);
    }

    /**
     * Deletes the current site's drive temp files that are older than an hour.
     */
    public static function sweepSite(): void
    {
        self::forSite()->sweep(self::SWEEP_AGE_SECONDS, time());
    }

    /**
     * Returns the folder path, creating it owner-only with a deny-all .htaccess and an index.php; errors never show the server path.
     */
    public function path(): string
    {
        try {
            FileOps::makePrivateDir($this->dir);
        } catch (RuntimeException $e) {
            throw new StorageException(self::UNUSABLE, 0, $e);
        }

        $htaccess = $this->dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, self::DENY_ALL);
        }

        bitapps_fm_harden_dir($this->dir);

        return $this->dir;
    }

    /**
     * Creates an empty file with a random name that only the owner can read, and returns its path.
     */
    public function newFile(): string
    {
        $file   = $this->path() . DIRECTORY_SEPARATOR . self::FILE_PREFIX . bin2hex(random_bytes(16));
        $handle = fopen($file, 'x');
        if ($handle === false) {
            throw new StorageException(self::UNUSABLE);
        }

        fclose($handle);
        chmod($file, 0600);

        return $file;
    }

    /**
     * Deletes temp files older than the given age; a request that died early leaves them behind.
     */
    public function sweep(int $olderThanSeconds, int $now): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . self::FILE_PREFIX . '*') ?: [] as $file) {
            if (is_file($file) && !is_link($file) && filemtime($file) < $now - $olderThanSeconds) {
                unlink($file);
            }
        }
    }
}
