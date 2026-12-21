<?php

namespace BitApps\FM\Drive\Cloud;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Drive\Storage\UploadSession;
use InvalidArgumentException;
use Throwable;

/**
 * The path-based Storage of a REST cloud service, built once on ID-based hooks that each service fills in.
 */
abstract class CloudStorage implements Storage
{
    private const SEPARATOR = '/';

    private const NOT_FOUND = 404;

    private const WRONG_PART = 'The cloud service did not send the asked part of the file.';

    private const UNFINISHED = 'The upload did not finish on the cloud service.';

    private const CONTENT_RANGE = '/^bytes (\d+)-(\d+)\/(\d+|\*)$/';

    private ?PathResolver $paths = null;

    private ?SecretBox $sessionBox;

    private ?CloudCache $cache = null;

    /**
     * Seals upload session IDs with the box when one is given: some services' session IDs are URLs that work without a token.
     */
    public function __construct(?SecretBox $sessionBox = null)
    {
        $this->sessionBox = $sessionBox;
    }

    /**
     * Shares folder listings between requests through the cache.
     */
    public function useCache(CloudCache $cache): void
    {
        $this->cache = $cache;
        $this->paths = null;
    }

    /**
     * Forgets every listing, so the next answer comes from the service.
     */
    public function refresh(): void
    {
        $this->paths = null;
        $this->cache?->clear();
    }

    /**
     * Returns the start folder choices (null) or the child folders of a folder, for the start folder picker.
     */
    public function roots(?string $parentId): array
    {
        if ($parentId === null) {
            return $this->rootChoices();
        }

        $folders = array_filter($this->listChildren($parentId), static fn (CloudItem $item): bool => $item->isFolder());

        return array_values(array_map(static fn (CloudItem $item): array => ['id' => $item->id(), 'name' => $item->name()], $folders));
    }

    /**
     * Returns the files and folders directly inside a folder.
     */
    public function list(string $folder): array
    {
        $items = [];
        foreach ($this->paths()->children($this->folderId($folder)) as $name => $item) {
            $items[] = self::storageItem(self::join($folder, $name), $item);
        }

        return $items;
    }

    /**
     * Returns the item at the path, or null when there is none.
     */
    public function stat(string $path): ?StorageItem
    {
        if ($path === '') {
            return new StorageItem('', true);
        }

        $item = $this->paths()->itemOf($path);

        return $item === null ? null : self::storageItem($path, $item);
    }

    /**
     * Downloads a file into a local file.
     */
    public function download(string $path, string $localFile): void
    {
        self::ok($this->downloadTo($this->fileId($path), null, $localFile));
    }

    /**
     * Downloads a range; a whole-file answer (200) is cut to the range, a wrong range (206) fails.
     */
    public function downloadRange(string $path, int $offset, int $length, string $localFile): void
    {
        if ($offset < 0 || $length <= 0) {
            throw new InvalidArgumentException('The range to download is empty or negative.');
        }

        $response = self::ok($this->downloadTo($this->fileId($path), [$offset, $length], $localFile));
        if ($response->status() === 200) {
            self::cutRange($localFile, $offset, $length);

            return;
        }

        if ($response->status() !== 206 || !self::isAskedRange((string) $response->header('Content-Range'), $offset, $length, $localFile)) {
            throw new StorageException(self::WRONG_PART);
        }
    }

    /**
     * Cloud drives give no pre-signed links here; downloads go through the site.
     */
    public function temporaryLink(string $path, int $seconds): ?string
    {
        return null;
    }

    /**
     * Uploads a local file, replacing a file of the same name and creating missing parent folders; big files go up in chunks.
     */
    public function write(string $path, string $localFile): StorageItem
    {
        [$parentId, $name] = $this->newParentAndName($path);
        $replaceId         = $this->replaceableId($parentId, $name);
        clearstatcache(true, $localFile);
        $size = (int) filesize($localFile);
        $item = $size <= $this->chunkSize()
            ? $this->simpleUpload($parentId, $name, $localFile, $replaceId)
            : $this->uploadInChunks($parentId, $name, $localFile, $size, $replaceId);
        $this->forgetParentOf($path);

        return self::storageItem($path, $item);
    }

