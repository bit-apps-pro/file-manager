<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Drive\Storage\UploadSession;
use Throwable;

/**
 * A drive kept in an array (path => content, or null for a folder), counting calls, for tests.
 */
final class InMemoryStorage implements Storage
{
    /**
     * @var array<string, null|string>
     */
    public array $items = [];

    /**
     * @var array<string, int>
     */
    public array $calls = [];

    public ?StorageException $listError = null;

    public ?Throwable $uploadPartError = null;

    public ?StorageException $startUploadError = null;

    public ?StorageException $downloadRangeError = null;

    /**
     * @var null|callable(): void runs once, at the next downloadRange()
     */
    public $onDownloadRange;

    /**
     * @var null|callable called once when the next upload starts
     */
    public $onStartUpload;

    public ?string $linkBase = null;

    /**
     * @var array<string, string> drive path => local file the content was read from
     */
    public array $writtenFrom = [];

    public int $uploadPartSize = 1;

    /**
     * @var string[] bytes of every uploaded part, in order
     */
    public array $partsSent = [];

    public int $statSizeShift = 0;

    /**
     * @var string[] paths listed as locked (no read, no write)
     */
    public array $locked = [];

    /**
     * @var int[] the sizes startUpload() was given
     */
    public array $startedSizes = [];

    /**
     * @var array<string, string> upload id => bytes received so far
     */
    private array $uploads = [];

    /**
     * Starts with the given items; folders are created for every parent.
     */
    public function __construct(array $items = [])
    {
        foreach ($items as $path => $content) {
            $this->put($path, $content);
        }
    }

    /**
     * Lists the direct children of a folder.
     */
    public function list(string $folder): array
    {
        $this->count('list');
        if ($this->listError !== null) {
            throw $this->listError;
        }

        $items = [];
        foreach ($this->items as $path => $content) {
            if ($path !== '' && $this->parent($path) === $folder) {
                $items[] = $this->item($path);
            }
        }

        return $items;
    }

    /**
     * Returns one item or null.
     */
    public function stat(string $path): ?StorageItem
    {
        $this->count('stat');

        if (!\array_key_exists($path, $this->items)) {
            return null;
        }

        $item = $this->item($path);

        return $this->statSizeShift === 0 || $item->isFolder() ? $item : new StorageItem($path, false, $item->size() + $this->statSizeShift, $item->modified());
    }

    /**
     * Writes a file's content into a local file.
     */
    public function download(string $path, string $localFile): void
    {
        $this->count('download');
        file_put_contents($localFile, (string) $this->items[$path]);
    }

    /**
     * Writes one byte range of a file into a local file.
     */
    public function downloadRange(string $path, int $offset, int $length, string $localFile): void
    {
        $this->count('downloadRange');
        if ($this->onDownloadRange !== null) {
            $action                = $this->onDownloadRange;
            $this->onDownloadRange = null;
            $action();
        }
        if ($this->downloadRangeError !== null) {
            $error                    = $this->downloadRangeError;
            $this->downloadRangeError = null;

            throw $error;
        }
        file_put_contents($localFile, substr((string) $this->items[$path], $offset, $length));
    }

    /**
     * Gives a link under $linkBase, or none when it is not set.
     */
    public function temporaryLink(string $path, int $seconds): ?string
    {
        $this->count('temporaryLink');

        return $this->linkBase === null ? null : $this->linkBase . $path;
    }

    /**
     * Stores a local file's content.
     */
    public function write(string $path, string $localFile): StorageItem
    {
        $this->count('write');
        $this->writtenFrom[$path] = $localFile;
        $this->put($path, (string) file_get_contents($localFile));

        return $this->item($path);
    }

    /**
     * Creates a folder.
     */
    public function makeFolder(string $path): StorageItem
    {
        $this->count('makeFolder');
        $this->put($path, null);

        return $this->item($path);
    }

    /**
     * Deletes a file.
     */
    public function delete(string $path): void
    {
        $this->count('delete');
        unset($this->items[$path]);
    }

