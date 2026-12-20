<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Backup\Job\SitePause;

\defined('ABSPATH') || exit();

/**
 * What a restore needs to know about the running site: its folders, pause, protected paths, drive folder, table prefix and this plugin.
 */
final class RestoreSite
{
    private SiteSources $sources;

    private SitePause $pause;

    private ProtectedPaths $protected;

    private string $siteFolder;

    private string $tablePrefix;

    private string $pluginBasename;

    /**
     * Keeps the site facts.
     */
    public function __construct(SiteSources $sources, SitePause $pause, ProtectedPaths $protected, string $siteFolder, string $tablePrefix, string $pluginBasename)
    {
        $this->sources        = $sources;
        $this->pause          = $pause;
        $this->protected      = $protected;
        $this->siteFolder     = $siteFolder;
        $this->tablePrefix    = $tablePrefix;
        $this->pluginBasename = $pluginBasename;
    }

    /**
     * Returns the facts of the running site.
     */
    public static function forSite(): self
    {
        global $wpdb;

        return new self(
            SiteSources::forSite(),
            SitePause::forSite(),
            ProtectedPaths::forSite(),
            BackupPaths::siteFolder(home_url()),
            $wpdb->prefix,
            plugin_basename(BITAPPS_FM_MAIN_FILE)
        );
    }

    /**
     * Returns the root folder of each source the site has, by source ID.
     *
     * @return array<string, string>
     */
    public function roots(): array
    {
        return $this->sources->roots();
    }

    /**
     * Returns the site pause.
     */
    public function pause(): SitePause
    {
        return $this->pause;
    }

    /**
     * Returns the paths a restore never writes.
     */
    public function protectedPaths(): ProtectedPaths
    {
        return $this->protected;
    }

    /**
     * Returns the site's folder name on backup drives.
     */
    public function siteFolder(): string
    {
        return $this->siteFolder;
    }

    /**
     * Returns the live table prefix.
     */
    public function tablePrefix(): string
    {
        return $this->tablePrefix;
    }

    /**
     * Returns this plugin's basename, as active_plugins lists it.
     */
    public function pluginBasename(): string
    {
        return $this->pluginBasename;
    }
}
