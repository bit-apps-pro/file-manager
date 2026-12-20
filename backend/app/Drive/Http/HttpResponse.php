<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

/**
 * One answer from a storage service; header names are kept in lower case.
 */
final class HttpResponse
{
    private int $status;

    /**
     * @var array<string, string>
     */
    private array $headers = [];

    private string $body;

    /**
     * Keeps the status, headers and body.
     */
    public function __construct(int $status, array $headers, string $body)
    {
        $this->status = $status;
        $this->body   = $body;
        foreach ($headers as $name => $value) {
            $this->headers[strtolower($name)] = \is_array($value) ? implode(', ', $value) : (string) $value;
        }
    }

    /**
     * Returns the HTTP status code.
     */
    public function status(): int
    {
        return $this->status;
    }

    /**
     * Returns one header by name (any case), or null.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Returns the body.
     */
    public function body(): string
    {
        return $this->body;
    }

    /**
     * Tells whether the status is 2xx.
     */
    public function isOk(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
