<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use RuntimeException;

/**
 * No drive has the given id.
 */
final class DriveNotFound extends RuntimeException
{
    /**
     * Creates the exception with a fixed, safe message.
     */
    public function __construct()
    {
        parent::__construct('The drive was not found.');
    }
}
