<?php

namespace BitApps\FM\Drive\Cloud\Dropbox;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;

/**
 * Dropbox's two request forms (JSON calls, and file content with its argument in a header) and its errors in plain words.
 */
final class DropboxApi
{
    public const NAME_CLASH = 'An item with this name already exists. Dropbox does not tell upper and lower case apart.';

    private const API = 'https://api.dropboxapi.com/2/';

    private const CONTENT = 'https://content.dropboxapi.com/2/';

    private const REFUSED = 409;

    private const NOT_FOUND = 404;

    private const NOT_FOUND_TAG = 'not_found';

    private const NO_SPACE = 'The Dropbox account has no free space left.';

    private const BAD_NAME = 'Dropbox does not allow this name.';

    /**
     * Dropbox error tag => message.
     */
    private const MESSAGES = [
        'conflict'           => self::NAME_CLASH,
        'insufficient_space' => self::NO_SPACE,
        'insufficient_quota' => self::NO_SPACE,
        'disallowed_name'    => self::BAD_NAME,
        'malformed_path'     => self::BAD_NAME,
        'too_many_files'     => 'Dropbox cannot move or copy this many files at once. Try smaller folders.',
        'missing_scope'      => 'The Dropbox app is missing a permission. Turn on the permissions from the setup steps, then sign in again.',
    ];

    private CloudApi $api;

    /**
     * Uses the shared API client of the drive.
     */
    public function __construct(CloudApi $api)
    {
        $this->api = $api;
    }

    /**
     * Calls a JSON route; a route without an argument gets null.
     */
    public function rpc(string $route, ?array $arg = null, int $timeout = 0): HttpResponse
    {
        $request = new HttpRequest('POST', self::API . $route, ['Content-Type' => 'application/json'], self::asciiJson($arg), null, $timeout);

        return self::explained($this->api->send($request));
    }

    /**
     * Sends file content to a route and returns the answer as it is, since upload errors can mean that the content has arrived.
     */
    public function content(string $route, array $arg, string $bytes): HttpResponse
    {
        $headers = ['Dropbox-API-Arg' => self::asciiJson($arg), 'Content-Type' => 'application/octet-stream'];

        return $this->api->send(new HttpRequest('POST', self::CONTENT . $route, $headers, $bytes));
    }

    /**
     * Downloads file content into a local file; a refused download has no readable reason and counts as not found.
     */
    public function download(string $route, array $arg, array $headers, string $saveTo): HttpResponse
    {
        $response = $this->api->send(new HttpRequest('GET', self::CONTENT . $route, ['Dropbox-API-Arg' => self::asciiJson($arg)] + $headers, '', $saveTo));

        return $response->status() === self::REFUSED ? self::asNotFound($response) : $response;
    }

    /**
     * Returns the answer, with Dropbox's "not found" as a 404, or throws the plain message of a known error.
     */
    public static function explained(HttpResponse $response): HttpResponse
    {
        $tags = self::errorTags($response);
        foreach (array_intersect_key(self::MESSAGES, array_flip($tags)) as $message) {
            throw new StorageException($message, $response->status());
        }

        return \in_array(self::NOT_FOUND_TAG, $tags, true) ? self::asNotFound($response) : $response;
    }

    /**
     * Returns the parts of an error answer's summary, such as path, conflict and file; none for a success.
     *
     * @return string[]
     */
    public static function errorTags(HttpResponse $response): array
    {
        $summary = $response->isOk() ? '' : (string) (json_decode($response->body(), true)['error_summary'] ?? '');

        return explode('/', $summary);
    }

    /**
     * Returns the answer as a 404, which the storage base reports as a missing file or folder.
     */
    private static function asNotFound(HttpResponse $response): HttpResponse
    {
        return new HttpResponse(self::NOT_FOUND, [], $response->body());
    }

    /**
     * Returns JSON that is safe in an HTTP header: every character outside printable ASCII is escaped.
     */
    private static function asciiJson(?array $arg): string
    {
        return str_replace("\x7f", '\u007f', (string) json_encode($arg, JSON_UNESCAPED_SLASHES));
    }
}
