<?php

namespace BitApps\FM\Backup\Job;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * A backup cannot start or go on (drive, site or disk); the message is safe to show.
 */
final class BackupRefused extends RuntimeException
{
}
