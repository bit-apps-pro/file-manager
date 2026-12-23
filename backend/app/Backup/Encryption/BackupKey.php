<?php

namespace BitApps\FM\Backup\Encryption;

\defined('ABSPATH') || exit();

/**
 * Turns a passphrase into a backup key with Argon2id, and checks a passphrase against a backup's key check.
 */
final class BackupKey
{
    public const BYTES = 32;

    private const KEY_CHECK_CONTEXT = 'bit-file-manager:key-check:v1';

    /**
     * Returns the 32-byte key for the passphrase exactly as typed and the backup's key settings.
     */
    public static function derive(string $passphrase, KeyParams $params): string
    {
        return sodium_crypto_pwhash(self::BYTES, $passphrase, $params->salt(), $params->ops(), $params->mem(), SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    /**
     * Returns the key check kept in the manifest: a keyed hash that reveals nothing about the key.
     */
    public static function check(string $key): string
    {
        return sodium_crypto_generichash(self::KEY_CHECK_CONTEXT, $key, KeyParams::KEY_CHECK_BYTES);
    }

    /**
     * Tells whether the passphrase makes the key the backup was encrypted with.
     */
    public static function fits(string $passphrase, KeyParams $params): bool
    {
        return hash_equals($params->keyCheck(), self::check(self::derive($passphrase, $params)));
    }
}