    /**
     * Creates a folder and its missing parents, or returns the folder already at the path.
     */
    public function makeFolder(string $path): StorageItem
    {
        return self::storageItem($path, $this->ensureFolder($path));
    }

    /**
     * Deletes a file for good.
     */
    public function delete(string $path): void
    {
        $item = $this->freshItemAt($path);
        if ($item->isFolder()) {
            throw self::notFound();
        }

        $this->deleteItem($item->id());
        $this->forgetParentOf($path);
    }

    /**
     * Deletes a folder and everything inside it for good; the drive root cannot be deleted.
     */
    public function deleteFolder(string $path): void
    {
        if ($path === '') {
            throw new InvalidArgumentException('The drive root cannot be deleted.');
        }

        $item = $this->freshItemAt($path);
        if (!$item->isFolder()) {
            throw self::notFound();
        }

        $this->deleteItem($item->id());
        $this->forgetParentOf($path);
    }

    /**
     * Moves a file or folder to the service's trash; the drive root cannot be trashed.
     */
    public function trash(string $path): void
    {
        $this->trashItem($this->freshItemAt($path)->id());
        $this->forgetParentOf($path);
    }

    /**
     * Moves or renames a file or folder; the target name must be free.
     */
    public function move(string $from, string $to): StorageItem
    {
        $item              = $this->freshItemAt($from);
        [$parentId, $name] = $this->freeTarget($to);
        $moved             = $this->moveItem($item->id(), $parentId, $name);
        $this->forgetParentOf($from);
        $this->forgetParentOf($to);

        return self::storageItem($to, $moved);
    }

    /**
     * Copies a file or folder; the target name must be free.
     */
    public function copy(string $from, string $to): StorageItem
    {
        $item              = $this->itemAt($from);
        [$parentId, $name] = $this->freeTarget($to);
        $copy              = $this->copyItem($item, $parentId, $name);
        $this->forgetParentOf($to);

        return self::storageItem($to, $copy);
    }

    /**
     * Opens a resumable upload of a $size-byte file at the path, replacing a file of the same name and creating missing parent folders.
     */
    public function startUpload(string $path, int $size = 0): UploadSession
    {
        if ($size <= 0) {
            throw new InvalidArgumentException('A cloud upload needs the file size.');
        }

        [$parentId, $name] = $this->newParentAndName($path);
        $sessionId         = $this->openSession($parentId, $name, $size, $this->replaceableId($parentId, $name));

        return new UploadSession($path, $this->sealedSession($sessionId), $this->chunkSize(), [], 0, $size);
    }

    /**
     * Sends the next chunk; the part ID is the file ID after the last chunk.
     */
    public function uploadPart(UploadSession $session, string $bytes): UploadSession
    {
        $item = $this->sendChunk($this->openedSession($session->uploadId()), $bytes, $session->sent(), $session->total());

        return $session->withPart($session->nextPartNumber(), $item === null ? '' : $item->id(), \strlen($bytes));
    }

    /**
     * Returns the uploaded file once every byte is sent.
     */
    public function finishUpload(UploadSession $session): StorageItem
    {
        $this->forgetParentOf($session->path());
        $item = $session->sent() < $session->total() ? null : $this->stat($session->path());

        return $item ?? throw new StorageException(self::UNFINISHED);
    }

    /**
     * Cancels a resumable upload.
     */
    public function abortUpload(UploadSession $session): void
    {
        $this->closeSession($this->openedSession($session->uploadId()));
    }

