<?php

namespace BitApps\FM\Backup\Encryption;

use BitApps\FM\Backup\BackupSettings;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * The backup settings together with the saved passphrase, as the Backups screen reads and saves them; the passphrase never leaves this class.
 */
final class EncryptionSettings
{
    private BackupSettings $settings;

    private BackupPassphrase $passphrase;

    /**
     * Keeps the settings and the passphrase store.
     */
    public function __construct(BackupSettings $settings, BackupPassphrase $passphrase)
    {
        $this->settings   = $settings;
        $this->passphrase = $passphrase;
    }

    /**
     * Returns the saved settings with the passphrase status and whether this server can encrypt.
     */
    public function view(): array
    {
        return $this->settings->get() + [
            'passphraseStatus'    => $this->passphrase->status(),
            'encryptionAvailable' => BackupEncryption::isAvailable(),
        ];
    }

    /**
     * Saves the settings and the passphrase change (an empty one keeps the saved one; removing it turns encryption off) and returns view().
     *
     * Every check runs before anything is written; throws InvalidArgumentException with a message for the admin.
     */
    public function save(array $input, string $newPassphrase, bool $removePassphrase): array
    {
        $encrypt = !$removePassphrase && filter_var($input['encrypt'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($newPassphrase !== '' && !$removePassphrase) {
            BackupPassphrase::assertValid($newPassphrase);
        }

        if ($encrypt) {
            $this->assertCanEncrypt($newPassphrase !== '');
        }

        $settings = $this->settings->validated(['encrypt' => $encrypt] + $input);
        if ($removePassphrase) {
            $this->passphrase->remove();
        } elseif ($newPassphrase !== '') {
            $this->passphrase->set($newPassphrase);
        }

        $this->settings->save($settings);

        return $this->view();
    }

    /**
     * Throws InvalidArgumentException unless this server can encrypt and a passphrase is (or is about to be) saved.
     */
    private function assertCanEncrypt(bool $hasNewPassphrase): void
    {
        if (!BackupEncryption::isAvailable()) {
            throw new InvalidArgumentException(BackupEncryption::NO_SODIUM);
        }

        if (!$hasNewPassphrase && $this->passphrase->status() !== BackupPassphrase::STATUS_SET) {
            throw new InvalidArgumentException(BackupEncryption::NOT_SET);
        }
    }
}
