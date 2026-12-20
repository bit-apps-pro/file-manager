<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\Job\BackgroundJob;
use BitApps\FM\Backup\Job\JobPercent;

\defined('ABSPATH') || exit();

/**
 * What the site knows about its restore job: status, phase, progress, the safety backup and times; immutable.
 */
final class RestoreJobRecord implements BackgroundJob
{
    public const RUNNING = 'running';

    public const WAITING = 'waiting';

    public const COMPLETE = 'complete';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const UNDONE = 'undone';

    public const STALLED = 'stalled';

    public const SAFETY = 'safety';

    public const FETCH = 'fetch';

    public const IMPORT = 'import';

    public const APPLY_FILES = 'apply_files';

    public const SWAP = 'swap';

    public const DECIDE = 'decide';

    public const KEEP = 'keep';

    public const UNDO = 'undo';

    public const DONE = 'done';

    private const FIELDS = [
        'id'             => '',
        'backupId'       => '',
        'driveId'        => 0,
        'status'         => self::FAILED,
        'phase'          => self::SAFETY,
        'bytesDone'      => 0,
        'bytesTotal'     => 0,
        'warningCount'   => 0,
        'message'        => '',
        'safetyBackupId' => '',
        'startedAt'      => 0,
        'updatedAt'      => 0,
        'tick'           => 0,
    ];

    private const PUBLIC_FIELDS = ['id', 'backupId', 'driveId', 'status', 'phase', 'percent', 'warningCount', 'message', 'safetyBackupId', 'startedAt', 'updatedAt'];

    private string $id;

    private string $backupId;

    private int $driveId;

    private string $status;

    private string $phase;

    private int $bytesDone;

    private int $bytesTotal;

    private int $warningCount;

    private string $message;

    private string $safetyBackupId;

    private int $startedAt;

    private int $updatedAt;

    private int $tick;

    /**
     * Records are built by started() and fromArray() only.
     */
    private function __construct()
    {
    }

    /**
     * Returns the record of a restore that starts now: running, in the safety backup phase.
     */
    public static function started(string $id, string $backupId, int $driveId, int $now): self
    {
        return self::fromArray(['id' => $id, 'backupId' => $backupId, 'driveId' => $driveId, 'status' => self::RUNNING, 'startedAt' => $now, 'updatedAt' => $now]);
    }

    /**
     * Rebuilds a record from toArray() output, or returns null when either ID is not valid.
     *
     * @param mixed $data
     */
    public static function fromArray($data): ?self
    {
        if (!\is_array($data) || !BackupId::isValid((string) ($data['id'] ?? '')) || !BackupId::isValid((string) ($data['backupId'] ?? ''))) {
            return null;
        }

        $record = new self();
        foreach (self::FIELDS as $name => $default) {
            $value           = $data[$name] ?? $default;
            $record->{$name} = \is_int($default) ? (int) $value : (string) $value;
        }

        return $record;
    }

    /**
     * Returns every field, for storage.
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * Returns the fields a screen or ability may show; a record holds no paths.
     */
    public function toPublicArray(): array
    {
        $fields = $this->toArray() + ['percent' => JobPercent::of($this->status === self::COMPLETE, $this->bytesDone, $this->bytesTotal)];
        $public = [];
        foreach (self::PUBLIC_FIELDS as $name) {
            $public[$name] = $fields[$name];
        }

        return $public;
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
     * Returns a copy that names the safety backup taken before the restore.
     */
    public function withSafetyBackup(string $backupId): self
    {
        $copy                 = clone $this;
        $copy->safetyBackupId = $backupId;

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
     * Tells whether the restore holds the site: running, or waiting for the admin to keep or undo it.
     */
    public function isActive(): bool
    {
        return $this->status === self::RUNNING || $this->status === self::WAITING;
    }

    /**
     * Tells whether a run is working on the restore.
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
        return BackgroundJob::RESTORE;
    }

    /**
     * Returns the restore ID.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the ID of the backup being restored.
     */
    public function backupId(): string
    {
        return $this->backupId;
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
     * Returns the message for the admin ('' when there is none).
     */
    public function message(): string
    {
        return $this->message;
    }

    /**
     * Returns the safety backup ID ('' when none was taken).
     */
    public function safetyBackupId(): string
    {
        return $this->safetyBackupId;
    }

    /**
     * Returns when the job last changed (Unix time).
     */
    public function updatedAt(): int
    {
        return $this->updatedAt;
    }

    /**
     * Returns how many runs worked on the job.
     */
    public function tick(): int
    {
        return $this->tick;
    }
}