    /**
     * Checks that the drive's root folder can be listed; forgets older answers first, since the account may have changed.
     */
    public function test(): void
    {
        $this->refresh();
        $this->paths()->freshChildren($this->paths()->rootId());
    }

    /**
     * Returns the ID of the drive's root folder (the start folder, or the service's main root).
     */
    abstract protected function rootId(): string;

    /**
     * Returns the size of upload chunks; files up to this size go up in one request.
     */
    abstract protected function chunkSize(): int;

    /**
     * Returns every item of a folder, all pages.
     *
     * @return CloudItem[]
     */
    abstract protected function listChildren(string $folderId): array;

    /**
     * Downloads a file, or the [offset, length] range of it, into a local file and returns the final answer.
     */
    abstract protected function downloadTo(string $id, ?array $range, string $localFile): HttpResponse;

    /**
     * Creates a folder.
     */
    abstract protected function createFolder(string $parentId, string $name): CloudItem;

    /**
     * Moves an item to the service's trash.
     */
    abstract protected function trashItem(string $id): void;

    /**
     * Deletes an item for good (a folder with everything inside it).
     */
    abstract protected function deleteItem(string $id): void;

    /**
     * Moves and renames an item.
     */
    abstract protected function moveItem(string $id, string $newParentId, string $newName): CloudItem;

    /**
     * Copies an item (a folder with everything inside it).
     */
    abstract protected function copyItem(CloudItem $item, string $newParentId, string $newName): CloudItem;

    /**
     * Uploads a small local file in one request; $replaceId names a file whose content it replaces.
     */
    abstract protected function simpleUpload(string $parentId, string $name, string $localFile, ?string $replaceId): CloudItem;

    /**
     * Opens a resumable upload of $size bytes and returns its session ID; $replaceId names a file to replace.
     */
    abstract protected function openSession(string $parentId, string $name, int $size, ?string $replaceId): string;

    /**
     * Sends the chunk at $offset of a $total-byte upload; returns the file after the last chunk, else null.
     */
    abstract protected function sendChunk(string $sessionId, string $bytes, int $offset, int $total): ?CloudItem;

    /**
     * Cancels a resumable upload.
     */
    abstract protected function closeSession(string $sessionId): void;

    /**
     * Returns the top start folders the admin can pick, each ['id' => ..., 'name' => ...] (plus 'driveId' when needed).
     */
    abstract protected function rootChoices(): array;

    /**
     * Returns the answer when it is a success; otherwise throws a short, safe message.
     */
    protected static function ok(HttpResponse $response): HttpResponse
    {
        if ($response->isOk()) {
            return $response;
        }

        if ($response->status() === self::NOT_FOUND) {
            throw self::notFound();
        }

        throw new StorageException(\sprintf('The cloud service answered with an error (HTTP %d).', $response->status()), $response->status());
    }

    /**
     * Returns the decoded JSON body of a successful answer.
     */
    protected static function json(HttpResponse $response): array
    {
        $data = json_decode(self::ok($response)->body(), true);
        if (!\is_array($data)) {
            throw new StorageException('The cloud service sent an answer that could not be read.');
        }

        return $data;
    }

