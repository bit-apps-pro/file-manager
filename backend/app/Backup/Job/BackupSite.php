<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Backup\Files\SkipRules;
use BitApps\FM\Backup\ManifestSignature;
use BitApps\FM\Config;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Providers\AccessControlProvider;

\defined('ABSPATH') || exit();

/**
 * The site a backup reads: its file sources, its folder name on the drive, the folders always left out, and the facts the manifest records.
 */
final class BackupSite
{
    private SiteSources $sources;

    private string $siteFolder;

    /**
     * @var string[]
     */
    private array $alwaysSkipped;

    private SitePause $pause;

    private array $facts;

    private ManifestSignature $signature;

    private SecretBox $box;

    /**
     * Keeps the site's parts.
     *
     * @param string[] $alwaysSkipped site-relative folders to leave out (this plugin's private folders and filter additions)
     * @param array    $facts         siteUrl, wordpress, php, plugin, tablePrefix, dbCharset, dbCollate
     */
    public function __construct(SiteSources $sources, string $siteFolder, array $alwaysSkipped, SitePause $pause, array $facts, ManifestSignature $signature, SecretBox $box)
    {
        $this->sources       = $sources;
        $this->siteFolder    = $siteFolder;
        $this->alwaysSkipped = $alwaysSkipped;
        $this->pause         = $pause;
        $this->facts         = $facts;
        $this->signature     = $signature;
        $this->box           = $box;
    }

    /**
     * Returns the running site.
     */
    public static function forSite(): self
    {
        global $wpdb;

        $sources = SiteSources::forSite();
        $skipped = [];
        foreach (AccessControlProvider::PRIVATE_DIR_NAMES as $name) {
            $skipped[] = $sources->sitePath(Config::uploadBaseDir() . DIRECTORY_SEPARATOR . $name);
        }

        $extra = apply_filters(SkipRules::FILTER, []);
        foreach (\is_array($extra) ? $extra : [] as $path) {
            $skipped[] = \is_string($path) ? trim($path, '/') : null;
        }

        return new self($sources, BackupPaths::siteFolder(home_url()), array_values(array_filter($skipped)), SitePause::forSite(), [
            'siteUrl'     => home_url(),
            'wordpress'   => get_bloginfo('version'),
            'php'         => PHP_VERSION,
            'plugin'      => Config::VERSION,
            'tablePrefix' => $wpdb->prefix,
            'dbCharset'   => $wpdb->charset,
            'dbCollate'   => $wpdb->collate,
        ], ManifestSignature::forSite(), SecretBox::forSite());
    }

    /**
     * Returns the file sources.
     */
    public function sources(): SiteSources
    {
        return $this->sources;
    }

    /**
     * Returns the site's folder name on the drive.
     */
    public function siteFolder(): string
    {
        return $this->siteFolder;
    }

    /**
     * Returns the skip rules for a backup with these admin patterns.
     *
     * @param string[] $adminPatterns
     */
    public function skipRules(array $adminPatterns): SkipRules
    {
        return new SkipRules($adminPatterns, $this->alwaysSkipped, $this->sources->uploadsPrefix());
    }

    /**
     * Returns the site pause used during the database export.
     */
    public function pause(): SitePause
    {
        return $this->pause;
    }

    /**
     * Returns the facts the manifest records about the site.
     */
    public function facts(): array
    {
        return $this->facts;
    }

    /**
     * Returns the signer of the backup manifest.
     */
    public function signature(): ManifestSignature
    {
        return $this->signature;
    }

    /**
     * Returns the box that seals this site's secrets, such as a job's passphrase copy and stream state.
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
