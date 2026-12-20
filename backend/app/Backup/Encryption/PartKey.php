<?php

namespace BitApps\FM\Backup\Encryption;

use BitApps\FM\Drive\Secret\SecretBox;

\defined('ABSPATH') || exit();

/**
 * The key of one encrypted backup with the box that seals stream state; it makes encryptors and decryptors so callers never handle the raw key.
 */
final class PartKey
{
    private string $key;

    private SecretBox $box;

    /**
     * Keeps the key and the box.
     */
    public function __construct(string $key, SecretBox $box)
    {
        $this->key = $key;
        $this->box = $box;
    }

    /**
     * Derives the key of a backup from the passphrase and the backup's key settings.
     */
    public static function forPassphrase(string $passphrase, KeyParams $params, SecretBox $box): self
    {
        return new self(BackupKey::derive($passphrase, $params), $box);
    }

    /**
     * Starts encrypting a finished plain part into the encrypted file.
     */
    public function encryptor(string $plainFile, string $encryptedFile): PartEncryptor
    {
        return PartEncryptor::start($plainFile, $encryptedFile, $this->key, $this->box);
    }

    /**
     * Continues an encryption from its state.
     */
    public function resumeEncryptor(array $state): PartEncryptor
    {
        return PartEncryptor::fromState($state, $this->key, $this->box);
    }

    /**
     * Starts decrypting a part from its first byte.
     */
    public function decryptor(): PartDecryptor
    {
        return PartDecryptor::start($this->key, $this->box);
    }

    /**
     * Continues a decryption from its state.
     */
    public function resumeDecryptor(array $state): PartDecryptor
    {
        return PartDecryptor::fromState($state, $this->key, $this->box);
    }
}
