<?php

namespace BitApps\FM\Drive\Cloud\OneDrive;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\CloudItem;
use BitApps\FM\Drive\Cloud\CloudStorage;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use stdClass;

/**
 * OneDrive (Microsoft Graph) as a drive, from a start folder; OneNote notebooks are locked.
 */
final class OneDriveStorage extends CloudStorage
{
    private const DRIVE = 'https://graph.microsoft.com/v1.0/me/drive';

    private const GRAPH_PREFIX = 'https://graph.microsoft.com/';

    private const ITEM_FIELDS = 'id,name,size,file,folder,package,lastModifiedDateTime,createdDateTime';

    private const CHUNK_SIZE = 10485760;

    private const PAGE_SIZE = 200;

    private const COPY_POLLS = 20;

    private const COPY_POLL_SECONDS = 1;

    private const NO_PERMANENT_DELETE = [400, 404, 405];

    private const ENDED_SESSION = 404;

    private const MAIN_ROOT = 'root';

    private const NO_ONEDRIVE = 'This Microsoft account has no OneDrive yet. Open onedrive.com once with this account, then try again.';

    private const NO_LICENSE = 'This work or school account has no OneDrive. The organization needs a Microsoft 365 plan that includes OneDrive.';

    /**
     * Part of Microsoft Graph's error message when the organization has no SharePoint Online, which holds its OneDrives.
     */
    private const NO_LICENSE_ERROR = 'SPO license';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private CloudApi $api;

    private string $rootId;

    /**
     * @var callable(int): void
     */
    private $sleep;

    /**
     * @var array<string, string> 'drive' => drive ID, 'root' => root item ID, read once per request
     */
    private array $ids = [];

    /**
     * Uses the API client, the start folder ID ('root' = the drive root), the box that seals upload URLs, and a sleep function.
     */
    public function __construct(CloudApi $api, string $rootId = self::MAIN_ROOT, ?SecretBox $sessionBox = null, ?callable $sleep = null)
    {
        parent::__construct($sessionBox);
        $this->api    = $api;
        $this->rootId = $rootId;
        $this->sleep  = $sleep ?? 'sleep';
    }

    /**
     * Returns the start folder ID.
     */
    protected function rootId(): string
    {
        return $this->rootId;
    }

    /**
     * Returns 10 MiB, a multiple of OneDrive's 320 KiB chunk rule.
     */
    protected function chunkSize(): int
    {
        return self::CHUNK_SIZE;
    }

    /**
     * Lists a folder page by page; next-page links are followed only on Microsoft Graph.
     */
    protected function listChildren(string $folderId): array
    {
        $items = [];
        $url   = self::DRIVE . $this->itemPath($folderId) . '/children?' . http_build_query(['$top' => self::PAGE_SIZE, '$select' => self::ITEM_FIELDS]);
        while ($url !== '') {
            $page = $this->listPage($folderId, $url);
            foreach ((array) ($page['value'] ?? []) as $entry) {
                $items[] = self::item((array) $entry);
            }

            $url = self::graphLink((string) ($page['@odata.nextLink'] ?? ''));
        }

        return $items;
    }

    /**
     * Downloads a file; Graph redirects to a pre-signed URL, which gets the Range but never the token.
     */
    protected function downloadTo(string $id, ?array $range, string $localFile): HttpResponse
    {
        $headers = $range === null ? [] : ['Range' => 'bytes=' . $range[0] . '-' . ($range[0] + $range[1] - 1)];

        return $this->api->send(new HttpRequest('GET', self::DRIVE . '/items/' . rawurlencode($id) . '/content', $headers, '', $localFile));
    }

    /**
     * Creates a folder; a name that is taken fails.
     */
    protected function createFolder(string $parentId, string $name): CloudItem
    {
        $body = ['name' => $name, 'folder' => new stdClass(), '@microsoft.graph.conflictBehavior' => 'fail'];

        return self::item($this->call('POST', self::DRIVE . $this->itemPath($parentId) . '/children', $body));
    }

    /**
     * Deletes an item into OneDrive's recycle bin.
     */
    protected function trashItem(string $id): void
    {
        self::ok($this->api->send(new HttpRequest('DELETE', self::DRIVE . '/items/' . rawurlencode($id))));
    }

