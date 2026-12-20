<?php

namespace BitApps\FM\Drive\Secret;

\defined('ABSPATH') || exit();

use RuntimeException;

/**
 * Sealed drive secrets cannot be opened, most often because the site salts changed; the message never holds secret data.
 */
final class SecretUnreadable extends RuntimeException
{
    /**
     * Creates the exception with a fixed, safe message.
     */
    public function __construct()
    {
        parent::__construct('The saved drive secrets cannot be read. Please connect the drive again.');
    }
}
