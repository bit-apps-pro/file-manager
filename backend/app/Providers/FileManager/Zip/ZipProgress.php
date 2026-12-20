<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Progress of a zip job after a step.
 */
final class ZipProgress
{
    private int $bytesDone;

    private int $bytesTotal;

    private int $entriesDone;

    private int $entriesTotal;

    private bool $finished;

    /**
     * Holds the progress numbers.
     */
    public function __construct(int $bytesDone, int $bytesTotal, int $entriesDone, int $entriesTotal, bool $finished)
    {
        $this->bytesDone    = $bytesDone;
        $this->bytesTotal   = $bytesTotal;
        $this->entriesDone  = $entriesDone;
        $this->entriesTotal = $entriesTotal;
        $this->finished     = $finished;
    }

    /**
     * Returns the source bytes read so far.
     */
    public function bytesDone(): int
    {
        return $this->bytesDone;
    }

    /**
     * Returns the source bytes of all entries.
     */
    public function bytesTotal(): int
    {
        return $this->bytesTotal;
    }

    /**
     * Returns the number of entries fully written.
     */
    public function entriesDone(): int
    {
        return $this->entriesDone;
    }

    /**
     * Returns the number of entries in the job.
     */
    public function entriesTotal(): int
    {
        return $this->entriesTotal;
    }

    /**
     * Tells whether the zip is complete.
     */
    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * Returns the progress as an array, ready for a JSON response.
     */
    public function toArray(): array
    {
        return [
            'bytesDone'    => $this->bytesDone,
            'bytesTotal'   => $this->bytesTotal,
            'entriesDone'  => $this->entriesDone,
            'entriesTotal' => $this->entriesTotal,
            'finished'     => $this->finished,
        ];
    }
}
