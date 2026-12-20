<?php

namespace BitApps\FM\Http\Rules;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\BackupPaths;
use BitApps\FM\Vendor\BitApps\WPValidator\Rule;

/**
 * Accepts only the name of a backup file: the manifest or a part.
 */
class BackupFileRule extends Rule
{
    /**
     * Tells whether the value is exactly a backup file name.
     *
     * @param mixed $value
     */
    public function validate($value): bool
    {
        return \is_string($value) && BackupPaths::isBackupFile($value);
    }

    /**
     * Returns the error message.
     */
    public function message()
    {
        return 'The :attribute field is not a file of a backup.';
    }
}
