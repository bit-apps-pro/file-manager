<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Why a zip job request cannot be served; reason() tells the route which answer to give.
 */
final class ZipJobException extends RuntimeException
{
    /**
     * The job ID does not have the job ID form; nothing was looked up.
     */
    public const INVALID_ID = 'invalid_id';

    /**
     * No such job for the current user (also used for another user's job, so its existence is not leaked).
     */
    public const NOT_FOUND = 'not_found';

    /**
     * Another request is working on this job; the job is kept, try again shortly.
     */
    public const BUSY = 'busy';

    /**
     * The site already runs the most zip jobs it allows; try again later.
     */
    public const SITE_BUSY = 'site_busy';

    /**
     * The disk has too little free space for the zip.
     */
    public const NO_SPACE = 'no_space';

    /**
     * The job is not finished, so there is no zip to download yet.
     */
    public const NOT_FINISHED = 'not_finished';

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
