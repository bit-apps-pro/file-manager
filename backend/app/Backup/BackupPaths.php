<?php

namespace BitApps\FM\Backup;

use BitApps\FM\Drive\Access\DriveAccess;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * Names and paths of backups on a drive: bit-file-manager-backups/<site folder>/<backup ID>/<file>.
 *
 * Every part of a path is checked against a strict allow-list before it is joined, so no input can leave a backup folder.
 */
final class BackupPaths
{
    public const ROOT = DriveAccess::BACKUP_FOLDER;

    public const MANIFEST = 'manifest.json';

    public const DATABASE = 'database';

    public const SOURCES = [self::DATABASE, 'wp-content', 'uploads'];

    public const PART_PATTERN = '/^(database|wp-content|uploads)-\d{3,5}\.zip(\.enc)?\z/';

    public const ENCRYPTED_SUFFIX = '.enc';

    private const SITE_PATTERN = '/^[a-z0-9._-]{1,200}\z/';

    private const UNSAFE_SITE_CHARACTERS = '/[^a-z0-9._-]+/';

    private const FALLBACK_SITE = 'site';

    /**
     * Returns the site folder name for a home URL: host, port and path in lower case, with "/" as "_" and other odd characters as "-".
     */
    public static function siteFolder(string $homeUrl): string
    {
        $parts = parse_url($homeUrl) ?: [];
        $path  = trim((string) ($parts['path'] ?? ''), '/');
        $name  = ($parts['host'] ?? '') . (isset($parts['port']) ? '-' . $parts['port'] : '') . ($path === '' ? '' : '_' . str_replace('/', '_', $path));
        $name  = trim((string) preg_replace(self::UNSAFE_SITE_CHARACTERS, '-', strtolower($name)), '-_');

        return self::isSiteFolder($name) ? $name : self::FALLBACK_SITE;
    }

    /**
     * Returns the part file name for a source and number, e.g. wp-content-001.zip, or wp-content-001.zip.enc when encrypted.
     */
    public static function partName(string $sourceId, int $number, bool $encrypted = false): string
    {
        $name = \sprintf('%s-%03d.zip', $sourceId, $number) . ($encrypted ? self::ENCRYPTED_SUFFIX : '');
        if (!self::isPartName($name)) {
            throw new InvalidArgumentException('There is no backup part for this source.');
        }

        return $name;
    }

    /**
     * Tells whether a name is exactly a part file name.
     */
    public static function isPartName(string $name): bool
    {
        return preg_match(self::PART_PATTERN, $name) === 1;
    }

    /**
     * Tells whether a name is an encrypted part file name.
     */
    public static function isEncryptedPart(string $name): bool
    {
        return self::isPartName($name) && substr($name, -\strlen(self::ENCRYPTED_SUFFIX)) === self::ENCRYPTED_SUFFIX;
    }

    /**
     * Tells whether a name is the manifest or a part file.
     */
    public static function isBackupFile(string $name): bool
    {
        return $name === self::MANIFEST || self::isPartName($name);
    }

    /**
     * Returns the drive folder that holds a site's backups.
     */
    public static function siteRoot(string $siteFolder): string
    {
        if (!self::isSiteFolder($siteFolder)) {
            throw new InvalidArgumentException('The backup site folder is not valid.');
        }

        return self::ROOT . '/' . $siteFolder;
    }

    /**
     * Returns the drive path of a backup folder, or of one file in it; throws for any part that is not on its allow-list.
     */
    public static function remotePath(string $siteFolder, string $backupId, string $file = ''): string
    {
        $folder = self::siteRoot($siteFolder) . '/' . BackupId::assertValid($backupId);
        if ($file === '') {
            return $folder;
        }

        if (!self::isBackupFile($file)) {
            throw new InvalidArgumentException('This is not a file of a backup.');
        }

        return $folder . '/' . $file;
    }

    /**
     * Tells whether a name is a safe site folder: allowed characters only, and not only dots.
     */
    private static function isSiteFolder(string $name): bool
    {
        return preg_match(self::SITE_PATTERN, $name) === 1 && trim($name, '.') !== '';
    }
}
