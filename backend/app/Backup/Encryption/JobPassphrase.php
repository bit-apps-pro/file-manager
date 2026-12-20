<?php

namespace BitApps\FM\Backup\Encryption;

use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Providers\FileManager\Zip\FileOps;

\defined('ABSPATH') || exit();

/**
 * The sealed copy of the passphrase one backup or restore job uses, kept in its work folder so a later passphrase change never mixes keys.
 */
final class JobPassphrase
{
    public const FILE = 'passphrase.sealed';

    /**
     * Seals the passphrase into the job's work folder.
     */
    public static function seal(string $workDir, string $passphrase, SecretBox $box): void
    {
        FileOps::putPrivateFile($workDir . '/' . self::FILE, $box->sealString($passphrase));
    }

    /**
     * Returns the job's passphrase, or throws SecretUnreadable when the copy is missing or cannot be opened.
     */
    public static function open(string $workDir, SecretBox $box): string
    {
        $sealed = is_file($workDir . '/' . self::FILE) ? file_get_contents($workDir . '/' . self::FILE) : false;
        if (!\is_string($sealed)) {
            throw new SecretUnreadable();
        }

        return $box->openString($sealed);
    }
}
