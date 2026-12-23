<?php

namespace BitApps\FM\Http\Services\ZipJob;

\defined('ABSPATH') || exit();

/**
 * Sends a download straight to the client: no output buffers, no compression, no time limit.
 */
final class PhpDownloadOutput implements DownloadOutput
{
    /**
     * Ends every output buffer, then sends the status code and headers.
     *
     * @param array<string, string> $headers
     */
    public function begin(int $status, array $headers): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Compressed output would no longer match Content-Length and Content-Range.
        if (\function_exists('ini_set')) {
            ini_set('zlib.output_compression', '0');
        }

        if (\function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    /**
     * Sends one part of the body and pushes it to the client.
     */
    public function write(string $bytes): void
    {
        echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary zip data, not HTML.
        flush();
    }
}
