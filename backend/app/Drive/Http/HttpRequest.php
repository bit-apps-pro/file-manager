<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

/**
 * One outgoing HTTP request to a storage service; header names are kept in lower case.
 */
final class HttpRequest
{
    private string $method;

    private string $url;

    /**
     * @var array<string, string>
     */
    private array $headers = [];

    private string $body;

    private ?string $saveTo;

    private int $timeout;

    /**
     * Builds the request; $saveTo streams the answer body into that local file, $timeout 0 uses the transport default.
     */
    public function __construct(string $method, string $url, array $headers = [], string $body = '', ?string $saveTo = null, int $timeout = 0)
    {
        $this->method  = strtoupper($method);
        $this->url     = $url;
        $this->body    = $body;
        $this->saveTo  = $saveTo;
        $this->timeout = $timeout;
        foreach ($headers as $name => $value) {
            $this->headers[strtolower($name)] = (string) $value;
        }
    }

    /**
     * Returns the HTTP method in upper case.
     */
    public function method(): string
    {
        return $this->method;
    }

    /**
     * Returns the full URL.
     */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * Returns the headers, names in lower case.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Returns the body.
     */
    public function body(): string
    {
        return $this->body;
    }

    /**
     * Returns the local file the answer body is streamed into, or null.
     */
    public function saveTo(): ?string
    {
        return $this->saveTo;
    }

    /**
     * Returns the timeout in seconds, or 0 for the transport default.
     */
    public function timeout(): int
    {
        return $this->timeout;
    }

    /**
     * Returns a copy with another timeout in seconds.
     */
    public function withTimeout(int $seconds): self
    {
        $copy          = clone $this;
        $copy->timeout = $seconds;

        return $copy;
    }

    /**
     * Returns a copy with one header set.
     */
    public function withHeader(string $name, string $value): self
    {
        $copy                                  = clone $this;
        $copy->headers[strtolower($name)]      = $value;

        return $copy;
    }
}
