<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use InvalidArgumentException;
use Throwable;

\defined('ABSPATH') || exit();

/**
 * Zip jobs of one logged-in user: start, step, status, cancel and open for download.
 *
 * Every call that takes a job ID checks its form before any lookup or path, and then that the job is
 * the user's own. Owner and status come only from the WordPress record, never from the job folder.
 */
final class ZipJobService
{
    public const MAX_RUNNING_JOBS = 3;

    public const DEFAULT_STEP_SECONDS = 10.0;

    private const STEP_SHARE_OF_TIME_LIMIT = 1 / 3;

    private const TIME_LIMIT_INI = 'max_execution_time';

    private const SECRET_SCHEME = 'auth';

    private int $userId;

    private ZipJobStore $store;

    private string $secret;

    /**
     * Binds the service to one user; guests (user 0) cannot have zip jobs.
     */
    public function __construct(int $userId, ZipJobStore $store, string $secret)
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Zip jobs need a logged-in user.');
        }

        $this->userId = $userId;
        $this->store  = $store;
        $this->secret = $secret;
    }

    /**
     * Returns the service for the current user and site; the writer's signing secret comes from wp_salt() and is never stored.
     */
    public static function forCurrentUser(): self
    {
        return new self(get_current_user_id(), ZipJobStore::forSite(), wp_salt(self::SECRET_SCHEME));
    }

    /**
     * Returns the time budget of one step: 10 s, or a third of a smaller non-zero PHP time limit.
     */
    public static function stepBudget(int $maxExecutionTime): float
    {
        if ($maxExecutionTime <= 0) {
            return self::DEFAULT_STEP_SECONDS;
        }

        return min(self::DEFAULT_STEP_SECONDS, $maxExecutionTime * self::STEP_SHARE_OF_TIME_LIMIT);
    }

    /**
     * Starts a job for checked entries, replacing the user's previous job; the record is saved only after the walk, so a walk that dies leaves no running job.
     *
     * @param iterable<ZipSourceEntry> $entries usually a ZipSource; its ZipSourceException (too_large) is rethrown as is
     * @param string[]                 $targets elFinder hashes of the entries, kept so later calls can check the rights again
     *
     * @throws ZipJobException SITE_BUSY when the site runs the most jobs it allows, NO_SPACE when the disk is too full
     */
    public function start(string $rootPath, iterable $entries, string $zipName, array $targets): ZipJobRecord
    {
        $this->discardCurrentJob();
        if ($this->store->runningCount() >= self::MAX_RUNNING_JOBS) {
            throw new ZipJobException(ZipJobException::SITE_BUSY);
        }

        $record = ZipJobRecord::create(ZipJobId::generate(), $this->userId, $zipName, time(), $rootPath, $targets);
        $this->store->folder()->prepare();

        try {
            return $this->writeJob($record, $rootPath, $entries);
        } catch (Throwable $e) {
            $this->store->delete($record);

            throw $e;
        }
    }

    /**
     * Runs one time-boxed step of a running job and saves its progress; a writer failure fails the job and deletes its files.
     *
     * @throws ZipJobException INVALID_ID, NOT_FOUND (also when the job is cancelled or replaced during the step), or BUSY while another request works on the job (the job is kept)
     */
    public function step(string $id): ZipJobRecord
    {
        $record = $this->ownJob($id);
        if (!$record->isRunning()) {
            return $record;
        }

        try {
            $progress = $this->runStep($id);
        } catch (ZipJobBusyException $e) {
            throw new ZipJobException(ZipJobException::BUSY);
        } catch (ZipWriterException $e) {
            if (!$this->store->isCurrent($record)) {
                throw new ZipJobException(ZipJobException::NOT_FOUND);
            }

            return $this->fail($record);
        }

        $record = $record->withProgress($progress, time());
        $this->store->saveIfCurrent($record);

        return $record;
    }

    /**
     * Returns the stored record of the user's job; never opens the writer, so it answers while a step runs.
     *
     * @throws ZipJobException INVALID_ID or NOT_FOUND
     */
    public function status(string $id): ZipJobRecord
    {
        return $this->ownJob($id);
    }

    /**
     * Cancels the user's job: deletes its record and files.
     *
     * @throws ZipJobException INVALID_ID or NOT_FOUND
     */
    public function cancel(string $id): void
    {
        $this->store->delete($this->ownJob($id));
    }

    /**
     * Opens a finished job under a shared lock, for streaming zipPath(); the caller must close() the writer.
     *
     * @throws ZipJobException    INVALID_ID, NOT_FOUND, NOT_FINISHED, or BUSY
     * @throws ZipWriterException when the job files are damaged; the job is failed and its files deleted first
     */
    public function openFinished(string $id): ResumableZipWriter
    {
        $record = $this->ownJob($id);
        if ($record->status() !== ZipJobRecord::FINISHED) {
            throw new ZipJobException(ZipJobException::NOT_FINISHED);
        }

        try {
            return ResumableZipWriter::openFinished($this->store->folder()->jobDir($id), $this->secret);
        } catch (ZipJobBusyException $e) {
            throw new ZipJobException(ZipJobException::BUSY);
        } catch (ZipWriterException $e) {
            $this->fail($record);

            throw $e;
        }
    }

    /**
     * Writes the job's first state, checks the disk space against the counted entries and stores the first progress.
     *
     * @param iterable<ZipSourceEntry> $entries
     */
    private function writeJob(ZipJobRecord $record, string $rootPath, iterable $entries): ZipJobRecord
    {
        $estimate = new ZipSizeEstimate($entries);
        $writer   = ResumableZipWriter::start($this->store->folder()->jobDir($record->id()), $rootPath, $this->secret, $estimate);

        try {
            $this->assertDiskSpace($estimate->bytes());
            $record = $record->withProgress($writer->progress(), time());
            $this->store->save($record);
        } finally {
            $writer->close();
        }

        return $record;
    }

    /**
     * Throws NO_SPACE when the disk is known to have less free space than needed; an unknown size passes (the writer checks every write).
     */
    private function assertDiskSpace(int $neededBytes): void
    {
        $free = $this->store->folder()->freeBytes();
        if ($free !== null && $free < $neededBytes) {
            throw new ZipJobException(ZipJobException::NO_SPACE);
        }
    }

    /**
     * Opens the job, runs one step within the time budget, and releases the job.
     */
    private function runStep(string $id): ZipProgress
    {
        $writer = ResumableZipWriter::open($this->store->folder()->jobDir($id), $this->secret);

        try {
            return $writer->step(self::stepBudget((int) \ini_get(self::TIME_LIMIT_INI)));
        } finally {
            $writer->close();
        }
    }

    /**
     * Marks the job failed (record kept for status) and deletes its files.
     */
    private function fail(ZipJobRecord $record): ZipJobRecord
    {
        $this->store->folder()->delete($record->id());
        $failed = $record->withStatus(ZipJobRecord::FAILED, time());
        $this->store->saveIfCurrent($failed);

        return $failed;
    }

    /**
     * Deletes the user's previous job, whatever its status.
     */
    private function discardCurrentJob(): void
    {
        $current = $this->store->forUser($this->userId);
        if ($current !== null) {
            $this->store->delete($current);
        }
    }

    /**
     * Returns the user's own job with this ID; checks the ID form before any lookup.
     *
     * @throws ZipJobException INVALID_ID or NOT_FOUND (also for another user's job)
     */
    private function ownJob(string $id): ZipJobRecord
    {
        ZipJobId::assertValid($id);
        $record = $this->store->forUser($this->userId);
        if ($record === null || !hash_equals($record->id(), $id) || !$record->belongsTo($this->userId)) {
            throw new ZipJobException(ZipJobException::NOT_FOUND);
        }

        return $record;
    }
}
