<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\HttpTransport;
use RuntimeException;

/**
 * HTTP transport that records requests and answers with queued responses, for tests.
 */
final class FakeHttpTransport implements HttpTransport
{
    /**
     * @var HttpResponse[]
     */
    private array $queue = [];

    /**
     * @var HttpRequest[]
     */
    private array $sent = [];

    /**
     * Adds a response to answer the next request with.
     */
    public function queue(HttpResponse $response): void
    {
        $this->queue[] = $response;
    }

    /**
     * Records the request and returns the next queued response; a saveTo request gets the body written to its file.
     */
    public function send(HttpRequest $request): HttpResponse
    {
        $this->sent[] = $request;
        if ($this->queue === []) {
            throw new RuntimeException('No queued response for ' . $request->method() . ' ' . $request->url());
        }

        $response = array_shift($this->queue);
        if ($request->saveTo() !== null && $response->isOk()) {
            file_put_contents($request->saveTo(), $response->body());
        }

        return $response;
    }

    /**
     * Returns every request sent so far.
     *
     * @return HttpRequest[]
     */
    public function sent(): array
    {
        return $this->sent;
    }
}
