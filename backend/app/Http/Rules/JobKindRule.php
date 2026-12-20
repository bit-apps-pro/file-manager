<?php

namespace BitApps\FM\Http\Rules;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\Job\BackgroundJob;
use BitApps\FM\Vendor\BitApps\WPValidator\Rule;

/**
 * Accepts only a known background job kind: backup or restore.
 */
class JobKindRule extends Rule
{
    /**
     * Tells whether the value is a known job kind.
     *
     * @param mixed $value
     */
    public function validate($value): bool
    {
        return \in_array($value, BackgroundJob::KINDS, true);
    }

    /**
     * Returns the error message.
     */
    public function message()
    {
        return 'The :attribute field is not a valid job kind.';
    }
}
