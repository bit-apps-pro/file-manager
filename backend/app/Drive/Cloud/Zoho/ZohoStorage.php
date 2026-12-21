<?php

namespace BitApps\FM\Drive\Cloud\Zoho;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\CloudItem;
use BitApps\FM\Drive\Cloud\CloudStorage;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use InvalidArgumentException;

/**
 * Zoho WorkDrive as a drive, from My Folders or a team folder; each file goes up in one request of at most 20 MB.
 */
final class ZohoStorage extends CloudStorage
{
    public const MAX_FILE_BYTES = 20971520;

    private const TOO_BIG = 'Zoho WorkDrive drives take files of at most 20 MB.';

    private const ONE_PART = 'Zoho WorkDrive takes each file in one part.';

    private const NO_TEAM = 'Zoho WorkDrive did not send your team. Check that your Zoho account uses WorkDrive.';

    private const UNREADABLE = 'Zoho WorkDrive sent an answer that could not be read.';

    private const MEDIA_TYPE = 'application/vnd.api+json';

    private const PAGE_SIZE = 50;

    private const TRASHED = '51';

    private const DELETED = '61';

    private const NATIVE_TYPES = ['writer', 'zohosheet', 'zohoshow'];

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private CloudApi $api;

    private string $base;

    private string $downloadBase;

    private ?string $rootId;

    /**
     * @var array{team: string, myFolders: string}|null
     */
    private ?array $team = null;

    /**
     * Uses the API client, the API host saved by the sign-in, the start folder ID (null = My Folders) and the box that seals upload state.
     */
    public function __construct(CloudApi $api, string $apiHost, ?string $rootId = null, ?SecretBox $sessionBox = null)
    {
        parent::__construct($sessionBox);
        $dataCenter = ZohoHosts::dataCenterOfApiHost($apiHost) ?? throw new InvalidArgumentException('The Zoho API server is not valid. Sign in again.');

        $this->api          = $api;
        $this->base         = 'https://' . $apiHost . '/workdrive/api/v1';
        $this->downloadBase = 'https://' . ZohoHosts::downloadHost($dataCenter) . '/v1/workdrive/download/';
        $this->rootId       = $rootId;
    }

    /**
     * Returns the start folder ID, or the user's My Folders when none was picked.
     */
    protected function rootId(): string
    {
        return $this->rootId ??= $this->cachedId('my-folders', fn (): string => $this->team()['myFolders']);
    }

    /**
     * Returns 20 MB: a file or backup part goes up whole in one request.
     */
    protected function chunkSize(): int
    {
        return self::MAX_FILE_BYTES;
    }

    /**
     * Lists a folder 50 items at a time, the most a WorkDrive page holds.
     */
    protected function listChildren(string $folderId): array
    {
        $items  = [];
        $offset = 0;
        do {
            $query = http_build_query(['page[limit]' => self::PAGE_SIZE, 'page[offset]' => $offset]);
            $page  = (array) ($this->call('GET', $this->fileUrl($folderId) . '/files?' . $query)['data'] ?? []);
            foreach ($page as $entry) {
                $items[] = self::item((array) $entry);
            }

            $offset += self::PAGE_SIZE;
        } while (\count($page) === self::PAGE_SIZE);

        return $items;
    }

    /**
     * Downloads a file from the data center's download host; a Range the host ignores is cut by the base.
     */
    protected function downloadTo(string $id, ?array $range, string $localFile): HttpResponse
    {
        $headers = $range === null ? [] : ['Range' => 'bytes=' . $range[0] . '-' . ($range[0] + $range[1] - 1)];

        return $this->api->send(new HttpRequest('GET', $this->downloadBase . rawurlencode($id), $headers, '', $localFile));
    }

    /**
     * Creates a folder.
     */
    protected function createFolder(string $parentId, string $name): CloudItem
    {
        $answer = $this->call('POST', $this->base . '/files', ['name' => $name, 'parent_id' => $parentId]);

        return new CloudItem(self::idOf(self::entry($answer)), $name, true, 0, time());
    }

