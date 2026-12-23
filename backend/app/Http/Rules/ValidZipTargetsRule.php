<?php

namespace BitApps\FM\Http\Rules;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Vendor\BitApps\WPValidator\Rule;

/**
 * Accepts a non-empty list of elFinder hashes (volume ID plus URL-safe base64), with a cap on count and length.
 */
class ValidZipTargetsRule extends Rule
{
    public const MAX_TARGETS = 1000;

    public const MAX_HASH_LENGTH = 1024;

    private const HASH_PATTERN = '/\A[A-Za-z0-9_.\-]+\z/';

    /**
     * Tells whether the value is a list of 1 to MAX_TARGETS well-formed hashes.
     *
     * @param mixed $value
     */
    public function validate($value)
    {
        if (!\is_array($value) || $value === [] || \count($value) > self::MAX_TARGETS || $value !== array_values($value)) {
            return false;
        }

        foreach ($value as $hash) {
            if (!self::isHash($hash)) {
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
        return wp_sprintf(
            // translators: %d: the most files and folders one zip download may select
            __('Please select between 1 and %d files or folders to download.', 'file-manager'),
            self::MAX_TARGETS
        );
    }

    /**
     * Tells whether one value has the elFinder hash form.
     *
     * @param mixed $hash
     */
    private static function isHash($hash): bool
    {
        return \is_string($hash) && \strlen($hash) <= self::MAX_HASH_LENGTH && preg_match(self::HASH_PATTERN, $hash) === 1;
    }
}
