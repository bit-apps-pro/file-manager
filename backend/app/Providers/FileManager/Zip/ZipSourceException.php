<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Why the zip source for a download cannot be built; reason() tells the caller which message or fallback to use.
 */
final class ZipSourceException extends RuntimeException
{
    /**
     * The targets live on a volume that zip jobs do not support; fall back to elFinder's zipdl.
     */
    public const NOT_SUPPORTED = 'not_supported';

    /**
     * The user may not download these targets.
     */
    public const NO_PERMISSION = 'no_permission';

    /**
     * The targets belong to more than one volume.
     */
    public const MIXED_VOLUMES = 'mixed_volumes';

    /**
     * No target was sent, or one is unknown, hidden, unreadable, or a link out of the root.
     */
    public const NOT_FOUND = 'not_found';

    /**
     * The selection is bigger than the allowed total size.
     */
    public const TOO_LARGE = 'too_large';

    private string $reason;

    /**
     * Creates the exception for one of the reason constants.
     */
    public function __construct(string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
        $this->reason = $reason;
    }

    /**
     * Returns the reason constant.
     */
    public function reason(): string
    {
        return $this->reason;
    }
}
