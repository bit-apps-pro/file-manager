<?php

namespace BitApps\FM\Drive\S3;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Drive\Storage\UploadSession;
use InvalidArgumentException;
use Throwable;

/**
 * A drive on an S3-compatible bucket: folders are key prefixes ending in '/', big files go up in parts.
 */
final class S3Storage implements Storage
{
    public const PART_SIZE = 8 * 1024 * 1024;

    public const MAX_COPY_BYTES = 5 * 1024 * 1024 * 1024;

    public const MAX_FOLDER_MOVE_OBJECTS = 1000;

    private const DELETE_BATCH = 1000;

    private const SEPARATOR = '/';

    private const LINK_SCHEME = 'https';

    private const MAX_LINK_SECONDS = 3600;

    private S3Client $client;

    private S3Config $config;

    private int $partSize;

    /**
     * Uses the client and config; $partSize is the size of each uploaded part.
     */
    public function __construct(S3Client $client, S3Config $config, int $partSize = self::PART_SIZE)
    {
        $this->client   = $client;
        $this->config   = $config;
        $this->partSize = $partSize;
    }

    /**
     * Returns the files and sub-folders directly inside a folder, following every listing page.
     */
    public function list(string $folder): array
    {
        $prefix = $this->key($folder, true);
        $items  = [];
        $token  = null;
        do {
            $page = $this->client->listObjects($prefix, self::SEPARATOR, $token);
            foreach ($page['objects'] as $object) {
                if (substr($object['key'], -1) !== self::SEPARATOR) {
                    $items[] = new StorageItem($this->path($object['key']), false, $object['size'], $object['modified']);
                }
            }

            foreach ($page['prefixes'] as $sub) {
                $items[] = new StorageItem($this->path(rtrim($sub, self::SEPARATOR)), true);
            }

            $token = $page['next'];
        } while ($token !== null);

        return $items;
    }

    /**
     * Returns the file or folder at the path; a folder exists when it has a marker or anything inside it.
     */
    public function stat(string $path): ?StorageItem
    {
        if ($path === '') {
            return new StorageItem('', true);
        }

        $head = $this->client->headObject($this->key($path));
        if ($head !== null) {
            return new StorageItem($path, false, $head['size'], $head['modified'], $head['type']);
        }

        $inside = $this->client->listObjects($this->key($path, true), self::SEPARATOR, null, 1);

        return $inside['objects'] !== [] || $inside['prefixes'] !== [] ? new StorageItem($path, true) : null;
    }

    /**
     * Downloads a file into a local file.
     */
    public function download(string $path, string $localFile): void
    {
        $this->client->getObjectToFile($this->key($path), $localFile);
    }

    /**
     * Downloads one byte range of an object with an HTTP Range request.
     */
    public function downloadRange(string $path, int $offset, int $length, string $localFile): void
    {
        if ($offset < 0 || $length < 1) {
            throw new InvalidArgumentException('A download range needs a start of 0 or more and a length of 1 or more.');
        }

        $this->client->getObjectToFile($this->key($path), $localFile, 'bytes=' . $offset . '-' . ($offset + $length - 1));
    }

    /**
     * Returns a presigned download link (at most one hour), or null for an endpoint that is not https, which the browser may not reach.
     */
    public function temporaryLink(string $path, int $seconds): ?string
    {
        if (wp_parse_url($this->config->endpoint(), PHP_URL_SCHEME) !== self::LINK_SCHEME) {
            return null;
        }

        $disposition = "attachment; filename*=UTF-8''" . rawurlencode(basename($path));

        return $this->client->presignedGet($this->key($path), max(1, min($seconds, self::MAX_LINK_SECONDS)), ['response-content-disposition' => $disposition]);
    }

