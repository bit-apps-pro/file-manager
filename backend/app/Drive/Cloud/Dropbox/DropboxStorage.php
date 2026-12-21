<?php

namespace BitApps\FM\Drive\Cloud\Dropbox;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudItem;
use BitApps\FM\Drive\Cloud\CloudStorage;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;

/**
 * Dropbox as a drive, from a start folder; files that Dropbox cannot download (such as Google Docs) are locked.
 */
final class DropboxStorage extends CloudStorage
{
    public const MAIN_ROOT = 'root';

    private const TEAM_ROOT = 'team';

    private const CHUNK_SIZE = 8388608;

    private const PAGE_SIZE = 1000;

    private const RELOCATE_TIMEOUT_SECONDS = 60;

    private const CLOSED_TAG = 'closed';

    private const NOT_SAVED = 'Dropbox did not save the whole file.';

    private DropboxApi $api;

    private string $rootId;

    /**
     * Uses the Dropbox API, the start folder ID ('root' = the whole Dropbox or the app's folder, 'team' = the team space) and the box that seals upload sessions.
     */
    public function __construct(DropboxApi $api, string $rootId = self::MAIN_ROOT, ?SecretBox $sessionBox = null)
    {
        parent::__construct($sessionBox);
        $this->api    = $api;
        $this->rootId = $rootId;
    }

    /**
     * Returns the start folder ID.
     */
    protected function rootId(): string
    {
        return $this->rootId;
    }

    /**
     * Returns 8 MiB: Dropbox advises multiples of 4 MiB.
     */
    protected function chunkSize(): int
    {
        return self::CHUNK_SIZE;
    }

    /**
     * Lists a folder page by page.
     */
    protected function listChildren(string $folderId): array
    {
        $page  = $this->call('files/list_folder', ['path' => self::itemPath($folderId), 'limit' => self::PAGE_SIZE]);
        $items = self::items($page);
        while (($page['has_more'] ?? false) === true) {
            $page = $this->call('files/list_folder/continue', ['cursor' => (string) ($page['cursor'] ?? '')]);
            array_push($items, ...self::items($page));
        }

        return $items;
    }

    /**
     * Downloads a file, or a range of it.
     */
    protected function downloadTo(string $id, ?array $range, string $localFile): HttpResponse
    {
        return $this->api->download('files/download', ['path' => $id], self::rangeHeader($range), $localFile);
    }

    /**
     * Creates a folder; a name that is taken fails.
     */
    protected function createFolder(string $parentId, string $name): CloudItem
    {
        $answer = $this->call('files/create_folder_v2', ['path' => self::childPath($parentId, $name), 'autorename' => false]);

        return self::item(['.tag' => 'folder'] + (array) ($answer['metadata'] ?? []));
    }

    /**
     * Moves an item to Dropbox's deleted files.
     */
    protected function trashItem(string $id): void
    {
        $this->call('files/delete_v2', ['path' => $id]);
    }

    /**
     * Deletes like the trash does: only Business apps can delete for good, and deleted files use no storage space.
     */
    protected function deleteItem(string $id): void
    {
        $this->trashItem($id);
    }

    /**
     * Moves and renames an item in one call.
     */
    protected function moveItem(string $id, string $newParentId, string $newName): CloudItem
    {
        return $this->relocate('files/move_v2', $id, $newParentId, $newName);
    }

    /**
     * Copies an item; a folder comes with everything inside it.
     */
    protected function copyItem(CloudItem $item, string $newParentId, string $newName): CloudItem
    {
        return $this->relocate('files/copy_v2', $item->id(), $newParentId, $newName);
    }

    /**
     * Uploads a small file in one request.
     */
    protected function simpleUpload(string $parentId, string $name, string $localFile, ?string $replaceId): CloudItem
    {
        $commit = self::commit(self::childPath($parentId, $name), self::mode($replaceId));

        return self::savedItem($this->api->content('files/upload', $commit, (string) file_get_contents($localFile)));
    }

    /**
     * Opens an upload session; the returned ID also holds the target, which Dropbox asks for only at the end.
     */
    protected function openSession(string $parentId, string $name, int $size, ?string $replaceId): string
    {
        $session = self::decoded($this->api->content('files/upload_session/start', ['close' => false], ''));
        $id      = (string) ($session['session_id'] ?? '');
        if ($id === '') {
            throw new StorageException('Dropbox did not start the upload.');
        }

        return self::jsonBody([$id, self::childPath($parentId, $name), self::mode($replaceId)]);
    }

    /**
     * Sends one chunk and saves the file after the last one; content that an earlier, unanswered try has sent is not sent twice.
     */
    protected function sendChunk(string $sessionId, string $bytes, int $offset, int $total): ?CloudItem
    {
        [$id, $path, $mode] = json_decode($sessionId, true);
        $end                = $offset + \strlen($bytes);
        $response           = $this->api->content('files/upload_session/append_v2', ['cursor' => ['session_id' => $id, 'offset' => $offset], 'close' => false], $bytes);
        if ($end === $total && self::isClosed($response)) {
            return $this->savedFile($path, $total);
        }

        if (self::receivedUpTo($response) !== $end) {
            self::ok(DropboxApi::explained($response));
        }

        return $end < $total ? null : $this->finish($id, self::commit($path, $mode), $total);
    }

