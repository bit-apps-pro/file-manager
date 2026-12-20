<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

use RuntimeException;

/**
 * A storage service or network error; the message is safe to show and holds no secrets or signed URLs.
 */
class StorageException extends RuntimeException
{
    private int $status;

    /**
     * Keeps a safe message and the HTTP status (0 when there was no answer).
     */
    public function __construct(string $safeMessage, int $status = 0)
    {
        parent::__construct($safeMessage);
        $this->status = $status;
    }

    /**
     * Returns the HTTP status of the failed answer, or 0.
     */
    public function status(): int
    {
        return $this->status;
    }
}
