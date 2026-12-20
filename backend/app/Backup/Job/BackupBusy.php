<?php

namespace BitApps\FM\Backup\Job;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * A backup is already running; the message is safe to show.
 */
final class BackupBusy extends RuntimeException
{
    /**
     * Uses the fixed message.
     */
    public function __construct()
    {
        parent::__construct('A backup is already running.');
    }
}
