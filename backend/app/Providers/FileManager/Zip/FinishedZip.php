<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * A finished zip opened for download: the job stays locked until close(), so cleanup cannot delete it mid-download.
 */
final class FinishedZip
{
    private ResumableZipWriter $writer;

    private ZipJobRecord $record;

    /**
     * Takes the locked writer of a finished job and the job's record.
     */
    public function __construct(ResumableZipWriter $writer, ZipJobRecord $record)
    {
        $this->writer = $writer;
        $this->record = $record;
    }

    /**
     * Returns the absolute path of the zip file; never show it to the user.
     */
    public function path(): string
    {
        return $this->writer->zipPath();
    }

    /**
     * Returns the file name the zip is offered under.
     */
    public function fileName(): string
    {
        return $this->record->zipName();
    }

    /**
     * Returns a strong ETag: a finished zip never changes and every job has a new random ID.
     */
    public function etag(): string
    {
        return '"' . $this->record->id() . '"';
    }

    /**
     * Releases the job lock.
     */
    public function close(): void
    {
        $this->writer->close();
    }
}