    /**
     * Moves an item to WorkDrive's trash.
     */
    protected function trashItem(string $id): void
    {
        $this->update($id, ['status' => self::TRASHED]);
    }

    /**
     * Deletes an item for good; WorkDrive deletes only from its trash, so the item goes there first.
     */
    protected function deleteItem(string $id): void
    {
        $this->trashItem($id);
        $this->update($id, ['status' => self::DELETED]);
    }

    /**
     * Renames and moves an item; WorkDrive takes each change in its own update, so only what changes is sent.
     */
    protected function moveItem(string $id, string $newParentId, string $newName): CloudItem
    {
        $current    = self::entry($this->call('GET', $this->fileUrl($id)));
        $attributes = (array) ($current['attributes'] ?? []);
        if (($attributes['name'] ?? '') !== $newName) {
            $this->update($id, ['name' => $newName]);
        }

        if (($attributes['parent_id'] ?? '') !== $newParentId) {
            $this->update($id, ['parent_id' => $newParentId]);
        }

        return self::item(['id' => $id, 'attributes' => ['name' => $newName] + $attributes]);
    }

    /**
     * Copies an item into a folder, then renames the copy when WorkDrive gave it another name.
     */
    protected function copyItem(CloudItem $item, string $newParentId, string $newName): CloudItem
    {
        $copy       = self::entry($this->call('POST', $this->fileUrl($newParentId) . '/copy', ['resource_id' => $item->id()]));
        $id         = self::idOf($copy);
        $attributes = (array) ($copy['attributes'] ?? []);
        if (($attributes['name'] ?? '') !== $newName) {
            $this->update($id, ['name' => $newName]);
        }

        return self::item(['id' => $id, 'attributes' => ['name' => $newName] + $attributes]);
    }

    /**
     * Uploads a file of at most 20 MB in one request, as a new version of a file with the same name.
     */
    protected function simpleUpload(string $parentId, string $name, string $localFile, ?string $replaceId): CloudItem
    {
        return $this->upload($parentId, $name, (string) file_get_contents($localFile));
    }

    /**
     * Refuses a file over 20 MB; otherwise keeps the target as the session, since WorkDrive has no session for small files.
     */
    protected function openSession(string $parentId, string $name, int $size, ?string $replaceId): string
    {
        if ($size > self::MAX_FILE_BYTES) {
            throw new StorageException(self::TOO_BIG);
        }

        return (string) json_encode([$parentId, $name], self::JSON_FLAGS);
    }

    /**
     * Uploads the whole file, which always fits one chunk.
     */
    protected function sendChunk(string $sessionId, string $bytes, int $offset, int $total): ?CloudItem
    {
        if ($offset !== 0 || \strlen($bytes) !== $total) {
            throw new StorageException(self::ONE_PART);
        }

        [$parentId, $name] = json_decode($sessionId, true);

        return $this->upload((string) $parentId, (string) $name, $bytes);
    }

    /**
     * Does nothing: nothing is open on WorkDrive's side.
     */
    protected function closeSession(string $sessionId): void
    {
    }

    /**
     * Returns My Folders and the team folders of the user's team.
     */
    protected function rootChoices(): array
    {
        $team    = $this->team();
        $choices = [['id' => $team['myFolders'], 'name' => 'My Folders']];
        foreach ((array) ($this->call('GET', $this->base . '/teams/' . rawurlencode($team['team']) . '/teamfolders')['data'] ?? []) as $folder) {
            $choices[] = ['id' => (string) ($folder['id'] ?? ''), 'name' => (string) ($folder['attributes']['name'] ?? '')];
        }

        return $choices;
    }

    /**
     * Sends a multipart upload that replaces a file of the same name; the name is URL-encoded, as WorkDrive asks.
     */
    private function upload(string $parentId, string $name, string $bytes): CloudItem
    {
        $boundary = 'bfm-' . bin2hex(random_bytes(12));
        $filename = rawurlencode($name);
        $fields   = ['parent_id' => $parentId, 'filename' => $filename, 'override-name-exist' => 'true'];
        $headers  = ['Accept' => self::MEDIA_TYPE, 'Content-Type' => 'multipart/form-data; boundary=' . $boundary];
        $answer   = self::json($this->api->send(new HttpRequest('POST', $this->base . '/upload', $headers, self::multipart($boundary, $fields, $filename, $bytes))));

        return new CloudItem(self::idOf(self::entry($answer)), $name, false, \strlen($bytes), time());
    }

