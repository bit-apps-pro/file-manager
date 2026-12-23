<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Manifest;
use BitApps\FM\Backup\ManifestSignature;

/**
 * Builds manifests for restore tests.
 */
final class RestoreFixtures
{
    public const SALT = 'restore-test-salt';

    public const ID = '20261220-153000-a1b2c3';

    /**
     * Returns the fields of a backup of https://example.com/blog with a database part and two file parts.
     */
    public static function fields(array $changes = []): array
    {
        return array_replace([
            'id'           => self::ID,
            'createdAt'    => '2026-12-20T15:30:00Z',
            'siteUrl'      => 'https://example.com/blog',
            'wordpress'    => '7.2',
            'tablePrefix'  => 'wp_',
            'contents'     => ['database' => true, 'files' => true],
            'parts'        => [
                ['file' => 'database-001.zip', 'source' => 'database', 'size' => 100, 'sha256' => str_repeat('a', 64), 'rawBytes' => 400],
                ['file' => 'wp-content-001.zip', 'source' => 'wp-content', 'size' => 300, 'sha256' => str_repeat('b', 64), 'rawBytes' => 500],
                ['file' => 'uploads-001.zip', 'source' => 'uploads', 'size' => 200, 'sha256' => str_repeat('c', 64), 'rawBytes' => 250],
            ],
            'tables'       => [['name' => 'wp_posts', 'type' => 'table', 'rows' => 3]],
            'warnings'     => [],
            'warningCount' => 0,
        ], $changes);
    }

    /**
     * Returns a manifest signed with the test salt.
     */
    public static function signed(array $changes = []): Manifest
    {
        return Manifest::build(self::fields($changes))->signedWith(new ManifestSignature(self::SALT));
    }

    /**
     * Returns a manifest without a signature.
     */
    public static function unsigned(array $changes = []): Manifest
    {
        return Manifest::build(self::fields($changes));
    }
}
