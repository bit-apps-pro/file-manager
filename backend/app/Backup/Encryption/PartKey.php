<?php

namespace BitApps\FM\Backup\Encryption;

use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Providers\FileManager\Zip\FileOps;

\defined('ABSPATH') || exit();

/**
 * The key of one encrypted backup with the box that seals stream state; it makes encryptors and decryptors so callers never handle the raw key.
 */
final class PartKey
{
    public const JOB_FILE = 'part-key.sealed';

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
     * Opens the key a job sealed into its work folder, or throws SecretUnreadable when it is missing or cannot be opened.
     */
    public static function forJob(string $workDir, SecretBox $box): self
    {
        $file   = $workDir . '/' . self::JOB_FILE;
        $sealed = is_file($file) ? file_get_contents($file) : false;
        if (!\is_string($sealed)) {
            throw new SecretUnreadable();
        }

        return new self($box->openString($sealed), $box);
    }

    /**
     * Seals the key into a job's work folder, so the job's later steps and a passphrase change never derive it again.
     */
    public function saveTo(string $workDir): void
    {
        FileOps::putPrivateFile($workDir . '/' . self::JOB_FILE, $this->box->sealString($this->key));
    }

    /**
     * Returns the key check that tells whether this key opens a backup.
     */
    public function check(): string
    {
        return BackupKey::check($this->key);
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
