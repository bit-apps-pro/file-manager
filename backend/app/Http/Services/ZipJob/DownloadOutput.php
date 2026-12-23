<?php

namespace BitApps\FM\Http\Services\ZipJob;

\defined('ABSPATH') || exit();

/**
 * Where a file download goes: the HTTP response, or a recorder in tests.
 */
interface DownloadOutput
{
    /**
     * Starts the response with a status code and headers (name => value).
     *
     * @param array<string, string> $headers
     */
    public function begin(int $status, array $headers): void;

    /**
     * Sends one part of the body.
     */
    public function write(string $bytes): void;
}
