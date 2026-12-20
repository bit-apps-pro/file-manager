<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

use RuntimeException;
use Throwable;

/**
 * A sign-in callback that could not finish; the reason code goes into the Drives screen URL, the message is safe to show.
 */
final class OAuthError extends RuntimeException
{
    public const BAD_STATE = 'bad_state';

    public const DENIED = 'denied';

    public const EXCHANGE_FAILED = 'exchange_failed';

    private string $reason;

    /**
     * Keeps the reason code and the message for the admin.
     */
    public function __construct(string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->reason = $reason;
    }

    /**
     * Returns the error for an unknown, expired, used or foreign sign-in state.
     */
    public static function badState(): self
    {
        return new self(self::BAD_STATE, 'The sign-in link is old or was already used. Start the sign-in again.');
    }

    /**
     * Returns the reason code (BAD_STATE, DENIED or EXCHANGE_FAILED).
     */
    public function reason(): string
    {
        return $this->reason;
    }
}
