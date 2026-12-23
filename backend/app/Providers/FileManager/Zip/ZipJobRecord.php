<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * The trusted facts about one zip job, kept in WordPress (never in the job folder): owner, status, times, progress, zip name,
 * and the volume root and elFinder target hashes, so every later call can check the user's rights again.
 */
final class ZipJobRecord
{
    public const RUNNING = 'running';

    public const FINISHED = 'finished';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    private const STATUSES = [self::RUNNING, self::FINISHED, self::FAILED, self::CANCELLED];

    private const PROGRESS_KEYS = ['bytesDone', 'bytesTotal', 'entriesDone', 'entriesTotal'];

    private string $id;

    private int $ownerId;

    private string $status;

    private int $createdAt;

    private int $updatedAt;

    private ZipProgress $progress;

    private string $zipName;

    private string $rootPath;

    /**
     * @var string[]
     */
    private array $targets;

    /**
     * Holds the record values; use create() or fromArray() from outside.
     *
     * @param string[] $targets
     */
    private function __construct(string $id, int $ownerId, string $status, int $createdAt, int $updatedAt, ZipProgress $progress, string $zipName, string $rootPath, array $targets)
    {
        $this->id        = $id;
        $this->ownerId   = $ownerId;
        $this->status    = $status;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
        $this->progress  = $progress;
        $this->zipName   = $zipName;
        $this->rootPath  = $rootPath;
        $this->targets   = $targets;
    }

    /**
     * Returns the record of a new running job with no progress yet.
     *
     * @param string[] $targets elFinder hashes the job was started for
     */
    public static function create(string $id, int $ownerId, string $zipName, int $now, string $rootPath, array $targets): self
    {
        return new self(ZipJobId::assertValid($id), $ownerId, self::RUNNING, $now, $now, new ZipProgress(0, 0, 0, 0, false), $zipName, $rootPath, array_values($targets));
    }

    /**
     * Rebuilds a stored record; returns null when any field is missing or has the wrong form.
     */
    public static function fromArray(array $data): ?self
    {
        if (!self::hasValidFields($data)) {
            return null;
        }

        $progress = $data['progress'];

        return new self(
            $data['id'],
            $data['ownerId'],
            $data['status'],
            $data['createdAt'],
            $data['updatedAt'],
            new ZipProgress($progress['bytesDone'], $progress['bytesTotal'], $progress['entriesDone'], $progress['entriesTotal'], $progress['finished']),
            $data['zipName'],
            $data['rootPath'],
            $data['targets']
        );
    }

    /**
     * Returns the record as a plain array for storage; it holds a server path, so never send it to the browser.
     */
    public function toArray(): array
    {
        return [
            'id'        => $this->id,
            'ownerId'   => $this->ownerId,
            'status'    => $this->status,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'progress'  => $this->progress->toArray(),
            'zipName'   => $this->zipName,
            'rootPath'  => $this->rootPath,
            'targets'   => $this->targets,
        ];
    }

    /**
     * Returns a copy with new progress; a finished zip also finishes the job.
     */
    public function withProgress(ZipProgress $progress, int $now): self
    {
        $status = $progress->isFinished() ? self::FINISHED : $this->status;

        return new self($this->id, $this->ownerId, $status, $this->createdAt, $now, $progress, $this->zipName, $this->rootPath, $this->targets);
    }

    /**
     * Returns a copy with a new status.
     */
    public function withStatus(string $status, int $now): self
    {
        return new self($this->id, $this->ownerId, $status, $this->createdAt, $now, $this->progress, $this->zipName, $this->rootPath, $this->targets);
    }

    /**
     * Returns the job ID.
     */
    public function id(): string
    {
        return $this->id;
    }

    /**
     * Returns the ID of the user who started the job.
     */
    public function ownerId(): int
    {
        return $this->ownerId;
    }

    /**
     * Returns the status constant.
     */
    public function status(): string
    {
        return $this->status;
    }

    /**
     * Returns when the job started (Unix time).
     */
    public function createdAt(): int
    {
        return $this->createdAt;
    }

    /**
     * Returns when the record last changed (Unix time).
     */
    public function updatedAt(): int
    {
        return $this->updatedAt;
    }

    /**
     * Returns the progress as of the last step.
     */
    public function progress(): ZipProgress
    {
        return $this->progress;
    }

    /**
     * Returns the file name the zip is offered under.
     */
    public function zipName(): string
    {
        return $this->zipName;
    }

    /**
     * Returns the absolute path of the volume root the job reads from.
     */
    public function rootPath(): string
    {
        return $this->rootPath;
    }

    /**
     * Returns the elFinder hashes the job was started for.
     *
     * @return string[]
     */
    public function targets(): array
    {
        return $this->targets;
    }

    /**
     * Tells whether the job still has work to do.
     */
    public function isRunning(): bool
    {
        return $this->status === self::RUNNING;
    }

    /**
     * Tells whether the given user started the job.
     */
    public function belongsTo(int $userId): bool
    {
        return $userId > 0 && $this->ownerId === $userId;
    }

    /**
     * Tells whether stored data has every record field in the right form.
     */
    private static function hasValidFields(array $data): bool
    {
        $hasId       = \is_string($data['id'] ?? null)   && ZipJobId::isValid($data['id']);
        $hasOwner    = \is_int($data['ownerId'] ?? null) && $data['ownerId'] > 0;
        $hasStatus   = \in_array($data['status'] ?? null, self::STATUSES, true);
        $hasTimes    = \is_int($data['createdAt'] ?? null) && \is_int($data['updatedAt'] ?? null);
        $hasName     = \is_string($data['zipName'] ?? null);
        $hasProgress = \is_array($data['progress'] ?? null)  && self::isProgressArray($data['progress']);
        $hasSource   = \is_string($data['rootPath'] ?? null) && \is_array($data['targets'] ?? null) && self::isStringList($data['targets']);

        return $hasId && $hasOwner && $hasStatus && $hasTimes && $hasName && $hasProgress && $hasSource;
    }

    /**
     * Tells whether a stored value is a list of strings.
     */
    private static function isStringList(array $values): bool
    {
        return $values === array_values(array_filter($values, 'is_string'));
    }

    /**
     * Tells whether a stored progress array has every number and the finished flag.
     */
    private static function isProgressArray(array $progress): bool
    {
        foreach (self::PROGRESS_KEYS as $key) {
            if (!\is_int($progress[$key] ?? null)) {
                return false;
            }
        }

        return \is_bool($progress['finished'] ?? null);
    }
}
