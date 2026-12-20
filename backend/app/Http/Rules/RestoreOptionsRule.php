<?php

namespace BitApps\FM\Http\Rules;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\Restore\RestoreOptions;
use BitApps\FM\Vendor\BitApps\WPValidator\Rule;

/**
 * Accepts only restore choices with known names and yes/no values.
 */
class RestoreOptionsRule extends Rule
{
    /**
     * Tells whether the value is a map of known restore choices to yes/no values.
     *
     * @param mixed $value
     */
    public function validate($value): bool
    {
        if (!\is_array($value) || array_diff(array_keys($value), RestoreOptions::NAMES) !== []) {
            return false;
        }

        $yesNo = new BooleanRule();
        foreach ($value as $choice) {
            if (!$yesNo->validate($choice)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the error message.
     */
    public function message()
    {
        return 'The :attribute field has an unknown restore choice or a value that is not yes or no.';
    }
}
