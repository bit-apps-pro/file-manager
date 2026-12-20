<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

/**
 * URL-safe Base64 without padding (RFC 4648 §5), as OAuth state and PKCE values use it.
 */
final class Base64Url
{
    /**
     * Returns the URL-safe Base64 text of the bytes.
     */
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Returns the URL-safe Base64 text of $length random bytes.
     */
    public static function random(int $length): string
    {
        return self::encode(random_bytes($length));
    }
}
