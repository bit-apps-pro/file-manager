<?php

namespace BitApps\FM\Backup\Files;

\defined('ABSPATH') || exit();

/**
 * Decides which site paths a backup leaves out: caches, other backup plugins' folders, this plugin's private folders and admin patterns.
 *
 * Paths are checked one by one; the file list never enters a skipped folder, so the items inside need no check.
 */
final class SkipRules
{
    public const BACKUP_JOBS_DIR = '.backupjobs';

    public const FILTER = 'bitapps_fm_backup_skip_paths';

    public const ALWAYS = [
        'wp-content/cache',
        'wp-content/et-cache',
        'wp-content/litespeed',
        'wp-content/upgrade',
        'wp-content/upgrade-temp-backup',
        'wp-content/updraft',
        'wp-content/ai1wm-backups',
        'wp-content/backups-dup-lite',
        'wp-content/backups-dup-pro',
        'wp-content/wpvividbackups',
        'wp-content/backup-db',
    ];

    public const ALWAYS_IN_UPLOADS = ['backwpup-*', 'backupbuddy_backups'];

    /**
     * @var string[] folder globs where "*" stays inside one name
     */
    private array $folders;

    /**
     * @var string[] admin globs where "*" also crosses "/"
     */
    private array $patterns;

    /**
     * Keeps the rules; plugin folders inside uploads follow the uploads folder's site-relative name.
     *
     * @param string[] $adminPatterns
     * @param string[] $privateDirs   this plugin's private folders, site-relative
     * @param string[] $extraPaths    more folders to skip, site-relative (from the filter)
     */
    public function __construct(array $adminPatterns, array $privateDirs, string $uploadsPrefix, array $extraPaths = [])
    {
        $inUploads      = array_map(static fn (string $name): string => $uploadsPrefix . '/' . $name, self::ALWAYS_IN_UPLOADS);
        $this->folders  = array_merge(self::ALWAYS, $inUploads, $privateDirs, $extraPaths);
        $this->patterns = $adminPatterns;
    }

    /**
     * Tells whether the site path (a file or a folder) is left out of the backup.
     */
    public function skips(string $sitePath): bool
    {
        foreach ($this->folders as $folder) {
            if (fnmatch($folder, $sitePath, FNM_PATHNAME | FNM_PERIOD)) {
                return true;
            }
        }

        foreach ($this->patterns as $pattern) {
            if (fnmatch($pattern, $sitePath)) {
                return true;
            }
        }

        return false;
    }
}