    /**
     * Uploads a local file in one request, or in parts when it is bigger than one part; failed parts are aborted.
     */
    public function write(string $path, string $localFile): StorageItem
    {
        $size = (int) filesize($localFile);
        if ($size <= $this->partSize) {
            $this->client->putObject($this->key($path), (string) file_get_contents($localFile));

            return new StorageItem($path, false, $size, time());
        }

        $session = $this->startUpload($path);
        $handle  = fopen($localFile, 'rb');

        try {
            while (!feof($handle) && ($bytes = fread($handle, $this->partSize)) !== '') {
                $session = $this->uploadPart($session, (string) $bytes);
            }

            return $this->finishUpload($session);
        } catch (Throwable $e) {
            $this->abortQuietly($session);

            throw $e;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Creates a folder as an empty marker object.
     */
    public function makeFolder(string $path): StorageItem
    {
        $this->client->putObject($this->key($path, true), '');

        return new StorageItem($path, true, 0, time());
    }

    /**
     * Deletes a file.
     */
    public function delete(string $path): void
    {
        $this->client->deleteObject($this->key($path));
    }

    /**
     * Deletes a file or folder for good; S3 has no trash.
     */
    public function trash(string $path): void
    {
        $item = $this->stat($path);
        if ($item !== null && $item->isFolder()) {
            $this->deleteFolder($path);

            return;
        }

        $this->delete($path);
    }

    /**
     * Deletes every object under the folder, the marker included; the drive root cannot be deleted.
     */
    public function deleteFolder(string $path): void
    {
        if ($path === '') {
            throw new InvalidArgumentException('The drive root cannot be deleted.');
        }

        $keys = array_column($this->objectsUnder($this->key($path, true), PHP_INT_MAX), 'key');
        foreach (array_chunk($keys, self::DELETE_BATCH) as $batch) {
            $this->client->deleteObjects($batch);
        }
    }

    /**
     * Moves a file or folder by copying it, then deleting the source.
     */
    public function move(string $from, string $to): StorageItem
    {
        $item = $this->copy($from, $to);
        $item->isFolder() ? $this->deleteFolder($from) : $this->delete($from);

        return $item;
    }

    /**
     * Copies a file (up to 5 GB) or a folder (up to 1000 objects, each up to 5 GB).
     */
    public function copy(string $from, string $to): StorageItem
    {
        $source = $this->stat($from);
        if ($source === null) {
            throw new StorageException('The file or folder was not found.', 404);
        }

        if (!$source->isFolder()) {
            self::assertCopyable($source->size());
            $this->client->copyObject($this->key($from), $this->key($to));

            return new StorageItem($to, false, $source->size(), time());
        }

        $fromPrefix = $this->key($from, true);
        $objects    = $this->objectsUnder($fromPrefix, self::MAX_FOLDER_MOVE_OBJECTS + 1);
        if (\count($objects) > self::MAX_FOLDER_MOVE_OBJECTS) {
            throw new StorageException('This folder has too many files to move or copy on this drive.');
        }

        foreach ($objects as $object) {
            self::assertCopyable($object['size']);
        }
        $toPrefix = $this->key($to, true);
        foreach ($objects as $object) {
            $this->client->copyObject($object['key'], $toPrefix . substr($object['key'], \strlen($fromPrefix)));
        }

        return new StorageItem($to, true, 0, time());
    }

    /**
     * Starts an upload in parts; S3 does not need the size.
     */
    public function startUpload(string $path, int $size = 0): UploadSession
    {
        return new UploadSession($path, $this->client->createMultipartUpload($this->key($path)), $this->partSize);
    }

    /**
     * Uploads the next part.
     */
    public function uploadPart(UploadSession $session, string $bytes): UploadSession
    {
        $number = $session->nextPartNumber();
        $etag   = $this->client->uploadPart($this->key($session->path()), $session->uploadId(), $number, $bytes);

        return $session->withPart($number, $etag, \strlen($bytes));
    }

    /**
     * Joins the uploaded parts into the final file.
     */
    public function finishUpload(UploadSession $session): StorageItem
    {
        $this->client->completeMultipartUpload($this->key($session->path()), $session->uploadId(), $session->parts());

        return new StorageItem($session->path(), false, $session->sent(), time());
    }

    /**
     * Cancels an upload in parts.
     */
    public function abortUpload(UploadSession $session): void
    {
        $this->client->abortMultipartUpload($this->key($session->path()), $session->uploadId());
    }

    /**
     * Lists one key of the drive's folder prefix to prove the bucket and keys work.
     */
    public function test(): void
    {
        $this->client->listObjects($this->config->prefix(), self::SEPARATOR, null, 1);
    }

    /**
     * Cancels an upload in parts as a best effort, so the error that caused the cancel is the one reported.
     */
    private function abortQuietly(UploadSession $session): void
    {
        try {
            $this->abortUpload($session);
        } catch (StorageException $e) {
            return;
        }
    }

    /**
     * Returns every object under a key prefix (all levels), stopping after $limit objects.
     *
     * @return array<int, array{key: string, size: int, modified: int}>
     */
    private function objectsUnder(string $prefix, int $limit): array
    {
        $pages = [];
        $count = 0;
        $token = null;
        do {
            $page    = $this->client->listObjects($prefix, '', $token);
            $pages[] = $page['objects'];
            $count += \count($page['objects']);
            $token = $page['next'];
        } while ($token !== null && $count < $limit);

        return \array_slice(array_merge(...$pages), 0, $limit);
    }

    /**
     * Returns the bucket key of a drive path (with a trailing '/' for a folder), or throws on an unsafe path.
     */
    private function key(string $path, bool $folder = false): string
    {
        if ($path !== '' && $path[0] === self::SEPARATOR) {
            throw new InvalidArgumentException('Drive paths must be relative.');
        }

        if (S3Config::hasDotSegment($path)) {
            throw new InvalidArgumentException('Drive paths must not contain . or .. parts.');
        }

        return $this->config->prefix() . $path . ($folder && $path !== '' ? self::SEPARATOR : '');
    }

    /**
     * Returns the drive path of a bucket key.
     */
    private function path(string $key): string
    {
        return (string) substr($key, \strlen($this->config->prefix()));
    }

    /**
     * Throws when a single object is too big for one S3 copy request.
     */
    private static function assertCopyable(int $size): void
    {
        if ($size > self::MAX_COPY_BYTES) {
            throw new StorageException('This file is too large to copy or move on this drive.');
        }
    }
}
