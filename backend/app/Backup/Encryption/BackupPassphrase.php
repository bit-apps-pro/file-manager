<?php

namespace BitApps\FM\Backup\Encryption;

use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

/**
 * The site's backup passphrase, sealed with SecretBox in one non-autoloaded option and kept exactly as typed.
 */
final class BackupPassphrase
{
    public const OPTION = 'bitapps_fm_backup_passphrase';

    public const STATUS_NONE = 'none';

    public const STATUS_SET = 'set';

    public const STATUS_UNREADABLE = 'unreadable';

    public const MIN_LENGTH = 12;

    public const MAX_LENGTH = 1024;

    private const TOO_LONG = 'The passphrase must have at most 1024 characters.';

    private SecretBox $box;

    /**
     * Uses the given box to seal and open the passphrase.
     */
    public function __construct(SecretBox $box)
    {
        $this->box = $box;
    }

    /**
     * Returns the store sealed with this site's key.
     */
    public static function forSite(): self
    {
        return new self(SecretBox::forSite());
    }

    /**
     * Saves the passphrase sealed, or throws InvalidArgumentException when it is too short or too long.
     */
    public function set(string $passphrase): void
    {
        self::assertValid($passphrase);
        update_option(self::OPTION, $this->box->sealString($passphrase), false);
    }

    /**
     * Throws InvalidArgumentException unless the passphrase has 12 to 1024 characters.
     */
    public static function assertValid(string $passphrase): void
    {
        $length = mb_strlen($passphrase, 'UTF-8');
        if ($length < self::MIN_LENGTH) {
            throw new InvalidArgumentException(BackupEncryption::TOO_SHORT);
        }

        if ($length > self::MAX_LENGTH) {
            throw new InvalidArgumentException(self::TOO_LONG);
        }
    }

    /**
     * Deletes the saved passphrase.
     */
    public function remove(): void
    {
        delete_option(self::OPTION);
    }

    /**
     * Returns the saved passphrase, null when none is saved, or throws SecretUnreadable when it cannot be opened.
     */
    public function read(): ?string
    {
        $sealed = get_option(self::OPTION, '');
        if (!\is_string($sealed) || $sealed === '') {
            return null;
        }

        return $this->box->openString($sealed);
    }

    /**
     * Tells whether a passphrase is saved and readable, without returning it.
     */
    public function status(): string
    {
        try {
            return $this->read() === null ? self::STATUS_NONE : self::STATUS_SET;
        } catch (SecretUnreadable $e) {
            return self::STATUS_UNREADABLE;
        }
    }
}
