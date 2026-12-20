<?php

namespace BitApps\FM\Drive\Cloud\Google;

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
 * Google Drive (API v3) as a drive: My Drive or a shared drive, from a start folder; Google-native files are locked.
 */
final class GoogleStorage extends CloudStorage
{
    private const API = 'https://www.googleapis.com/drive/v3';

    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';

    private const FOLDER_MIME = 'application/vnd.google-apps.folder';

    private const NATIVE_PREFIX = 'application/vnd.google-apps.';

    private const ITEM_FIELDS = 'id,name,mimeType,size,modifiedTime,createdTime';

    private const CHUNK_SIZE = 10485760;

    private const PAGE_SIZE = 1000;

    private const DRIVES_PAGE_SIZE = 100;

    private const RESUME_INCOMPLETE = 308;

    private const CLIENT_CLOSED = 499;

    private const NOT_FOUND = 404;

    private const ALL_DRIVES = ['supportsAllDrives' => 'true'];

    private const RATE_REASONS = ['rateLimitExceeded', 'userRateLimitExceeded'];

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private CloudApi $api;

    private string $rootId;

    private ?string $driveId;

    /**
     * Uses the API client, the start folder ID ('root' = My Drive), the shared drive ID when the folder is in one, and
     * the box that seals upload session URLs in saved upload state.
     */
    public function __construct(CloudApi $api, string $rootId = 'root', ?string $driveId = null, ?SecretBox $sessionBox = null)
    {
        parent::__construct($sessionBox);
        $this->api     = $api;
        $this->rootId  = $rootId;
        $this->driveId = $driveId;
    }

    /**
     * Returns the start folder ID.
     */
    protected function rootId(): string
    {
        return $this->rootId;
    }

    /**
     * Returns 10 MiB, a multiple of Google's 256 KiB chunk rule.
     */
    protected function chunkSize(): int
    {
        return self::CHUNK_SIZE;
    }

    /**
     * Lists a folder page by page, trashed items left out.
     */
    protected function listChildren(string $folderId): array
    {
        $items     = [];
        $pageToken = '';
        do {
            $query = [
                'q'                         => self::quoted($folderId) . ' in parents and trashed=false',
                'fields'                    => 'nextPageToken,files(' . self::ITEM_FIELDS . ')',
                'pageSize'                  => self::PAGE_SIZE,
                'includeItemsFromAllDrives' => 'true',
            ] + self::ALL_DRIVES + $this->corpora() + ($pageToken === '' ? [] : ['pageToken' => $pageToken]);
            $page = $this->call('GET', self::API . '/files?' . http_build_query($query));
            foreach ((array) ($page['files'] ?? []) as $file) {
                $items[] = self::item((array) $file);
            }

            $pageToken = (string) ($page['nextPageToken'] ?? '');
        } while ($pageToken !== '');

        return $items;
    }

    /**
     * Downloads a file's content (alt=media), with a Range header for a part.
     */
    protected function downloadTo(string $id, ?array $range, string $localFile): HttpResponse
    {
        $headers = $range === null ? [] : ['Range' => 'bytes=' . $range[0] . '-' . ($range[0] + $range[1] - 1)];
        $url     = $this->fileUrl($id) . '?' . http_build_query(['alt' => 'media'] + self::ALL_DRIVES);

        return self::checked($this->api->send(new HttpRequest('GET', $url, $headers, '', $localFile)));
    }

    /**
     * Creates a folder.
     */
    protected function createFolder(string $parentId, string $name): CloudItem
    {
        $body = ['name' => $name, 'mimeType' => self::FOLDER_MIME, 'parents' => [$parentId]];

        return self::item($this->call('POST', self::API . '/files?' . $this->itemQuery(), $body));
    }

    /**
     * Moves an item to Google's trash.
     */
    protected function trashItem(string $id): void
    {
        $this->call('PATCH', $this->fileUrl($id) . '?' . http_build_query(self::ALL_DRIVES), ['trashed' => true]);
    }

    /**
     * Deletes an item for good.
     */
    protected function deleteItem(string $id): void
    {
        self::checked($this->api->send(new HttpRequest('DELETE', $this->fileUrl($id) . '?' . http_build_query(self::ALL_DRIVES))));
    }

    /**
     * Moves an item to another folder (swapping its parents) and renames it.
     */
    protected function moveItem(string $id, string $newParentId, string $newName): CloudItem
    {
        $parents = (array) ($this->call('GET', $this->fileUrl($id) . '?' . http_build_query(['fields' => 'parents'] + self::ALL_DRIVES))['parents'] ?? []);
        $query   = $parents === [$newParentId] ? [] : ['addParents' => $newParentId, 'removeParents' => implode(',', $parents)];

        return self::item($this->call('PATCH', $this->fileUrl($id) . '?' . http_build_query($query) . '&' . $this->itemQuery(), ['name' => $newName]));
    }

