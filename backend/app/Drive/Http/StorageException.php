<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

use RuntimeException;
use Throwable;

/**
 * A storage service or network error; the message is safe to show and holds no secrets or signed URLs.
 */
class StorageException extends RuntimeException
{
    private int $status;

    /**
     * Keeps a safe message, the HTTP status (0 when there was no answer) and the hidden cause, if any.
     */
    public function __construct(string $safeMessage, int $status = 0, ?Throwable $previous = null)
    {
        parent::__construct($safeMessage, 0, $previous);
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
