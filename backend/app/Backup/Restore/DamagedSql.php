<?php

namespace BitApps\FM\Backup\Restore;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * A backup SQL file holds something the exporter never writes; the message is safe to show.
 */
final class DamagedSql extends RuntimeException
{
    /**
     * Returns the error for a short reason.
     */
    public static function because(string $reason): self
    {
        return new self(\sprintf('The backup database file is not valid: %s.', $reason));
    }
}
