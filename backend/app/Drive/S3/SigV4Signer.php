<?php

namespace BitApps\FM\Drive\S3;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\HttpRequest;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Signs requests with AWS Signature Version 4 (header form or presigned URL), as S3-compatible services expect.
 */
final class SigV4Signer
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    private const TERMINATOR = 'aws4_request';

    private const HASH = 'sha256';

    private const PAYLOAD_HEADER = 'x-amz-content-sha256';

    private const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';

    private const STAMP_FORMAT = 'Ymd\THis\Z';

    private const DAY_FORMAT = 'Ymd';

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
        $time    = self::utc($now);
        $request = $request->withHeader('x-amz-date', $time->format(self::STAMP_FORMAT));
        $headers = self::canonicalHeaders($request);
        $payload = $request->headers()[self::PAYLOAD_HEADER] ?? hash(self::HASH, $request->body());

        return $request->withHeader(
            'authorization',
            self::ALGORITHM . ' Credential=' . $this->accessKey . '/' . $this->scope($time) . ', SignedHeaders=' . implode(';', array_keys($headers))
            . ', Signature=' . $this->signature($request->method(), $request->url(), $headers, $payload, $time)
        );
    }

    /**
     * Returns the URL with query-string authentication (only host signed, unsigned payload), valid for $expires seconds.
     */
    public function presign(string $method, string $url, DateTimeImmutable $now, int $expires): string
    {
        $time   = self::utc($now);
        $params = [
            'X-Amz-Algorithm'     => self::ALGORITHM,
            'X-Amz-Credential'    => $this->accessKey . '/' . $this->scope($time),
            'X-Amz-Date'          => $time->format(self::STAMP_FORMAT),
            'X-Amz-Expires'       => (string) $expires,
            'X-Amz-SignedHeaders' => 'host',
        ];
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return $url . '&X-Amz-Signature=' . $this->signature($method, $url, ['host' => self::host($url)], self::UNSIGNED_PAYLOAD, $time);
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
     * Returns the hex signature of a request over its canonical form.
     *
     * @param array<string, string> $headers the canonical headers to sign
     */
    private function signature(string $method, string $url, array $headers, string $payloadHash, DateTimeImmutable $time): string
    {
        $canonicalRequest = implode("\n", [
            $method,
            self::canonicalUri((string) wp_parse_url($url, PHP_URL_PATH)),
            self::canonicalQuery((string) wp_parse_url($url, PHP_URL_QUERY)),
            self::headerLines($headers),
            implode(';', array_keys($headers)),
            $payloadHash,
        ]);
        $stringToSign = implode("\n", [self::ALGORITHM, $time->format(self::STAMP_FORMAT), $this->scope($time), hash(self::HASH, $canonicalRequest)]);

        return hash_hmac(self::HASH, $stringToSign, $this->signingKey($time->format(self::DAY_FORMAT)));
    }

    /**
     * Returns the credential scope of the day: date/region/service/aws4_request.
     */
    private function scope(DateTimeImmutable $time): string
    {
        return $time->format(self::DAY_FORMAT) . '/' . $this->region . '/' . $this->service . '/' . self::TERMINATOR;
    }

    /**
     * Returns the time in UTC.
     */
    private static function utc(DateTimeImmutable $time): DateTimeImmutable
    {
        return $time->setTimezone(new DateTimeZone('UTC'));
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
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $port = wp_parse_url($url, PHP_URL_PORT);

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
