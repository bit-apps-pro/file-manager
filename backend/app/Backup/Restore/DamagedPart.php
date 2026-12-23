<?php

namespace BitApps\FM\Backup\Restore;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * A backup part cannot be restored safely: it is broken, changed, or not a part this plugin wrote; the message is safe to show.
 */
final class DamagedPart extends RuntimeException
{
    /**
     * Returns the error for one part and a short reason.
     */
    public static function in(string $partFile, string $reason): self
    {
        return new self(\sprintf('The backup part %s is damaged: %s.', basename($partFile), $reason));
    }
}
