<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\StorageException;

/**
 * Sends requests with curl, for live tests that run without WordPress; like WordPress, a saveTo file gets the body of any answer.
 */
final class CurlHttpTransport implements HttpTransport
{
    private const DEFAULT_TIMEOUT = 120;

    /**
     * Sends the request without following redirects.
     */
    public function send(HttpRequest $request): HttpResponse
    {
        $headers = [];
        $handle  = curl_init($request->url());
        $file    = $request->saveTo() !== null ? fopen($request->saveTo(), 'wb') : null;

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST  => $request->method(),
            CURLOPT_NOBODY         => $request->method() === 'HEAD',
            CURLOPT_HTTPHEADER     => array_map(static fn (string $name, string $value): string => $name . ': ' . $value, array_keys($request->headers()), $request->headers()),
            CURLOPT_POSTFIELDS     => $request->body(),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => $request->timeout() > 0 ? $request->timeout() : self::DEFAULT_TIMEOUT,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (\count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return \strlen($line);
            },
        ]);
        curl_setopt($handle, $file !== null ? CURLOPT_FILE : CURLOPT_RETURNTRANSFER, $file ?? true);

        $body   = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($handle);
        if ($file !== null) {
            fclose($file);
        }

        if ($body === false) {
            throw new StorageException('Could not reach the storage service: ' . $error);
        }

        return new HttpResponse($status, $headers, \is_string($body) ? $body : '');
    }
}
