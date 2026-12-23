<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

/**
 * The states a drive can be in.
 */
final class DriveStatus
{
    public const CONNECTED = 'connected';

    public const NEEDS_RECONNECT = 'needs_reconnect';

    public const DISABLED = 'disabled';

    public const ERROR = 'error';

    /**
     * Log note for a drive whose connection test failed after a change.
     */
    public const TEST_FAILED_NOTE = 'The drive could not connect.';

    /**
     * Returns every status.
     *
     * @return string[]
     */
    public static function all(): array
    {
        return [self::CONNECTED, self::NEEDS_RECONNECT, self::DISABLED, self::ERROR];
    }
}
