<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

/**
 * Sends HTTP requests to storage services.
 */
interface HttpTransport
{
    /**
     * Sends the request and returns the answer, or throws StorageException on a network error.
     */
    public function send(HttpRequest $request): HttpResponse;
}
