<?php

namespace BitApps\FM\Drive\Storage;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\StorageException;

/**
 * File operations on one cloud drive; paths are relative to the drive root and use '/'.
 * Every method throws StorageException on a service error and InvalidArgumentException on an unsafe path.
 */
interface Storage
{
    /**
     * Returns the files and folders directly inside a folder.
     *
     * @return StorageItem[]
     */
    public function list(string $folder): array;

    /**
     * Returns the item at the path, or null when there is none.
     */
    public function stat(string $path): ?StorageItem;

    /**
     * Downloads a file into a local file.
     */
    public function download(string $path, string $localFile): void;

    /**
     * Downloads $length bytes of a file from $offset into a local file; throws InvalidArgumentException for an empty or negative range.
     */
    public function downloadRange(string $path, int $offset, int $length, string $localFile): void;

    /**
     * Returns a URL the browser can download the file from without the site, valid for $seconds, or null when the drive cannot give one.
     */
    public function temporaryLink(string $path, int $seconds): ?string;

    /**
     * Uploads a local file, in one request or in parts depending on its size.
     */
    public function write(string $path, string $localFile): StorageItem;

    /**
     * Creates a folder.
     */
    public function makeFolder(string $path): StorageItem;

    /**
     * Deletes a file.
     */
    public function delete(string $path): void;

    /**
     * Deletes a folder and everything inside it, for good.
     */
    public function deleteFolder(string $path): void;

    /**
     * Moves a file or folder to the service's trash; a service without a trash deletes it for good.
     */
    public function trash(string $path): void;

    /**
     * Moves or renames a file or folder.
     */
    public function move(string $from, string $to): StorageItem;

    /**
     * Copies a file or folder.
     */
    public function copy(string $from, string $to): StorageItem;

    /**
     * Starts an upload in parts of a file of $size bytes (cloud services need the size; S3 ignores it).
     */
    public function startUpload(string $path, int $size = 0): UploadSession;

    /**
     * Uploads the next part and returns the updated session.
     */
    public function uploadPart(UploadSession $session, string $bytes): UploadSession;

    /**
     * Joins the uploaded parts into the final file.
     */
    public function finishUpload(UploadSession $session): StorageItem;

    /**
     * Cancels an upload in parts and frees its parts.
     */
    public function abortUpload(UploadSession $session): void;

    /**
     * Checks that the drive can be listed.
     *
     * @throws StorageException
     */
    public function test(): void;
}