    /**
     * Returns the data as a JSON request body.
     */
    protected static function jsonBody(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Returns the Range header of an [offset, length] range, or no header for the whole file.
     */
    protected static function rangeHeader(?array $range): array
    {
        return $range === null ? [] : ['Range' => 'bytes=' . $range[0] . '-' . ($range[0] + $range[1] - 1)];
    }

    /**
     * Returns the error for a missing file or folder.
     */
    protected static function notFound(): StorageException
    {
        return new StorageException('The file or folder was not found.', self::NOT_FOUND);
    }

    /**
     * Returns the path resolver of this request.
     */
    protected function paths(): PathResolver
    {
        return $this->paths ??= new PathResolver(fn (string $folderId): array => $this->listChildren($folderId), $this->rootId(), $this->cache);
    }

    /**
     * Returns an ID that takes requests to find, from the cache when it is there.
     *
     * @param callable(): string $find
     */
    protected function cachedId(string $name, callable $find): string
    {
        return $this->cache === null ? $find() : $this->cache->id($name, $find);
    }

    /**
     * Returns the session ID as kept in the upload state: sealed when there is a box.
     */
    private function sealedSession(string $sessionId): string
    {
        return $this->sessionBox === null ? $sessionId : $this->sessionBox->sealString($sessionId);
    }

    /**
     * Returns the plain session ID from the upload state.
     */
    private function openedSession(string $kept): string
    {
        return $this->sessionBox === null ? $kept : $this->sessionBox->openString($kept);
    }

    /**
     * Sends a file in chunks through a resumable upload, and cancels the upload when a chunk fails.
     */
    private function uploadInChunks(string $parentId, string $name, string $localFile, int $size, ?string $replaceId): CloudItem
    {
        $sessionId = $this->openSession($parentId, $name, $size, $replaceId);
        $handle    = fopen($localFile, 'rb');
        if ($handle === false) {
            throw new StorageException('The file to upload could not be read.');
        }

        try {
            $item = null;
            for ($offset = 0; $offset < $size; $offset += \strlen($bytes)) {
                $bytes = (string) fread($handle, $this->chunkSize());
                $item  = $this->sendChunk($sessionId, $bytes, $offset, $size);
            }

            return $item ?? throw new StorageException(self::UNFINISHED);
        } catch (Throwable $e) {
            $this->closeQuietly($sessionId);

            throw $e;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Cancels an upload after a failure; a failing cancel must not hide the first error.
     */
    private function closeQuietly(string $sessionId): void
    {
        try {
            $this->closeSession($sessionId);
        } catch (StorageException $e) {
            return;
        }
    }

    /**
     * Returns the parent folder ID and the name of a path below the root.
     *
     * @return array{0: string, 1: string}
     */
    private function parentAndName(string $path): array
    {
        [$parent, $name] = self::split($path);

        return [$this->folderId($parent), $name];
    }

    /**
     * Returns the parent folder ID and the name of a path to create, creating missing parent folders like paths on S3.
     *
     * @return array{0: string, 1: string}
     */
    private function newParentAndName(string $path): array
    {
        [$parent, $name] = self::split($path);

        return [$parent === '' ? $this->paths()->rootId() : $this->ensureFolder($parent)->id(), $name];
    }

    /**
     * Returns the folder at the path, creating it and its missing parents; throws when a file holds one of the names.
     */
    private function ensureFolder(string $path): CloudItem
    {
        [$parentId, $name] = $this->newParentAndName($path);
        $existing          = $this->paths()->children($parentId)[$name] ?? $this->paths()->freshChildren($parentId)[$name] ?? null;
        if ($existing !== null) {
            return $existing->isFolder() ? $existing : throw new StorageException('A file with this name already exists.');
        }

        $folder = $this->createFolder($parentId, $name);
        $this->forgetParentOf($path);

        return $folder;
    }

    /**
     * Splits a path below the root into its parent path ('' for the root) and its name.
     *
     * @return array{0: string, 1: string}
     */
    private static function split(string $path): array
    {
        if ($path === '') {
            throw new InvalidArgumentException('The drive root cannot be changed.');
        }

        $slash = strrpos($path, self::SEPARATOR);

        return $slash === false ? ['', $path] : [substr($path, 0, $slash), substr($path, $slash + 1)];
    }

    /**
     * Returns the parent ID and name of a move or copy target, or throws when its name is taken.
     *
     * @return array{0: string, 1: string}
     */
    private function freeTarget(string $path): array
    {
        [$parentId, $name] = $this->parentAndName($path);
        if (isset($this->paths()->freshChildren($parentId)[$name])) {
            throw new StorageException('An item with this name already exists.');
        }

        return [$parentId, $name];
    }

    /**
     * Returns the ID of the file with this name that an upload replaces, or null; a folder there makes the upload fail.
     */
    private function replaceableId(string $parentId, string $name): ?string
    {
        $existing = $this->paths()->freshChildren($parentId)[$name] ?? null;
        if ($existing !== null && $existing->isFolder()) {
            throw new StorageException('A folder with this name already exists.');
        }

        return $existing?->id();
    }

    /**
     * Returns the ID of the folder at the path, or throws not found.
     */
    private function folderId(string $path): string
    {
        if ($path === '') {
            return $this->paths()->rootId();
        }

        $item = $this->itemAt($path);
        if (!$item->isFolder()) {
            throw self::notFound();
        }

        return $item->id();
    }

    /**
     * Returns the ID of the file at the path, or throws not found.
     */
    private function fileId(string $path): string
    {
        $item = $this->itemAt($path);
        if ($item->isFolder()) {
            throw self::notFound();
        }

        return $item->id();
    }

    /**
     * Returns the item at a path below the root, or throws not found.
     */
    private function itemAt(string $path): CloudItem
    {
        if ($path === '') {
            throw new InvalidArgumentException('The drive root cannot be changed.');
        }

        return $this->paths()->itemOf($path) ?? throw self::notFound();
    }

    /**
     * Returns the item at a path below the root as the service has it now, or throws not found; a change must never hit an old ID.
     */
    private function freshItemAt(string $path): CloudItem
    {
        [$parentId, $name] = $this->parentAndName($path);

        return $this->paths()->freshChildren($parentId)[$name] ?? throw self::notFound();
    }

    /**
     * Drops the cached listing of the folder that holds the path.
     */
    private function forgetParentOf(string $path): void
    {
        $slash = strrpos($path, self::SEPARATOR);
        $this->paths()->forget($slash === false ? '' : substr($path, 0, $slash));
    }

    /**
     * Tells whether a Content-Range answer holds exactly the asked range (shorter only at the end of the file).
     */
    private static function isAskedRange(string $header, int $offset, int $length, string $localFile): bool
    {
        if (!preg_match(self::CONTENT_RANGE, $header, $m) || (int) $m[1] !== $offset) {
            return false;
        }

        $end      = (int) $m[2];
        $lastByte = $offset + $length                     - 1;
        $atEnd    = $m[3] !== '*' && $end === (int) $m[3] - 1;
        clearstatcache(true, $localFile);

        return ($end === $lastByte || ($atEnd && $end < $lastByte)) && filesize($localFile) === $end - $offset + 1;
    }

    /**
     * Keeps only [offset, offset + length) of a whole downloaded file (less at the end of the file).
     */
    private static function cutRange(string $localFile, int $offset, int $length): void
    {
        clearstatcache(true, $localFile);
        $size = (int) filesize($localFile);
        if ($offset >= $size) {
            throw new StorageException(self::WRONG_PART);
        }

        $cut = $localFile . '.cut';
        $in  = fopen($localFile, 'rb');
        $out = fopen($cut, 'wb');
        if ($in === false || $out === false) {
            throw new StorageException('The downloaded file could not be read.');
        }

        $copied = stream_copy_to_stream($in, $out, min($length, $size - $offset), $offset);
        fclose($in);
        fclose($out);
        if ($copied !== min($length, $size - $offset) || !rename($cut, $localFile)) {
            @unlink($cut);

            throw new StorageException('The downloaded file could not be read.');
        }
    }

    /**
     * Returns a storage item for an item at a path.
     */
    private static function storageItem(string $path, CloudItem $item): StorageItem
    {
        return new StorageItem($path, $item->isFolder(), $item->size(), $item->modified(), $item->mime(), $item->locked());
    }

    /**
     * Joins a folder path and a name.
     */
    private static function join(string $folder, string $name): string
    {
        return $folder === '' ? $name : $folder . self::SEPARATOR . $name;
    }
}
