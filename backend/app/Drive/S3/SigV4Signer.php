<?php

namespace BitApps\FM\Drive\S3;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\HttpRequest;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Signs requests with AWS Signature Version 4 (header form), as S3-compatible services expect.
 */
final class SigV4Signer
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    private const TERMINATOR = 'aws4_request';

    private const HASH = 'sha256';

    private const PAYLOAD_HEADER = 'x-amz-content-sha256';

    private string $accessKey;

    private string $secretKey;

    private string $region;

    private string $service;

    /**
     * Keeps the credentials and the signing scope.
     */
    public function __construct(string $accessKey, string $secretKey, string $region, string $service = 's3')
    {
        $this->accessKey = $accessKey;
        $this->secretKey = $secretKey;
        $this->region    = $region;
        $this->service   = $service;
    }

    /**
     * Returns a copy of the request with x-amz-date and authorization headers; host and every request header are signed.
     */
    public function sign(HttpRequest $request, DateTimeImmutable $now): HttpRequest
    {
        $time    = $now->setTimezone(new DateTimeZone('UTC'));
        $stamp   = $time->format('Ymd\THis\Z');
        $day     = $time->format('Ymd');
        $request = $request->withHeader('x-amz-date', $stamp);
        $headers = self::canonicalHeaders($request);
        $signed  = implode(';', array_keys($headers));
        $scope   = $day . '/' . $this->region . '/' . $this->service . '/' . self::TERMINATOR;

        $canonicalRequest = implode("\n", [
            $request->method(),
            self::canonicalUri((string) parse_url($request->url(), PHP_URL_PATH)),
            self::canonicalQuery((string) parse_url($request->url(), PHP_URL_QUERY)),
            self::headerLines($headers),
            $signed,
            $request->headers()[self::PAYLOAD_HEADER] ?? hash(self::HASH, $request->body()),
        ]);
        $stringToSign = implode("\n", [self::ALGORITHM, $stamp, $scope, hash(self::HASH, $canonicalRequest)]);
        $signature    = hash_hmac(self::HASH, $stringToSign, $this->signingKey($day));

        return $request->withHeader(
            'authorization',
            self::ALGORITHM . ' Credential=' . $this->accessKey . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . $signature
        );
    }

    /**
     * Returns the canonical URI: each path segment decoded once and encoded again with RFC 3986 rules (S3 never double-encodes).
     */
    public static function canonicalUri(string $path): string
    {
        $segments = array_map(static fn (string $segment): string => rawurlencode(rawurldecode($segment)), explode('/', ltrim($path, '/')));

        return '/' . implode('/', $segments);
    }

    /**
     * Returns the canonical query string: pairs encoded and sorted by key, then by value.
     */
    private static function canonicalQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $pairs = [];
        foreach (explode('&', $query) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $pairs[]       = [rawurlencode(rawurldecode($key)), rawurlencode(rawurldecode($value))];
        }

        sort($pairs);

        return implode('&', array_map(static fn (array $pair): string => $pair[0] . '=' . $pair[1], $pairs));
    }

    /**
     * Returns the headers to sign, host included, sorted by name with clean values.
     *
     * @return array<string, string>
     */
    private static function canonicalHeaders(HttpRequest $request): array
    {
        $headers = ['host' => self::host($request->url())];
        foreach ($request->headers() as $name => $value) {
            $headers[$name] = trim((string) preg_replace('/\s+/', ' ', $value));
        }

        ksort($headers, SORT_STRING);

        return $headers;
    }

    /**
     * Returns the canonical header block: one "name:value" line each, plus the closing newline.
     */
    private static function headerLines(array $headers): string
    {
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name . ':' . $value . "\n";
        }

        return $lines;
    }

    /**
     * Returns the host header value for the URL, with the port when it is set.
     */
    private static function host(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return $port ? $host . ':' . $port : $host;
    }

    /**
     * Derives the signing key for the day through the HMAC chain secret, date, region, service, terminator.
     */
    private function signingKey(string $day): string
    {
        $key = 'AWS4' . $this->secretKey;
        foreach ([$day, $this->region, $this->service, self::TERMINATOR] as $part) {
            $key = hash_hmac(self::HASH, $part, $key, true);
        }

        return $key;
    }
}
