<?php

namespace BitApps\FM\Drive\Storage;

\defined('ABSPATH') || exit();

/**
 * The state of an upload in parts, small enough to keep between requests.
 */
final class UploadSession
{
    private string $path;

    private string $uploadId;

    private int $partSize;

    /**
     * @var array<int, string> part number => part id (ETag)
     */
    private array $parts;

    private int $sent;

    private int $total;

    /**
     * Keeps the upload state; $total is the file size in bytes (0 when the storage does not need it).
     */
    public function __construct(string $path, string $uploadId, int $partSize, array $parts = [], int $sent = 0, int $total = 0)
    {
        $this->total    = $total;
        $this->path     = $path;
        $this->uploadId = $uploadId;
        $this->partSize = $partSize;
        $this->parts    = $parts;
        $this->sent     = $sent;
    }

    /**
     * Rebuilds a session from toArray() output.
     */
    public static function fromArray(array $data): self
    {
        $parts = [];
        foreach ((array) ($data['parts'] ?? []) as $number => $etag) {
            $parts[(int) $number] = (string) $etag;
        }

        return new self((string) $data['path'], (string) $data['uploadId'], (int) $data['partSize'], $parts, (int) ($data['sent'] ?? 0), (int) ($data['total'] ?? 0));
    }

    /**
     * Returns the state as a plain array.
     */
    public function toArray(): array
    {
        return ['path' => $this->path, 'uploadId' => $this->uploadId, 'partSize' => $this->partSize, 'parts' => $this->parts, 'sent' => $this->sent, 'total' => $this->total];
    }

    /**
     * Returns a copy with one more uploaded part.
     */
    public function withPart(int $number, string $etag, int $length): self
    {
        $copy                 = clone $this;
        $copy->parts[$number] = $etag;
        $copy->sent += $length;

        return $copy;
    }

    /**
     * Returns the target path on the drive.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Returns the service's id for this upload.
     */
    public function uploadId(): string
    {
        return $this->uploadId;
    }

    /**
     * Returns the size of each part except the last one.
     */
    public function partSize(): int
    {
        return $this->partSize;
    }

    /**
     * Returns the uploaded parts, part number => part id.
     *
     * @return array<int, string>
     */
    public function parts(): array
    {
        return $this->parts;
    }

    /**
     * Returns the number of bytes sent so far.
     */
    public function sent(): int
    {
        return $this->sent;
    }

    /**
     * Returns the file size in bytes, or 0 when the storage does not need it.
     */
    public function total(): int
    {
        return $this->total;
    }

    /**
     * Returns the number the next part gets.
     */
    public function nextPartNumber(): int
    {
        return \count($this->parts) + 1;
    }
}