    /**
     * Copies a file; Google cannot copy folders, so a folder is made again and its items are copied one by one.
     */
    protected function copyItem(CloudItem $item, string $newParentId, string $newName): CloudItem
    {
        if (!$item->isFolder()) {
            $body = ['name' => $newName, 'parents' => [$newParentId]];

            return self::item($this->call('POST', $this->fileUrl($item->id()) . '/copy?' . $this->itemQuery(), $body));
        }

        $folder = $this->createFolder($newParentId, $newName);
        foreach ($this->listChildren($item->id()) as $child) {
            $this->copyItem($child, $folder->id(), $child->name());
        }

        return $folder;
    }

    /**
     * Uploads a small file: a multipart upload for a new file, a media upload over the content of a replaced one.
     */
    protected function simpleUpload(string $parentId, string $name, string $localFile, ?string $replaceId): CloudItem
    {
        $content = (string) file_get_contents($localFile);
        if ($replaceId !== null) {
            $url = self::UPLOAD . '/' . rawurlencode($replaceId) . '?uploadType=media&' . $this->itemQuery();

            return self::item($this->decoded($this->api->send(new HttpRequest('PATCH', $url, ['Content-Type' => 'application/octet-stream'], $content))));
        }

        $boundary = 'bfm' . bin2hex(random_bytes(12));
        $metadata = (string) json_encode(['name' => $name, 'parents' => [$parentId]], self::JSON_FLAGS);
        $body     = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$metadata}\r\n"
            . "--{$boundary}\r\nContent-Type: application/octet-stream\r\n\r\n{$content}\r\n--{$boundary}--";
        $headers = ['Content-Type' => 'multipart/related; boundary=' . $boundary];