    /**
     * Dropbox has no call to cancel a session; it drops an unfinished one after seven days.
     */
    protected function closeSession(string $sessionId): void
    {
    }

    /**
     * Returns the user's Dropbox (or the app's folder), and the team space when the account's root is not the user's own folder.
     */
    protected function rootChoices(): array
    {
        $dropbox = ['id' => self::MAIN_ROOT, 'name' => 'Dropbox'];
        $root    = (array) (self::json($this->api->account())['root_info'] ?? []);
        $teamId  = (string) ($root['root_namespace_id'] ?? '');
        if ($teamId === '' || $teamId === (string) ($root['home_namespace_id'] ?? '')) {
            return [$dropbox];
        }

        return [$dropbox, ['id' => self::TEAM_ROOT, 'name' => 'Team space', 'driveId' => $teamId]];
    }

    /**
     * Saves a session's content as the target file; a session that is already closed was saved by an earlier, unanswered try.
     */
    private function finish(string $id, array $commit, int $total): CloudItem
    {
        $response = $this->api->content('files/upload_session/finish', ['cursor' => ['session_id' => $id, 'offset' => $total], 'commit' => $commit], '');

        return self::isClosed($response) ? $this->savedFile($commit['path'], $total) : self::savedItem($response);
    }

    /**
     * Returns the file at the path when it has the expected size, or throws.
     */
    private function savedFile(string $path, int $size): CloudItem
    {
        $file = self::item($this->call('files/get_metadata', ['path' => $path]));

        return $file->size() === $size ? $file : throw new StorageException(self::NOT_SAVED);
    }

    /**
     * Moves or copies an item; Dropbox keeps the old name when only its upper and lower case would change.
     */
    private function relocate(string $route, string $id, string $newParentId, string $newName): CloudItem
    {
        $arg    = ['from_path' => $id, 'to_path' => self::childPath($newParentId, $newName), 'autorename' => false];
        $answer = $this->call($route, $arg, self::RELOCATE_TIMEOUT_SECONDS);
        $item   = self::item((array) ($answer['metadata'] ?? []));
        if ($item->name() !== $newName && mb_strtolower($item->name()) === mb_strtolower($newName)) {
            throw new StorageException(DropboxApi::NAME_CLASH);
        }

        return $item;
    }

    /**
     * Calls a JSON route and returns the decoded answer.
     */
    private function call(string $route, array $arg, int $timeout = 0): array
    {
        return self::json($this->api->rpc($route, $arg, $timeout));
    }

    /**
     * Tells whether an upload session was already saved as a file.
     */
    private static function isClosed(HttpResponse $response): bool
    {
        return \in_array(self::CLOSED_TAG, DropboxApi::errorTags($response), true);
    }

    /**
     * Returns how many bytes Dropbox says it has when it refuses a chunk's offset, or null.
     */
    private static function receivedUpTo(HttpResponse $response): ?int
    {
        $offset = DropboxApi::errorBody($response)['error']['correct_offset'] ?? null;

        return \is_int($offset) ? $offset : null;
    }

    /**
     * Returns the item of an upload answer, or throws its error.
     */
    private static function savedItem(HttpResponse $response): CloudItem
    {
        return self::item(self::decoded($response));
    }

    /**
     * Returns the decoded answer of a content route, or throws its error in plain words.
     */
    private static function decoded(HttpResponse $response): array
    {
        return self::json(DropboxApi::explained($response));
    }

    /**
     * Returns where and how an upload is saved, without a renamed copy and without a notice on the user's devices.
     */
    private static function commit(string $path, string $mode): array
    {
        return ['path' => $path, 'mode' => $mode, 'autorename' => false, 'mute' => true];
    }

    /**
     * Returns the write mode: overwrite only when the upload replaces a file we have seen.
     */
    private static function mode(?string $replaceId): string
    {
        return $replaceId === null ? 'add' : 'overwrite';
    }

    /**
     * Returns Dropbox's path of a folder: its ID, or an empty path for a top start folder.
     */
    private static function itemPath(string $id): string
    {
        return \in_array($id, [self::MAIN_ROOT, self::TEAM_ROOT], true) ? '' : $id;
    }

    /**
     * Returns the path of a name inside a folder.
     */
    private static function childPath(string $parentId, string $name): string
    {
        return self::itemPath($parentId) . '/' . $name;
    }

    /**
     * Returns the items of a listing page.
     *
     * @return CloudItem[]
     */
    private static function items(array $page): array
    {
        return array_map(static fn ($entry): CloudItem => self::item((array) $entry), array_values((array) ($page['entries'] ?? [])));
    }

    /**
     * Turns Dropbox metadata into a cloud item; Dropbox gives no MIME type and no folder times.
     */
    private static function item(array $entry): CloudItem
    {
        return new CloudItem(
            (string) ($entry['id'] ?? ''),
            (string) ($entry['name'] ?? ''),
            ($entry['.tag'] ?? '') === 'folder',
            (int) ($entry['size'] ?? 0),
            (int) strtotime((string) ($entry['server_modified'] ?? '')),
            '',
            ($entry['is_downloadable'] ?? true) === false
        );
    }
}
