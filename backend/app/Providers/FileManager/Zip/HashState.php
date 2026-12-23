<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use HashContext;

\defined('ABSPATH') || exit();

/**
 * Saves a running hash (CRC, SHA-256) as text between requests; the caller's signed state protects the text.
 */
final class HashState
{
    /**
     * Returns the hash context as text.
     */
    public static function export(HashContext $context): string
    {
        return base64_encode(serialize($context));
    }

    /**
     * Restores a hash context, or returns null for any other data; only HashContext may be created, never another class.
     */
    public static function import(string $data): ?HashContext
    {
        $context = unserialize((string) base64_decode($data, true), ['allowed_classes' => [HashContext::class]]);

        return $context instanceof HashContext ? $context : null;
    }
}
