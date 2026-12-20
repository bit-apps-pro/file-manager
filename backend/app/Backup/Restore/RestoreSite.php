<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Backup\Job\SitePause;
use BitApps\FM\Drive\Secret\SecretBox;

\defined('ABSPATH') || exit();

/**
 * What a restore needs to know about the running site: its folders, pause, protected paths, drive folder, table prefix, this plugin and its secret box.
 */
final class RestoreSite
{
    private SiteSources $sources;

    private SitePause $pause;

    private ProtectedPaths $protected;

    private string $siteFolder;

    private string $tablePrefix;

    private string $pluginBasename;

    private SecretBox $box;

    /**
     * Keeps the site facts.
     */
    public function __construct(SiteSources $sources, SitePause $pause, ProtectedPaths $protected, string $siteFolder, string $tablePrefix, string $pluginBasename, SecretBox $box)
    {
        $this->sources        = $sources;
        $this->pause          = $pause;
        $this->protected      = $protected;
        $this->siteFolder     = $siteFolder;
        $this->tablePrefix    = $tablePrefix;
        $this->pluginBasename = $pluginBasename;
        $this->box            = $box;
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
            plugin_basename(BITAPPS_FM_MAIN_FILE),
            SecretBox::forSite()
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

    /**
     * Returns the box that seals the restore's passphrase copy and stream state.
     */
    public function secretBox(): SecretBox
    {
        return $this->box;
    }

    /**
     * Returns the site's saved backup passphrase.
     */
    public function passphrase(): BackupPassphrase
    {
        return new BackupPassphrase($this->box);
    }
}
