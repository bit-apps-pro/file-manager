<?php

namespace BitApps\FM\Drive\Secret;

\defined('ABSPATH') || exit();

/**
 * Seals drive secrets with libsodium secretbox, using a key derived from the site's auth salt.
 */
final class SecretBox
{
    private const VERSION_PREFIX = 'v1:';

    private const KEY_CONTEXT = 'bit-file-manager:drive-secrets:v1';

    private const SALT_SCHEME = 'auth';

    private string $salt;

    /**
     * Uses the given salt as the key source.
     */
    public function __construct(string $salt)
    {
        $this->salt = $salt;
    }

    /**
     * Returns a box keyed by this site's auth salt from wp-config.php.
     */
    public static function forSite(): self
    {
        return new self(wp_salt(self::SALT_SCHEME));
    }

    /**
     * Encrypts the secrets array into versioned, base64 text.
     */
    public function seal(array $secrets): string
    {
        return $this->sealString((string) json_encode($secrets));
    }

    /**
     * Decrypts sealed text back into the secrets array, or throws SecretUnreadable.
     */
    public function open(string $sealed): array
    {
        $secrets = json_decode($this->openString($sealed), true);
        if (!\is_array($secrets)) {
            throw new SecretUnreadable();
        }

        return $secrets;
    }

    /**
     * Encrypts one string into versioned, base64 text.
     */
    public function sealString(string $plain): string
    {
        $key    = $this->key();
        $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = sodium_crypto_secretbox($plain, $nonce, $key);
        self::wipe($key);

        return self::VERSION_PREFIX . base64_encode($nonce . $sealed);
    }

    /**
     * Decrypts sealed text back into the string, or throws SecretUnreadable.
     */
    public function openString(string $sealed): string
    {
        $raw   = self::unwrap($sealed);
        $key   = $this->key();
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key
        );
        self::wipe($key);

        if (!\is_string($plain)) {
            throw new SecretUnreadable();
        }

        return $plain;
    }

    /**
     * Returns nonce plus ciphertext from sealed text, or throws when the text is not in our format.
     */
    private static function unwrap(string $sealed): string
    {
        if (strpos($sealed, self::VERSION_PREFIX) !== 0) {
            throw new SecretUnreadable();
        }

        $raw = base64_decode(substr($sealed, \strlen(self::VERSION_PREFIX)), true);
        if (!\is_string($raw) || \strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new SecretUnreadable();
        }

        return $raw;
    }

    /**
     * Wipes the key from memory; sodium_compat (WordPress's fallback) cannot do this and would throw.
     */
    private static function wipe(string &$key): void
    {
        if (\extension_loaded('sodium')) {
            sodium_memzero($key);
        }
    }

    /**
     * Derives the secretbox key from the salt.
     */
    private function key(): string
    {
        return hash_hkdf('sha256', $this->salt, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::KEY_CONTEXT);
    }
}
