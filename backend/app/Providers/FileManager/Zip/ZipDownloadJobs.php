<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use BitApps\FM\Http\Services\LogService;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;

\defined('ABSPATH') || exit();

/**
 * Background zip downloads of the current user: starts jobs from elFinder hashes, runs steps, and opens finished zips.
 *
 * The user's rights are checked again (a new scan of the stored targets) before every step and every download,
 * because an admin can remove them while a job runs; a job that fails this check is cancelled.
 */
final class ZipDownloadJobs
{
    public const LOG_START = 'zipjob.start';

    public const LOG_FINISH = 'zipjob.finish';

    public const LOG_FAIL = 'zipjob.fail';

    private const MAX_LOGGED_FILES = 300;

    private ZipJobService $jobs;

    /**
     * @var callable(): ZipTargetScanner
     */
    private $scannerFactory;

    private ?ZipTargetScanner $scanner = null;

    private LogService $log;

    private int $maxBytes;

    /**
     * @param callable(): ZipTargetScanner $scannerFactory builds the scanner on first use (it builds elFinder)
     * @param int                          $maxBytes       total size limit of a new zip; 0 means no limit
     */
    public function __construct(ZipJobService $jobs, callable $scannerFactory, LogService $log, int $maxBytes)
    {
        $this->jobs           = $jobs;
        $this->scannerFactory = $scannerFactory;
        $this->log            = $log;
        $this->maxBytes       = $maxBytes;
    }

    /**
     * Returns the jobs of the logged-in user; guests get NOT_SUPPORTED, so the browser keeps the old zip download.
     *
     * @param callable(): ZipTargetScanner $scannerFactory
     *
     * @throws ZipSourceException NOT_SUPPORTED for guests
     */
    public static function forCurrentUser(callable $scannerFactory): self
    {
        if (get_current_user_id() <= 0) {
            throw new ZipSourceException(ZipSourceException::NOT_SUPPORTED);
        }

        return new self(ZipJobService::forCurrentUser(), $scannerFactory, new LogService(), self::maxZipBytes());
    }

    /**
     * Returns the total size limit for a new zip in bytes (0 = no limit), from the "Max zip download size" setting.
     */
    public static function maxZipBytes(): int
    {
        return Plugin::instance()->preferences()->zipSizeLimitBytes();
    }

    /**
     * Checks the targets, starts a job for them (replacing the user's previous job), and logs the start.
     *
     * @param string[] $hashes elFinder target hashes
     *
     * @throws ZipSourceException|ZipJobException|ZipWriterException
     */
    public function start(array $hashes): ZipJobRecord
    {
        $source  = $this->scanner()->scan($hashes, $this->maxBytes);
        $zipName = ZipName::forTargets($source->targets(), $source->rootPath());

        try {
            $record = $this->jobs->start($source->rootPath(), $source, $zipName, array_values(array_unique($hashes)));
        } catch (ZipWriterException $e) {
            $this->logTargets(self::LOG_FAIL, $source);

            throw $e;
        }

        $this->logTargets(self::LOG_START, $source);

        return $record;
    }

    /**
     * Checks the rights again and runs one step of a running job; a finished or failed job is answered as is.
     *
     * @throws ZipSourceException when the rights are gone (the job is cancelled)
     * @throws ZipJobException    INVALID_ID, NOT_FOUND or BUSY
     * @throws ZipWriterException when the step failed the job
     */
    public function step(string $id): ZipJobRecord
    {
        $record = $this->jobs->status($id);
        if (!$record->isRunning()) {
            return $record;
        }

        $source = $this->recheck($record);
        $record = $this->jobs->step($id);
        if ($record->status() === ZipJobRecord::FAILED) {
            $this->logTargets(self::LOG_FAIL, $source);

            throw new ZipWriterException('The zip job failed.');
        }

        if ($record->status() === ZipJobRecord::FINISHED) {
            $this->logTargets(self::LOG_FINISH, $source);
        }

        return $record;
    }

    /**
     * Returns the stored record of the user's job, without any file access.
     *
     * @throws ZipJobException INVALID_ID or NOT_FOUND
     */
    public function status(string $id): ZipJobRecord
    {
        return $this->jobs->status($id);
    }

    /**
     * Deletes the user's job and its files.
     *
     * @throws ZipJobException INVALID_ID or NOT_FOUND
     */
    public function cancel(string $id): void
    {
        $this->jobs->cancel($id);
    }

    /**
     * Checks the rights again and opens the user's finished zip under its lock; the caller must close() it.
     *
     * @throws ZipSourceException when the rights are gone (the job is cancelled)
     * @throws ZipJobException    INVALID_ID, NOT_FOUND, NOT_FINISHED or BUSY
     * @throws ZipWriterException when the job files are damaged
     */
    public function openDownload(string $id): FinishedZip
    {
        $record = $this->jobs->status($id);
        $this->recheck($record);

        return new FinishedZip($this->jobs->openFinished($id), $record);
    }

    /**
     * Scans the job's targets again; when the rights are gone or the targets now point to another root, cancels the job.
     *
     * @throws ZipSourceException
     */
    private function recheck(ZipJobRecord $record): ZipSource
    {
        try {
            $source = $this->scanner()->scan($record->targets());
            if ($source->rootPath() !== $record->rootPath()) {
                throw new ZipSourceException(ZipSourceException::NO_PERMISSION);
            }

            return $source;
        } catch (ZipSourceException $e) {
            $this->jobs->cancel($record->id());

            throw $e;
        }
    }

    /**
     * Returns the scanner, built on first use.
     */
    private function scanner(): ZipTargetScanner
    {
        if ($this->scanner === null) {
            $this->scanner = ($this->scannerFactory)();
        }

        return $this->scanner;
    }

    /**
     * Writes a log row with the job's top-level items, in the shape the Logs page shows for connector commands.
     */
    private function logTargets(string $command, ZipSource $source): void
    {
        $files = array_map(
            static fn (ZipSourceEntry $target) => ['path' => str_replace(ABSPATH, '', $target->path())],
            \array_slice($source->targets(), 0, self::MAX_LOGGED_FILES)
        );

        $this->log->save($command, ['driver' => LocalFileSystemDriver::class, 'files' => $files]);
    }
}
