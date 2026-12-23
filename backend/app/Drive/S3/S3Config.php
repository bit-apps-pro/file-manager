<?php

namespace BitApps\FM\Drive\S3;

\defined('ABSPATH') || exit();

use InvalidArgumentException;

/**
 * Where an S3-compatible drive lives: endpoint, region, bucket, URL style and an optional folder prefix.
 */
final class S3Config
{
    private const REGION_PATTERN = '/^(auto|[a-z0-9-]{1,32})$/';

    private const BUCKET_PATTERN = '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/';

    private string $endpoint;

    private string $region;

    private string $bucket;

    private bool $pathStyle;

    private string $prefix;

    private bool $allowInsecure;

    /**
     * Keeps the values; use fromSettings() for values that come from a user.
     */
    public function __construct(string $endpoint, string $region, string $bucket, bool $pathStyle, string $prefix = '', bool $allowInsecure = false)
    {
        $this->endpoint      = rtrim($endpoint, '/');
        $this->region        = $region;
        $this->bucket        = $bucket;
        $this->pathStyle     = $pathStyle;
        $this->prefix        = $prefix;
        $this->allowInsecure = $allowInsecure;
    }

    /**
     * Builds a config from drive settings, or throws InvalidArgumentException with a message for the user.
     */
    public static function fromSettings(array $settings): self
    {
        return new self(
            self::validEndpoint((string) ($settings['endpoint'] ?? '')),
            self::matching((string) ($settings['region'] ?? ''), self::REGION_PATTERN, 'The region is not valid.'),
            self::matching((string) ($settings['bucket'] ?? ''), self::BUCKET_PATTERN, 'The bucket name is not valid.'),
            !empty($settings['pathStyle']),
            self::validPrefix((string) ($settings['prefix'] ?? '')),
            !empty($settings['allowInsecure'])
        );
    }

    /**
     * Returns the config as drive settings, in the clean form that fromSettings() accepts.
     */
    public function toSettings(): array
    {
        return [
            'endpoint'      => $this->endpoint,
            'region'        => $this->region,
            'bucket'        => $this->bucket,
            'pathStyle'     => $this->pathStyle,
            'prefix'        => $this->prefix,
            'allowInsecure' => $this->allowInsecure,
        ];
    }

    /**
     * Returns the endpoint as scheme://host[:port].
     */
    public function endpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * Returns the signing region.
     */
    public function region(): string
    {
        return $this->region;
    }

    /**
     * Returns the bucket name.
     */
    public function bucket(): string
    {
        return $this->bucket;
    }

    /**
     * Tells whether the bucket goes in the path instead of the host name.
     */
    public function pathStyle(): bool
    {
        return $this->pathStyle;
    }

    /**
     * Returns the folder prefix inside the bucket: '' or 'a/b/'.
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Tells whether plain http is allowed for this endpoint.
     */
    public function allowInsecure(): bool
    {
        return $this->allowInsecure;
    }

    /**
     * Returns the URL of an object key (each segment encoded once), with an optional query.
     */
    public function objectUrl(string $key, array $query = []): string
    {
        $path = self::encodeKey($key);
        $url  = $this->pathStyle
            ? $this->endpoint . '/' . $this->bucket . ($key === '' ? '' : '/' . $path)
            : $this->virtualHostBase() . '/' . $path;

        return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Encodes each segment of a key for a URL or a copy source header.
     */
    public static function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    /**
     * Tells whether a slash-separated path has a '.' or '..' segment.
     */
    public static function hasDotSegment(string $path): bool
    {
        return array_intersect(explode('/', $path), ['.', '..']) !== [];
    }

    /**
     * Returns the endpoint with the bucket as the first host label.
     */
    private function virtualHostBase(): string
    {
        $parts = (array) wp_parse_url($this->endpoint);
        $port  = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $this->bucket . '.' . $parts['host'] . $port;
    }

    /**
     * Returns scheme://host[:port] of an http(s) URL, or throws.
     */
    private static function validEndpoint(string $endpoint): string
    {
        $parts  = wp_parse_url(trim($endpoint));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!\is_array($parts) || !\in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new InvalidArgumentException('The endpoint must be a full address, like https://s3.example.com.');
        }

        return $scheme . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Returns the value when it matches the pattern, or throws with the message.
     */
    private static function matching(string $value, string $pattern, string $message): string
    {
        if (!preg_match($pattern, $value)) {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /**
     * Returns the prefix without a leading slash and with one trailing slash, or throws on a '.' or '..' segment.
     */
    private static function validPrefix(string $prefix): string
    {
        if (self::hasDotSegment($prefix)) {
            throw new InvalidArgumentException('The folder prefix is not valid.');
        }

        $segments = array_values(array_filter(explode('/', $prefix), static fn (string $s): bool => $s !== ''));

        return $segments === [] ? '' : implode('/', $segments) . '/';
    }
}
