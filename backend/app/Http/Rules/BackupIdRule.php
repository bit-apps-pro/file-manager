<?php

namespace BitApps\FM\Http\Rules;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Vendor\BitApps\WPValidator\Rule;

/**
 * Accepts only a value in the exact backup ID form.
 */
class BackupIdRule extends Rule
{
    /**
     * Tells whether the value is exactly a backup ID.
     *
     * @param mixed $value
     */
    public function validate($value): bool
    {
        return \is_string($value) && BackupId::isValid($value);
    }

    /**
     * Returns the error message.
     */
    public function message()
    {
        return 'The :attribute field is not a valid backup.';
    }
}
