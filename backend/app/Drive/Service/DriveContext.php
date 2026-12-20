<?php

namespace BitApps\FM\Drive\Service;

use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\OAuth\TokenSource;

\defined('ABSPATH') || exit();

/**
 * What a service needs to build a drive's storage: its clean settings, its plain secrets, the HTTP transport and, for a
 * saved sign-in drive, its token source.
 */
final class DriveContext
{
    private array $settings;

    private array $secrets;

    private HttpTransport $transport;

    private ?TokenSource $tokens;

    /**
     * Keeps the settings, the secrets, the transport and the token source.
     */
    public function __construct(array $settings, array $secrets, HttpTransport $transport, ?TokenSource $tokens = null)
    {
        $this->settings  = $settings;
        $this->secrets   = $secrets;
        $this->transport = $transport;
        $this->tokens    = $tokens;
    }

    /**
     * Returns the token source of a saved sign-in drive; null for other drives and for form input before a save.
     */
    public function tokens(): ?TokenSource
    {
        return $this->tokens;
    }

    /**
     * Returns the drive's clean settings.
     */
    public function settings(): array
    {
        return $this->settings;
    }

    /**
     * Returns the drive's plain secrets.
     */
    public function secrets(): array
    {
        return $this->secrets;
    }

    /**
     * Returns the HTTP transport for the drive's requests.
     */
    public function transport(): HttpTransport
    {
        return $this->transport;
    }
}
