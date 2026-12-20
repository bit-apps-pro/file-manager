<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

/**
 * Gives a cloud storage a valid access token for its drive.
 */
interface TokenSource
{
    /**
     * Returns an access token that is valid for at least a short while, refreshing it first when needed.
     */
    public function accessToken(): string;

    /**
     * Refreshes the access token now (after the service refused the current one) and returns the new one.
     */
    public function forceRefresh(): string;
}
