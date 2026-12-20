<?php

namespace BitApps\FM\Backup\Job;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Another backup or restore job holds the site; the message is safe to show.
 */
final class BackupBusy extends RuntimeException
{
    public const BACKUP_RUNNING = 'A backup is already running.';

    public const RESTORE_ACTIVE = 'A restore is in progress. Wait until it ends, or keep or undo it first.';

    public const BACKUP_BEFORE_RESTORE = 'A backup is running. Wait until it ends.';

    /**
     * Uses one of the fixed messages.
     */
    public function __construct(string $message = self::BACKUP_RUNNING)
    {
        parent::__construct($message);
    }
}