    /**
     * Deletes an item for good; where the account has no permanent delete, it goes to the recycle bin instead.
     */
    protected function deleteItem(string $id): void
    {
        $response = $this->api->send(new HttpRequest('POST', self::DRIVE . '/items/' . rawurlencode($id) . '/permanentDelete'));
        if (\in_array($response->status(), self::NO_PERMANENT_DELETE, true)) {
            $this->trashItem($id);

            return;
        }

        self::ok($response);
    }

    /**
     * Moves and renames an item in one update.
     */
    protected function moveItem(string $id, string $newParentId, string $newName): CloudItem
    {
        $body = ['name' => $newName, 'parentReference' => ['id' => $this->realId($newParentId)]];

        return self::item($this->call('PATCH', self::DRIVE . '/items/' . rawurlencode($id), $body));
    }

    /**
     * Copies an item; OneDrive copies in the background, so this waits for the job up to 20 s.
     */
    protected function copyItem(CloudItem $item, string $newParentId, string $newName): CloudItem
    {
        $body     = ['parentReference' => ['driveId' => $this->driveId(), 'id' => $this->realId($newParentId)], 'name' => $newName];
        $response = self::ok($this->api->send(self::jsonRequest('POST', self::DRIVE . '/items/' . rawurlencode($item->id()) . '/copy', $body)));
        $copyId   = $this->waitForCopy((string) $response->header('Location'));

        return new CloudItem($copyId, $newName, $item->isFolder(), $item->size(), time(), $item->mime(), $item->locked());
    }

    /**
     * Uploads a small file in one request; a replaced file keeps its ID.
     */
    protected function simpleUpload(string $parentId, string $name, string $localFile, ?string $replaceId): CloudItem
    {
        $url = $replaceId === null
            ? self::DRIVE . $this->itemPath($parentId) . ':/' . rawurlencode($name) . ':/content?' . http_build_query(['@microsoft.graph.conflictBehavior' => 'replace'])
            : self::DRIVE . '/items/' . rawurlencode($replaceId) . '/content';
        $request = new HttpRequest('PUT', $url, ['Content-Type' => 'application/octet-stream'], (string) file_get_contents($localFile));

        return self::item(self::json($this->api->send($request)));
    }

    /**
     * Opens an upload session that replaces a file of the same name, and returns its upload URL.
     */
    protected function openSession(string $parentId, string $name, int $size, ?string $replaceId): string
    {
        $url     = self::DRIVE . $this->itemPath($parentId) . ':/' . rawurlencode($name) . ':/createUploadSession';
        $session = $this->call('POST', $url, ['item' => ['@microsoft.graph.conflictBehavior' => 'replace']]);
        $upload  = (string) ($session['uploadUrl'] ?? '');
        if (!str_starts_with($upload, 'https://')) {
            throw new StorageException('OneDrive did not start the upload.');
        }

        return $upload;
    }

    /**
     * Sends one chunk to the upload URL (without the token); a lost answer is recovered from the session status.
     */
    protected function sendChunk(string $sessionId, string $bytes, int $offset, int $total): ?CloudItem
    {
        $end      = $offset + \strlen($bytes) - 1;
        $request  = new HttpRequest('PUT', $sessionId, ['Content-Range' => 'bytes ' . $offset . '-' . $end . '/' . $total], $bytes);
        $response = $this->api->send($request, false);
        if ($response->status() === 202 && self::nextExpected($response) > $end) {
            return null;
        }

        if ($response->status() === 200 || $response->status() === 201) {
            return self::item(self::json($response));
        }

        $status = $this->api->send(new HttpRequest('GET', $sessionId), false);
        if ($status->isOk() && self::nextExpected($status) > $end) {
            return null;
        }

        self::ok($response);

        throw new StorageException('OneDrive did not receive the whole upload part.');
    }

    /**
     * Cancels an upload session; an ended session is already gone.
     */
    protected function closeSession(string $sessionId): void
    {
        $response = $this->api->send(new HttpRequest('DELETE', $sessionId), false);
        if ($response->status() !== self::ENDED_SESSION) {
            self::ok($response);
        }
    }

    /**
     * Returns the drive root, the only top start folder.
     */
    protected function rootChoices(): array
    {
        return [['id' => self::MAIN_ROOT, 'name' => 'OneDrive']];
    }

    /**
     * Returns one page of a folder; a missing main root means the account never opened its OneDrive.
     */
    private function listPage(string $folderId, string $url): array
    {
        $response = $this->api->send(new HttpRequest('GET', $url));
        $noDrive  = $folderId === self::MAIN_ROOT ? self::missingDrive($response) : null;
        if ($noDrive !== null) {
            throw new StorageException($noDrive);
        }

        return self::json($response);
    }

