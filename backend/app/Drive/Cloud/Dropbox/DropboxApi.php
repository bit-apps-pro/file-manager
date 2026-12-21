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

    private const UNAUTHORIZED = 401;

    private const REFUSED = 409;

    private const NOT_FOUND = 404;

    private const WRONG_PATH_ROOT = 422;

    private const NOT_FOUND_TAG = 'not_found';

    private const NO_SPACE = 'The Dropbox account has no free space left.';

    private const MISSING_PERMISSION = 'The Dropbox app is missing a permission. Turn on the permissions from the setup steps, then sign in again.';

    private const BAD_NAME = 'Dropbox does not allow this name.';

    private const TEAM_SPACE_CHANGED = 'The team space of this Dropbox account has changed. Pick the start folder again.';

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
        'missing_scope'      => self::MISSING_PERMISSION,
    ];

    private CloudApi $api;

    private ?string $rootNamespace;

    /**
     * Uses the shared API client of the drive, and the root namespace ID when the drive is in a team space.
     */
    public function __construct(CloudApi $api, ?string $rootNamespace = null)
    {
        $this->api           = $api;
        $this->rootNamespace = $rootNamespace;
    }

    /**
     * Returns the signed-in account; asked without the team space, so it also answers after the team space has changed.
     */
    public function account(): HttpResponse
    {
        return self::explained($this->api->send(self::rpcRequest('users/get_current_account', null)));
    }

    /**
     * Calls a JSON route.
     */
    public function rpc(string $route, array $arg, int $timeout = 0): HttpResponse
    {
        return self::explained($this->send(self::rpcRequest($route, $arg, $this->pathRoot(), $timeout)));
    }

    /**
     * Sends file content to a route and returns the answer as it is, since upload errors can mean that the content has arrived.
     */
    public function content(string $route, array $arg, string $bytes): HttpResponse
    {
        $headers = ['Dropbox-API-Arg' => self::asciiJson($arg), 'Content-Type' => 'application/octet-stream'] + $this->pathRoot();

        return $this->send(new HttpRequest('POST', self::CONTENT . $route, $headers, $bytes));
    }

    /**
     * Downloads file content into a local file. A refused download has no readable reason: a 409 counts as not found, and a
     * 401 that stays after a token refresh is a missing permission.
     */
    public function download(string $route, array $arg, array $headers, string $saveTo): HttpResponse
    {
        $headers += ['Dropbox-API-Arg' => self::asciiJson($arg)] + $this->pathRoot();
        $response = $this->send(new HttpRequest('GET', self::CONTENT . $route, $headers, '', $saveTo));

        if ($response->status() === self::UNAUTHORIZED) {
            throw new StorageException(self::MISSING_PERMISSION, self::UNAUTHORIZED);
        }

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
        return explode('/', (string) (self::errorBody($response)['error_summary'] ?? ''));
    }

    /**
     * Returns the decoded body of an error answer; empty for a success or a body that is not JSON.
     */
    public static function errorBody(HttpResponse $response): array
    {
        return $response->isOk() ? [] : (array) json_decode($response->body(), true);
    }

    /**
     * Sends a request, or throws when the drive's team space is no longer the account's.
     */
    private function send(HttpRequest $request): HttpResponse
    {
        $response = $this->api->send($request);

        return $response->status() === self::WRONG_PATH_ROOT ? throw new StorageException(self::TEAM_SPACE_CHANGED, self::WRONG_PATH_ROOT) : $response;
    }

    /**
     * Returns the header that makes paths start at the team space; none for the user's own Dropbox.
     */
    private function pathRoot(): array
    {
        return $this->rootNamespace === null ? [] : ['Dropbox-API-Path-Root' => self::asciiJson(['.tag' => 'root', 'root' => $this->rootNamespace])];
    }

    /**
     * Returns the request for a JSON route; a route without an argument gets null.
     */
    private static function rpcRequest(string $route, ?array $arg, array $headers = [], int $timeout = 0): HttpRequest
    {
        return new HttpRequest('POST', self::API . $route, ['Content-Type' => 'application/json'] + $headers, self::asciiJson($arg), null, $timeout);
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
