<?php

namespace BitApps\FM\Http\Services\Backups;

use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Http\Services\ZipJob\ContentDisposition;
use BitApps\FM\Http\Services\ZipJob\DownloadOutput;

\defined('ABSPATH') || exit();

/**
 * Sends one backup file to the browser: a redirect to a short-lived drive link when the drive gives one, else a relay through the site.
 */
final class BackupFileSender
{
    private const REDIRECT = 302;

    private const OK = 200;

    private const ZIP_TYPE = 'application/zip';

    private const JSON_TYPE = 'application/json';

    /**
     * Redirects to the file's drive link, or streams the file; the catalog refuses any file that is not the backup's own.
     */
    public function send(BackupCatalog $catalog, string $backupId, string $file, DownloadOutput $output): void
    {
        $link = $catalog->link($backupId, $file);
        if ($link !== null) {
            $output->begin(self::REDIRECT, ['Location' => $link, 'Cache-Control' => 'no-store']);

            return;
        }

        $catalog->relay($backupId, $file, [$output, 'write'], static function (int $size) use ($output, $file): void {
            $output->begin(self::OK, [
                'Content-Type'           => $file === BackupPaths::MANIFEST ? self::JSON_TYPE : self::ZIP_TYPE,
                'Content-Length'         => (string) $size,
                'Content-Disposition'    => ContentDisposition::attachment($file),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control'          => 'no-store',
            ]);
        });
    }
}
