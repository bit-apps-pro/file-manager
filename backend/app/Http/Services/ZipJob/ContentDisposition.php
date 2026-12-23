<?php

namespace BitApps\FM\Http\Services\ZipJob;

use BitApps\FM\Providers\FileManager\Zip\ZipEntryName;

\defined('ABSPATH') || exit();

/**
 * Builds a safe "Content-Disposition: attachment" value (RFC 6266): an ASCII filename plus a UTF-8 filename*.
 */
final class ContentDisposition
{
    public const FALLBACK_NAME = 'download.zip';

    private const STRIPPED = '/[\x00-\x1F\x7F"]+/';

    private const SEPARATORS = '/[\/\\\\]/';

    private const NON_ASCII_BYTES = '/[^\x20-\x7E]/';

    private const NOT_PLAIN_ASCII = '/[^\x20-\x7E]|%/u';

    private const REPLACEMENT = '_';

    /**
     * Returns the header value; CR, LF, other control characters and quotes are removed, slashes become "_".
     */
    public static function attachment(string $fileName): string
    {
        $name = trim(preg_replace(self::SEPARATORS, self::REPLACEMENT, preg_replace(self::STRIPPED, '', $fileName)));
        if (!ZipEntryName::isUtf8($name)) {
            $name = preg_replace(self::NON_ASCII_BYTES, self::REPLACEMENT, $name);
        }

        if ($name === '') {
            $name = self::FALLBACK_NAME;
        }

        $ascii = preg_replace(self::NOT_PLAIN_ASCII, self::REPLACEMENT, $name);

        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }
}