    /**
     * Returns the user's preferred team and its My Folders ID, read once.
     *
     * @return array{team: string, myFolders: string}
     */
    private function team(): array
    {
        if ($this->team !== null) {
            return $this->team;
        }

        $teamId    = (string) (self::entry($this->call('GET', $this->base . '/users/me'))['attributes']['preferred_team_id'] ?? '');
        $member    = $teamId === '' ? '' : (string) (self::entry($this->call('GET', $this->base . '/teams/' . rawurlencode($teamId) . '/currentuser'))['id'] ?? '');
        $myFolders = $member === '' ? '' : (string) (self::entry($this->call('GET', $this->base . '/users/' . rawurlencode($member) . '/privatespace'))['id'] ?? '');
        if ($myFolders === '') {
            throw new StorageException(self::NO_TEAM);
        }

        return $this->team = ['team' => $teamId, 'myFolders' => $myFolders];
    }

    /**
     * Changes an item's attributes.
     */
    private function update(string $id, array $attributes): void
    {
        $this->call('PATCH', $this->fileUrl($id), $attributes);
    }

    /**
     * Sends a JSON:API request, with the attributes as a files resource when given, and returns the decoded answer.
     */
    private function call(string $method, string $url, ?array $attributes = null): array
    {
        $headers = ['Accept' => self::MEDIA_TYPE];
        $body    = '';
        if ($attributes !== null) {
            $headers['Content-Type'] = self::MEDIA_TYPE;
            $body                    = (string) json_encode(['data' => ['attributes' => $attributes, 'type' => 'files']], self::JSON_FLAGS);
        }

        return self::json($this->api->send(new HttpRequest($method, $url, $headers, $body)));
    }

    /**
     * Returns the API URL of a file or folder.
     */
    private function fileUrl(string $id): string
    {
        return $this->base . '/files/' . rawurlencode($id);
    }

    /**
     * Builds a multipart/form-data body with text fields and the file as "content".
     */
    private static function multipart(string $boundary, array $fields, string $filename, string $bytes): string
    {
        $body = '';
        foreach ($fields as $field => $value) {
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $field . "\"\r\n\r\n" . $value . "\r\n";
        }

        return $body . '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"content\"; filename=\"" . $filename
            . "\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $bytes . "\r\n--" . $boundary . "--\r\n";
    }

    /**
     * Returns the first resource of an answer, whose data is either one resource or a list.
     */
    private static function entry(array $answer): array
    {
        $data = (array) ($answer['data'] ?? []);

        return (array) ($data[0] ?? $data);
    }

    /**
     * Returns a resource's ID (upload answers carry it as resource_id), or throws when there is none.
     */
    private static function idOf(array $entry): string
    {
        $id = (string) ($entry['id'] ?? $entry['attributes']['resource_id'] ?? '');

        return $id === '' ? throw new StorageException(self::UNREADABLE) : $id;
    }

    /**
     * Turns a WorkDrive files resource into a cloud item; Zoho's own documents (Writer, Sheet, Show) are locked.
     */
    private static function item(array $entry): CloudItem
    {
        $attributes = (array) ($entry['attributes'] ?? []);

        return new CloudItem(
            (string) ($entry['id'] ?? ''),
            (string) ($attributes['name'] ?? ''),
            (bool) ($attributes['is_folder'] ?? false),
            (int) ($attributes['storage_info']['size_in_bytes'] ?? 0),
            intdiv((int) ($attributes['modified_time_in_millisecond'] ?? 0), 1000),
            '',
            \in_array($attributes['type'] ?? '', self::NATIVE_TYPES, true),
            intdiv((int) ($attributes['created_time_in_millisecond'] ?? 0), 1000)
        );
    }
}
