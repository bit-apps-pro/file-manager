<?php

namespace BitApps\FM\Backup\Encryption;

\defined('ABSPATH') || exit();

/**
 * The encrypted part file layout: magic, secretstream header, then 1 MiB chunks each bound to its index; the last one is tagged final.
 */
final class PartFormat
{
    public const MAGIC = "BFMENC1\n";

    public const HEAD_BYTES = 32;

    public const CHUNK = KeyParams::CHUNK;

    public const SEALED_CHUNK = self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    public const RANGE_CHUNKS = 8;

    /**
     * Returns the additional data that binds a chunk to its place in the file.
     */
    public static function additionalData(int $index): string
    {
        return pack('J', $index);
    }
}
