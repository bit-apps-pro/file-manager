<?php

namespace BitApps\FM\Drive\Cloud;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\ConnectionLost;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\OAuth\TokenSource;

/**
 * Sends a cloud service's API requests: adds the token, refreshes once on 401, waits once on a busy answer, starts a cut-off
 * download again once, and follows redirects itself so every hop passes the transport's guard and a hop to another host never carries the token.
 */
final class CloudApi
{
    private const MAX_REDIRECTS = 3;

    private const MAX_RETRY_AFTER_SECONDS = 10;

    private const TRANSFER_TIMEOUT_SECONDS = 300;

    private const TRANSFER_BODY_BYTES = 1048576;

    private const REDIRECTS = [301, 302, 303, 307, 308];

    private const KEEP_METHOD_REDIRECTS = [307, 308];

    private const BUSY = [429, 503];

    private const BUSY_MESSAGE = 'The cloud service is busy. Try again in a moment.';

    private HttpTransport $http;

    private TokenSource $tokens;

    private string $authScheme;

    /**
     * @var callable(int): void
     */
    private $sleep;

    /**
     * Uses the transport, the drive's token source, the service's auth scheme and a sleep function (seconds).
     */
    public function __construct(HttpTransport $http, TokenSource $tokens, string $authScheme = 'Bearer', ?callable $sleep = null)
    {
        $this->http       = $http;
        $this->tokens     = $tokens;
        $this->authScheme = $authScheme;
        $this->sleep      = $sleep ?? 'sleep';
    }

    /**
     * Sends the request, with the drive's token unless $auth is false (such as pre-signed upload URLs).
     */
    public function send(HttpRequest $request, bool $auth = true): HttpResponse
    {
        $request  = self::isTransfer($request) ? $request->withTimeout(self::TRANSFER_TIMEOUT_SECONDS) : $request;
        $response = $this->sendWhole($request, $auth);
        if ($auth && $response->status() === 401) {
            $this->tokens->forceRefresh();
            $response = $this->sendWhole($request, $auth);
        }

        if (!self::isBusy($response)) {
            return $response;
        }

        ($this->sleep)(self::retryAfter($response));
        $response = $this->sendWhole($request, $auth);
        if (self::isBusy($response)) {
            throw new StorageException(self::BUSY_MESSAGE);
        }

        return $response;
    }

    /**
     * Sends the request; a file download whose connection was lost starts again once, from the first address because a redirect's link may be used up.
     */
    private function sendWhole(HttpRequest $request, bool $auth): HttpResponse
    {
        try {
            return $this->sendFollowing($request, $auth);
        } catch (ConnectionLost $lost) {
            if (!self::isDownload($request)) {
                throw $lost;
            }

            return $this->sendFollowing($request, $auth);
        }
    }

    /**
     * Sends the request and follows up to three redirects.
     */
    private function sendFollowing(HttpRequest $request, bool $auth): HttpResponse
    {
        $current = $auth ? $request->withHeader('Authorization', $this->authScheme . ' ' . $this->tokens->accessToken()) : $request;
        for ($hop = 0; ; ++$hop) {
            $response = $this->http->send($current);
            if (!self::isRedirect($response)) {
                return $response;
            }

            if ($hop === self::MAX_REDIRECTS) {
                throw new StorageException('The cloud service sent too many redirects.');
            }

            $current = self::redirected($current, $response);
        }
    }

    /**
     * Returns the request for a redirect's target; the token stays only when the scheme, host and port stay the same.
     */
    private static function redirected(HttpRequest $request, HttpResponse $response): HttpRequest
    {
        $url      = self::absolute((string) $response->header('Location'), $request->url());
        $method   = \in_array($response->status(), self::KEEP_METHOD_REDIRECTS, true) || $request->method() === 'HEAD' ? $request->method() : 'GET';
        $headers  = self::origin($url)                                                                      === self::origin($request->url()) ? $request->headers() : self::withoutAuthorization($request->headers());
        $body     = $method                                                                                 === $request->method() ? $request->body() : '';

        return new HttpRequest($method, $url, $headers, $body, $request->saveTo(), $request->timeout());
    }

    /**
     * Returns a redirect target as an absolute URL.
     */
    private static function absolute(string $location, string $base): string
    {
        if (wp_parse_url($location, PHP_URL_SCHEME) !== null) {
            return $location;
        }

        if (str_starts_with($location, '//')) {
            return wp_parse_url($base, PHP_URL_SCHEME) . ':' . $location;
        }

        if (str_starts_with($location, '/')) {
            return self::origin($base) . $location;
        }

        $path = (string) wp_parse_url($base, PHP_URL_PATH);

        return self::origin($base) . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    /**
     * Returns scheme://host[:port] of a URL, lower-cased.
     */
    private static function origin(string $url): string
    {
        $parts = wp_parse_url($url);
        $port  = isset($parts['port']) ? ':' . $parts['port'] : '';

        return strtolower(($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '') . $port);
    }

    /**
     * Returns the headers without Authorization, in any case.
     */
    private static function withoutAuthorization(array $headers): array
    {
        return array_filter($headers, static fn (string $name): bool => strcasecmp($name, 'Authorization') !== 0, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Tells whether the answer sends the request elsewhere; a 3xx without Location (Google's 308 for a received chunk) does not.
     */
    private static function isRedirect(HttpResponse $response): bool
    {
        return \in_array($response->status(), self::REDIRECTS, true) && $response->header('Location') !== null;
    }

    /**
     * Tells whether the request moves file content, which may take minutes on a slow line.
     */
    private static function isTransfer(HttpRequest $request): bool
    {
        return $request->saveTo() !== null || \strlen($request->body()) >= self::TRANSFER_BODY_BYTES;
    }

    /**
     * Tells whether the request only reads a file into a local file, so sending it again is safe.
     */
    private static function isDownload(HttpRequest $request): bool
    {
        return $request->method() === 'GET' && $request->saveTo() !== null;
    }

    /**
     * Tells whether the service asked to slow down.
     */
    private static function isBusy(HttpResponse $response): bool
    {
        return \in_array($response->status(), self::BUSY, true);
    }

    /**
     * Returns the seconds to wait from Retry-After; throws when the header is missing or asks for too long.
     */
    private static function retryAfter(HttpResponse $response): int
    {
        $value = trim((string) $response->header('Retry-After'));
        if (!ctype_digit($value) || (int) $value > self::MAX_RETRY_AFTER_SECONDS) {
            throw new StorageException(self::BUSY_MESSAGE);
        }

        return (int) $value;
    }
}
