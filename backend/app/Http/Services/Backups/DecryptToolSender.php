<?php

namespace BitApps\FM\Http\Services\Backups;

use BitApps\FM\Http\Services\ZipJob\ContentDisposition;
use BitApps\FM\Http\Services\ZipJob\DownloadOutput;
use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Sends the standalone decrypt script as a plain-text download, so the browser saves it and never runs or shows it as a page.
 */
final class DecryptToolSender
{
    public const FILE_NAME = 'bfm-decrypt.php';

    /**
     * Sends the script with download headers.
     */
    public function send(DownloadOutput $output): void
    {
        $script = file_get_contents(self::path());
        if ($script === false) {
            throw new RuntimeException('The decrypt tool cannot be read.');
        }

        $output->begin(200, [
            'Content-Type'           => 'text/plain; charset=utf-8',
            'Content-Disposition'    => ContentDisposition::attachment(self::FILE_NAME),
            'Content-Length'         => (string) \strlen($script),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $output->write($script);
    }

    /**
     * Returns the script's path inside the plugin.
     */
    private static function path(): string
    {
        return \dirname(__DIR__, 4) . '/tools/' . self::FILE_NAME;
    }
}
