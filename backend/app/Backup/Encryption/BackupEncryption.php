<?php

namespace BitApps\FM\Backup\Encryption;

\defined('ABSPATH') || exit();

/**
 * Whether this server can encrypt backups, and the fixed texts shown about encryption.
 */
final class BackupEncryption
{
    public const WARNING = 'If you lose the passphrase, the backup cannot be restored.';

    public const NO_SODIUM = 'Encryption needs the PHP sodium extension, which this server does not have.';

    public const UNREADABLE = 'The saved passphrase cannot be read. Set it again.';

    public const TOO_SHORT = 'The passphrase must have at least 12 characters.';

    public const NOT_SET = 'Set a passphrase to turn on encryption.';

    public const WRONG = 'The passphrase is wrong.';

    public const NEEDED = 'This backup is encrypted. Enter its passphrase.';

    public const AI_NEEDS_SCREEN = 'This backup needs its passphrase. Start the restore from the Backups screen.';

    /**
     * Tells whether the native sodium extension is loaded; the pure-PHP fallback is far too slow for backup parts.
     */
    public static function isAvailable(): bool
    {
        return \extension_loaded('sodium');
    }
}
