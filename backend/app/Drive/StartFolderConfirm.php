<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use RuntimeException;

/**
 * A start folder change that would hide the drive's backups from the list; the admin must confirm it.
 */
final class StartFolderConfirm extends RuntimeException
{
    public const MESSAGE = 'Backups saved under the old folder will not show in the list. They stay in the cloud.';

    /**
     * Sets the warning the Drives screen shows.
     */
    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