    /**
     * Returns why the account has no OneDrive when the main folder's answer says so, else null.
     */
    private static function missingDrive(HttpResponse $response): ?string
    {
        if ($response->status() === 404) {
            return self::NO_ONEDRIVE;
        }

        return $response->status() === 400 && str_contains($response->body(), self::NO_LICENSE_ERROR) ? self::NO_LICENSE : null;
    }

    /**
     * Polls a copy job's monitor URL (it needs no token) until it reports the new item's ID.
     */
    private function waitForCopy(string $monitor): string
    {
        if (!str_starts_with($monitor, 'https://')) {
            throw new StorageException('OneDrive did not start the copy.');
        }

        for ($poll = 1; $poll <= self::COPY_POLLS; ++$poll) {
            $job = json_decode(self::ok($this->api->send(new HttpRequest('GET', $monitor), false))->body(), true);
            if (($job['status'] ?? '') === 'failed') {
                throw new StorageException('OneDrive could not copy the item.');
            }

            if (($job['status'] ?? '') === 'completed' || isset($job['id'])) {
                return (string) ($job['resourceId'] ?? $job['id']);
            }

            if ($poll < self::COPY_POLLS) {
                ($this->sleep)(self::COPY_POLL_SECONDS);
            }
        }

        throw new StorageException('OneDrive is still copying. Refresh the folder in a minute.');
    }

    /**
     * Returns the drive's ID, read once.
     */
    private function driveId(): string
    {
        return $this->ids['drive'] ??= (string) ($this->call('GET', self::DRIVE . '?' . http_build_query(['$select' => 'id']))['id'] ?? '');
    }

    /**
     * Returns a folder's real ID; the 'root' alias is looked up once, since parent references need the real one.
     */
    private function realId(string $id): string
    {
        if ($id !== self::MAIN_ROOT) {
            return $id;
        }

        return $this->ids['root'] ??= (string) ($this->call('GET', self::DRIVE . '/root?' . http_build_query(['$select' => 'id']))['id'] ?? '');
    }

    /**
     * Sends a request with an optional JSON body and returns the decoded answer.
     */
    private function call(string $method, string $url, ?array $body = null): array
    {
        return self::json($this->api->send($body === null ? new HttpRequest($method, $url) : self::jsonRequest($method, $url, $body)));
    }

    /**
     * Returns the Graph path of an item: the root alias or /items/{id}.
     */
    private function itemPath(string $id): string
    {
        return $id === self::MAIN_ROOT ? '/root' : '/items/' . rawurlencode($id);
    }

    /**
     * Returns a request with a JSON body.
     */
    private static function jsonRequest(string $method, string $url, array $body): HttpRequest
    {
        return new HttpRequest($method, $url, ['Content-Type' => 'application/json'], (string) json_encode($body, self::JSON_FLAGS));
    }

    /**
     * Returns a next-page link when it stays on Microsoft Graph, '' at the end, or throws for any other host.
     */
    private static function graphLink(string $link): string
    {
        if ($link !== '' && !str_starts_with($link, self::GRAPH_PREFIX)) {
            throw new StorageException('OneDrive sent a page link to another host.');
        }

        return $link;
    }

    /**
     * Returns the first byte OneDrive still expects, from nextExpectedRanges (-1 when the answer has none).
     */
    private static function nextExpected(HttpResponse $response): int
    {
        $ranges = (array) (json_decode($response->body(), true)['nextExpectedRanges'] ?? []);

        return $ranges === [] ? -1 : (int) strtok((string) $ranges[0], '-');
    }

    /**
     * Turns a Graph driveItem into a cloud item; a OneNote notebook (package) is locked.
     */
    private static function item(array $entry): CloudItem
    {
        $locked = isset($entry['package']);

        return new CloudItem(
            (string) ($entry['id'] ?? ''),
            (string) ($entry['name'] ?? ''),
            isset($entry['folder']) && !$locked,
            (int) ($entry['size'] ?? 0),
            (int) strtotime((string) ($entry['lastModifiedDateTime'] ?? '')),
            (string) ($entry['file']['mimeType'] ?? ''),
            $locked,
            (int) strtotime((string) ($entry['createdDateTime'] ?? ''))
        );
    }
}
