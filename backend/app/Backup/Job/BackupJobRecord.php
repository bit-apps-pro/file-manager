<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Backup\BackupId;

\defined('ABSPATH') || exit();

/**
 * What the site knows about its backup job: status, phase, progress and times; immutable.
 */
final class BackupJobRecord implements BackgroundJob
{
    public const RUNNING = 'running';

    public const COMPLETE = 'complete';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const STALLED = 'stalled';

    public const SCAN = 'scan';

    public const DATABASE = 'database';

    public const FILES = 'files';

    public const MANIFEST = 'manifest';

    public const DONE = 'done';

    private string $id;

    private int $driveId;

    private string $status;

    private string $phase;

    private int $bytesDone;

    private int $bytesTotal;

    private int $warningCount;

    private string $message;

    private int $startedAt;

    private int $updatedAt;

    private int $tick;

    private int $startedBy;

    /**
     * Keeps the job facts.
     */
    public function __construct(string $id, int $driveId, string $status, string $phase, int $bytesDone, int $bytesTotal, int $warningCount, string $message, int $startedAt, int $updatedAt, int $tick = 0, int $startedBy = 0)
    {
        $this->id           = $id;
        $this->driveId      = $driveId;
        $this->status       = $status;
        $this->phase        = $phase;
        $this->bytesDone    = $bytesDone;
        $this->bytesTotal   = $bytesTotal;
        $this->warningCount = $warningCount;
        $this->message      = $message;
        $this->startedAt    = $startedAt;
        $this->updatedAt    = $updatedAt;
        $this->tick         = $tick;
        $this->startedBy    = $startedBy;
    }

    /**
     * Returns the record of a job that starts now: running, in the scan phase, nothing done yet.
     */
    public static function started(string $id, int $driveId, int $now, int $startedBy = 0): self
    {
        return new self($id, $driveId, self::RUNNING, self::SCAN, 0, 0, 0, '', $now, $now, 0, $startedBy);
    }

    /**
     * Rebuilds a record from toArray() output, or returns null when the data is not a valid record.
     *
     * @param mixed $data
     */
    public static function fromArray($data): ?self
    {
        if (!\is_array($data) || !BackupId::isValid((string) ($data['id'] ?? ''))) {
            return null;
        }

        return new self(
            $data['id'],
            (int) ($data['driveId'] ?? 0),
            (string) ($data['status'] ?? self::FAILED),
            (string) ($data['phase'] ?? self::SCAN),
            (int) ($data['bytesDone'] ?? 0),
            (int) ($data['bytesTotal'] ?? 0),
            (int) ($data['warningCount'] ?? 0),
            (string) ($data['message'] ?? ''),
            (int) ($data['startedAt'] ?? 0),
            (int) ($data['updatedAt'] ?? 0),
            (int) ($data['tick'] ?? 0),
            (int) ($data['startedBy'] ?? 0)
        );
    }

    /**
     * Returns every field, for storage.
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * Returns the fields a screen or ability may show.
     */
    public function toPublicArray(): array
    {
        return [
            'id'           => $this->id,
            'driveId'      => $this->driveId,
            'status'       => $this->status,
            'phase'        => $this->phase,
            'percent'      => JobPercent::of($this->status === self::COMPLETE, $this->bytesDone, $this->bytesTotal),
            'warningCount' => $this->warningCount,
            'message'      => $this->message,
            'startedAt'    => $this->startedAt,
            'updatedAt'    => $this->updatedAt,
        ];
    }

    /**
     * Returns a copy with new progress.
     */
    public function withProgress(string $phase, int $bytesDone, int $bytesTotal, int $warningCount): self
    {
        $copy               = clone $this;
        $copy->phase        = $phase;
        $copy->bytesDone    = $bytesDone;
        $copy->bytesTotal   = $bytesTotal;
        $copy->warningCount = $warningCount;

        return $copy;
    }

    /**
     * Returns a copy with a new status and message.
     */
    public function withStatus(string $status, string $message = ''): self
    {
        $copy          = clone $this;
        $copy->status  = $status;
        $copy->message = $message;

        return $copy;
    }

    /**
     * Returns a copy changed at this time by this run.
     */
    public function touched(int $updatedAt, int $tick): self
    {
        $copy            = clone $this;
        $copy->updatedAt = $updatedAt;
        $copy->tick      = $tick;

        return $copy;
    }

    /**
     * Tells whether the job is still running.
     */
    public function isRunning(): bool
    {
        return $this->status === self::RUNNING;
    }

    /**
     * Returns the kind of job.
     */
    public function kind(): string
    {
        return BackgroundJob::BACKUP;
    }

    /**
     * Returns the backup ID.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the drive ID.
     */
    public function driveId(): int
    {
        return $this->driveId;
    }

    /**
     * Returns the status.
     */
    public function status(): string
    {
        return $this->status;
    }

    /**
     * Returns the phase.
     */
    public function phase(): string
    {
        return $this->phase;
    }

    /**
     * Returns the expected bytes of the whole backup.
     */
    public function bytesTotal(): int
    {
        return $this->bytesTotal;
    }

    /**
     * Returns the number of warnings so far.
     */
    public function warningCount(): int
    {
        return $this->warningCount;
    }

    /**
     * Returns the message for the admin ('' when there is none).
     */
    public function message(): string
    {
        return $this->message;
    }

    /**
     * Returns when the job last changed (Unix time).
     */
    public function updatedAt(): int
    {
        return $this->updatedAt;
    }

    /**
     * Returns the ID of the user who started the job (0 when unknown).
     */
    public function startedBy(): int
    {
        return $this->startedBy;
    }

    /**
     * Returns how many runs worked on the job.
     */
    public function tick(): int
    {
        return $this->tick;
    }
}
