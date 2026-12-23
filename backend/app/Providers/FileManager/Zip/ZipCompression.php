<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Chooses store or deflate per entry: already-compressed formats are stored, because deflate costs
 * about 15x more time on them and saves almost nothing.
 */
final class ZipCompression
{
    public const STORE = 0;

    public const DEFLATE = 8;

    private const STORED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'heif', 'jxl',
        'mp4', 'm4v', 'mov', 'mkv', 'webm', 'ogv',
        'mp3', 'm4a', 'aac', 'ogg', 'opus', 'flac',
        'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst', 'lz4', 'lzma',
        'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub', 'jar', 'apk',
        'woff', 'woff2', 'pdf',
    ];

    /**
     * Returns the zip method for an entry: STORE for folders, compressed formats, hosts without zlib and files over the deflate limit, DEFLATE otherwise.
     */
    public static function methodFor(ZipSourceEntry $entry, ?int $deflateMaxBytes = null): int
    {
        if ($entry->isFolder() || !self::canDeflate() || ($deflateMaxBytes !== null && $entry->size() > $deflateMaxBytes)) {
            return self::STORE;
        }

        $extension = strtolower(pathinfo($entry->name(), PATHINFO_EXTENSION));

        return \in_array($extension, self::STORED_EXTENSIONS, true) ? self::STORE : self::DEFLATE;
    }

    /**
     * Tells whether PHP has the zlib functions the writer uses for deflate.
     */
    private static function canDeflate(): bool
    {
        return \function_exists('deflate_init') && \function_exists('deflate_add');
    }
}