        return self::item($this->decoded($this->api->send(new HttpRequest('POST', self::UPLOAD . '?uploadType=multipart&' . $this->itemQuery(), $headers, $body))));
    }

    /**
     * Opens a resumable upload and returns its session URL.
     */
    protected function openSession(string $parentId, string $name, int $size, ?string $replaceId): string
    {
        [$method, $url, $metadata] = $replaceId === null
            ? ['POST', self::UPLOAD, ['name' => $name, 'parents' => [$parentId]]]
            : ['PATCH', self::UPLOAD . '/' . rawurlencode($replaceId), new stdClass()];
        $headers  = ['Content-Type' => 'application/json; charset=UTF-8', 'X-Upload-Content-Length' => (string) $size];
        $response = self::checked($this->api->send(new HttpRequest($method, $url . '?uploadType=resumable&' . $this->itemQuery(), $headers, (string) json_encode($metadata, self::JSON_FLAGS))));

        return self::sessionUrl((string) $response->header('Location'));
    }

    /**
     * Sends one chunk to the session URL (it needs no token); a lost answer is recovered by asking Google for the offset.
     */
    protected function sendChunk(string $sessionId, string $bytes, int $offset, int $total): ?CloudItem
    {
        $end      = $offset + \strlen($bytes) - 1;
        $headers  = ['Content-Range' => 'bytes ' . $offset . '-' . $end . '/' . $total];
        $response = $this->api->send(new HttpRequest('PUT', self::sessionUrl($sessionId), $headers, $bytes), false);
        if ($response->status() === self::RESUME_INCOMPLETE && self::receivedUpTo($response) >= $end) {
            return null;
        }

        if ($response->isOk()) {
            return self::item($this->decoded($response));
        }

        return $this->recoverChunk($sessionId, $end, $total, $response);
    }

    /**
     * Cancels a resumable upload; Google answers 499 for a cancelled session and 404 for an ended one.
     */
    protected function closeSession(string $sessionId): void
    {
        $response = $this->api->send(new HttpRequest('DELETE', self::sessionUrl($sessionId)), false);
        if (!\in_array($response->status(), [self::CLIENT_CLOSED, self::NOT_FOUND], true)) {
            self::checked($response);
        }
    }

    /**
     * Returns My Drive and every shared drive the account can open.
     */
    protected function rootChoices(): array
    {
        $choices   = [['id' => 'root', 'name' => 'My Drive']];
        $pageToken = '';
        do {
            $query = ['pageSize' => self::DRIVES_PAGE_SIZE, 'fields' => 'nextPageToken,drives(id,name)'] + ($pageToken === '' ? [] : ['pageToken' => $pageToken]);
            $page  = $this->call('GET', self::API . '/drives?' . http_build_query($query));
            foreach ((array) ($page['drives'] ?? []) as $drive) {
                $choices[] = ['id' => (string) $drive['id'], 'name' => (string) $drive['name'], 'driveId' => (string) $drive['id']];
            }

            $pageToken = (string) ($page['nextPageToken'] ?? '');
        } while ($pageToken !== '');

        return $choices;
    }

    /**
     * After a failed chunk, asks Google how far the upload got: done, or this chunk received, counts as success.
     */
    private function recoverChunk(string $sessionId, int $end, int $total, HttpResponse $failed): ?CloudItem
    {
        $status = $this->api->send(new HttpRequest('PUT', self::sessionUrl($sessionId), ['Content-Range' => 'bytes */' . $total]), false);
        if ($status->isOk()) {
            return self::item($this->decoded($status));
        }

        if ($status->status() === self::RESUME_INCOMPLETE && self::receivedUpTo($status) >= $end) {
            return null;
        }

        self::checked($failed);

        throw new StorageException('Google Drive did not receive the whole upload part.');
    }

    /**
     * Sends a request with an optional JSON body and returns the decoded answer.
     */
    private function call(string $method, string $url, ?array $body = null): array
    {
        $headers = $body === null ? [] : ['Content-Type' => 'application/json; charset=UTF-8'];

        return $this->decoded($this->api->send(new HttpRequest($method, $url, $headers, $body === null ? '' : (string) json_encode($body, self::JSON_FLAGS))));
    }

    /**
     * Returns the decoded JSON of an answer, after Google's own errors are turned into plain messages.
     */
    private function decoded(HttpResponse $response): array
    {
        return self::json(self::checked($response));
    }

    /**
     * Returns the shared drive query fields when the start folder is in a shared drive.
     */
    private function corpora(): array
    {
        return $this->driveId === null ? [] : ['corpora' => 'drive', 'driveId' => $this->driveId];
    }

    /**
     * Returns the query that asks for the item fields this storage reads.
     */
    private function itemQuery(): string
    {
        return http_build_query(['fields' => self::ITEM_FIELDS] + self::ALL_DRIVES);
    }

    /**
     * Returns the API URL of a file.
     */
    private function fileUrl(string $id): string
    {
        return self::API . '/files/' . rawurlencode($id);
    }

    /**
     * Returns the answer when it is a success; Google's full-drive, rate-limit and permission errors get plain messages.
     */
    private static function checked(HttpResponse $response): HttpResponse
    {
        if ($response->isOk()) {
            return $response;
        }

        $reasons = array_column((array) (json_decode($response->body(), true)['error']['errors'] ?? []), 'reason');
        if (\in_array('storageQuotaExceeded', $reasons, true)) {
            throw new StorageException('The Google Drive is full.', $response->status());
        }

        if (array_intersect(self::RATE_REASONS, $reasons) !== []) {
            throw new StorageException('Google Drive is busy. Try again in a moment.', $response->status());
        }

        if (\in_array('insufficientFilePermissions', $reasons, true)) {
            throw new StorageException('Google Drive refused the change: the account has no permission for this item.', $response->status());
        }

        return self::ok($response);
    }

    /**
     * Returns the last byte Google has received, from the Range header of a 308 answer (-1 when it has none).
     */
    private static function receivedUpTo(HttpResponse $response): int
    {
        return preg_match('/^bytes=0-(\d+)$/', (string) $response->header('Range'), $m) ? (int) $m[1] : -1;
    }

    /**
     * Returns a session URL after checking it points at Google's upload host, so saved job state cannot send data elsewhere.
     */
    private static function sessionUrl(string $url): string
    {
        if (!str_starts_with($url, self::UPLOAD . '?') && !str_starts_with($url, self::UPLOAD . '/')) {
            throw new StorageException('Google Drive did not start the upload.');
        }

        return $url;
    }

    /**
     * Returns a Drive API query string literal.
     */
    private static function quoted(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    /**
     * Turns a Drive file resource into a cloud item; Google-native files (Docs, Sheets, shortcuts …) are locked.
     */
    private static function item(array $file): CloudItem
    {
        $mime     = (string) ($file['mimeType'] ?? '');
        $isFolder = $mime === self::FOLDER_MIME;
        $native   = !$isFolder && str_starts_with($mime, self::NATIVE_PREFIX);

        return new CloudItem(
            (string) ($file['id'] ?? ''),
            (string) ($file['name'] ?? ''),
            $isFolder,
            (int) ($file['size'] ?? 0),
            (int) strtotime((string) ($file['modifiedTime'] ?? '')),
            $isFolder || $native ? '' : $mime,
            $native,
            (int) strtotime((string) ($file['createdTime'] ?? ''))
        );
    }
}
