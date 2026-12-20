<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

/**
 * Sends storage requests through the WordPress HTTP API, after the endpoint guard allows the URL.
 */
final class WpHttpTransport implements HttpTransport
{
    private const DEFAULT_TIMEOUT = 20;

    private const QUERY_STRING = '#\?\S*#';

    private EndpointGuard $guard;

    private int $timeout;

    /**
     * Uses the guard for every URL and the given default timeout in seconds.
     */
    public function __construct(EndpointGuard $guard, int $timeout = self::DEFAULT_TIMEOUT)
    {
        $this->guard   = $guard;
        $this->timeout = $timeout;
    }

    /**
     * Sends the request without following redirects, so a redirect can never bypass the guard.
     */
    public function send(HttpRequest $request): HttpResponse
    {
        $this->guard->check($request->url());

        $response = wp_remote_request($request->url(), [
            'method'             => $request->method(),
            'headers'            => $request->headers(),
            'body'               => $request->body(),
            'timeout'            => $request->timeout() > 0 ? $request->timeout() : $this->timeout,
            'redirection'        => 0,
            'stream'             => $request->saveTo() !== null,
            'filename'           => $request->saveTo(),
            'reject_unsafe_urls' => false,
        ]);

        if (is_wp_error($response)) {
            throw new StorageException('Could not reach the storage service: ' . self::withoutQueries($response->get_error_message()));
        }

        return new HttpResponse(
            (int) wp_remote_retrieve_response_code($response),
            self::headers(wp_remote_retrieve_headers($response)),
            (string) wp_remote_retrieve_body($response)
        );
    }

    /**
     * Turns the WordPress header dictionary into a plain array.
     *
     * @param mixed $headers
     */
    private static function headers($headers): array
    {
        return \is_object($headers) && method_exists($headers, 'getAll') ? $headers->getAll() : (array) $headers;
    }

    /**
     * Removes query strings, which may hold signatures, from a message.
     */
    private static function withoutQueries(string $message): string
    {
        return (string) preg_replace(self::QUERY_STRING, '', $message);
    }
}
