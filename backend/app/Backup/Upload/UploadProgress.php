<?php

namespace BitApps\FM\Backup\Upload;

\defined('ABSPATH') || exit();

/**
 * How far one resumable upload has come.
 */
final class UploadProgress
{
    private int $sent;

    private int $total;

    private bool $finished;

    private string $sha256;

    /**
     * Keeps the progress; the SHA-256 is empty until the upload is finished.
     */
    public function __construct(int $sent, int $total, bool $finished, string $sha256 = '')
    {
        $this->sent     = $sent;
        $this->total    = $total;
        $this->finished = $finished;
        $this->sha256   = $sha256;
    }

    /**
     * Returns the bytes sent so far.
     */
    public function sent(): int
    {
        return $this->sent;
    }

    /**
     * Returns the size of the local file.
     */
    public function total(): int
    {
        return $this->total;
    }

    /**
     * Tells whether the file is uploaded and checked.
     */
    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * Returns the SHA-256 of the uploaded bytes, or '' before the end.
     */
    public function sha256(): string
    {
        return $this->sha256;
    }
}
