<?php

namespace BitApps\FM\Drive\Service;

use BitApps\FM\Drive\Http\HttpTransport;

\defined('ABSPATH') || exit();

/**
 * What a service needs to build a drive's storage: its clean settings, its plain secrets and the HTTP transport.
 */
final class DriveContext
{
    private array $settings;

    private array $secrets;

    private HttpTransport $transport;

    /**
     * Keeps the settings, the secrets and the transport.
     */
    public function __construct(array $settings, array $secrets, HttpTransport $transport)
    {
        $this->settings  = $settings;
        $this->secrets   = $secrets;
        $this->transport = $transport;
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
