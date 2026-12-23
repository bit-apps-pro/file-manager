<?php

namespace BitApps\FM\Http\Rules;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Providers\FileManager\Zip\ZipSizeLimit;
use BitApps\FM\Vendor\BitApps\WPValidator\Rule;

/**
 * Accepts the "Max zip download size" setting: a whole number of megabytes from 0 (no limit) to ZipSizeLimit::MAX_MB.
 */
class ValidZipSizeLimitRule extends Rule
{
    /**
     * Tells if the value is an allowed number of megabytes.
     *
     * @param mixed $value
     */
    public function validate($value): bool
    {
        return ZipSizeLimit::isValidMb($value);
    }

    /**
     * Returns the translated error message with the allowed range.
     */
    public function message()
    {
        return \sprintf(
            // translators: %s: largest allowed number of megabytes
            __('Max zip download size must be a whole number of MB from 0 to %s.', 'file-manager'),
            ZipSizeLimit::MAX_MB
        );
    }
}