    /**
     * Deletes a folder and its content.
     */
    public function deleteFolder(string $path): void
    {
        $this->count('deleteFolder');
        foreach (array_keys($this->items) as $key) {
            if ($key === $path || strpos($key, $path . '/') === 0) {
                unset($this->items[$key]);
            }
        }
    }

    /**
     * Moves a file or folder to the trash, which here removes it.
     */
    public function trash(string $path): void
    {
        $this->count('trash');
        foreach (array_keys($this->items) as $key) {
            if ($key === $path || strpos($key, $path . '/') === 0) {
                unset($this->items[$key]);
            }
        }
    }

    /**
     * Moves a file or folder.
     */
    public function move(string $from, string $to): StorageItem
    {
        $this->count('move');
        $this->copyTree($from, $to);
        $this->deleteFolder($from);

        return $this->item($to);
    }

    /**
     * Copies a file or folder.
     */
    public function copy(string $from, string $to): StorageItem
    {
        $this->count('copy');
        $this->copyTree($from, $to);

        return $this->item($to);
    }

    /**
     * Starts an upload in parts kept in memory.
     */
    public function startUpload(string $path, int $size = 0): UploadSession
    {
        $this->count('startUpload');
        $this->startedSizes[] = $size;
        if ($this->onStartUpload !== null) {
            $action              = $this->onStartUpload;
            $this->onStartUpload = null;
            $action();
        }
        if ($this->startUploadError !== null) {
            throw $this->startUploadError;
        }

        $id                 = 'mem-' . \count($this->uploads);
        $this->uploads[$id] = '';

        return new UploadSession($path, $id, $this->uploadPartSize, [], 0, $size);
    }

    /**
     * Keeps one more part.
     */
    public function uploadPart(UploadSession $session, string $bytes): UploadSession
    {
        $this->count('uploadPart');
        if ($this->uploadPartError !== null) {
            throw $this->uploadPartError;
        }

        $this->partsSent[]                     = $bytes;
        $this->uploads[$session->uploadId()] .= $bytes;

        return $session->withPart($session->nextPartNumber(), 'etag', \strlen($bytes));
    }

    /**
     * Stores the joined parts as the file.
     */
    public function finishUpload(UploadSession $session): StorageItem
    {
        $this->count('finishUpload');
        $this->put($session->path(), $this->uploads[$session->uploadId()]);
        unset($this->uploads[$session->uploadId()]);

        return $this->item($session->path());
    }

    /**
     * Drops the parts of an upload.
     */
    public function abortUpload(UploadSession $session): void
    {
        $this->count('abortUpload');
        unset($this->uploads[$session->uploadId()]);
    }

    /**
     * Always works.
     */
    public function test(): void
    {
    }

    /**
     * Adds a file (and its missing folders) without counting a call.
     */
    public function add(string $path, string $content): void
    {
        $this->put($path, $content);
    }

    /**
     * Returns how often a method was called.
     */
    public function callCount(string $method): int
    {
        return $this->calls[$method] ?? 0;
    }

    private function put(string $path, ?string $content): void
    {
        $parent = $this->parent($path);
        if ($parent !== '' && !\array_key_exists($parent, $this->items)) {
            $this->put($parent, null);
        }

        $this->items[$path] = $content;
    }

    private function copyTree(string $from, string $to): void
    {
        foreach ($this->items as $key => $content) {
            if ($key === $from || strpos($key, $from . '/') === 0) {
                $this->put($to . substr($key, \strlen($from)), $content);
            }
        }
    }

    private function item(string $path): StorageItem
    {
        $content = $this->items[$path];

        return new StorageItem($path, $content === null, $content === null ? 0 : \strlen($content), 1797760800, '', \in_array($path, $this->locked, true));
    }

    private function parent(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? '' : substr($path, 0, $slash);
    }

    private function count(string $method): void
    {
        $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
    }
}
