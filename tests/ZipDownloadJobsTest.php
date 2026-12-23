<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Http\Services\LogService;
use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;
use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\ZipDownloadJobs;
use BitApps\FM\Providers\FileManager\Zip\ZipJobBusyException;
use BitApps\FM\Providers\FileManager\Zip\ZipJobException;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecord;
use BitApps\FM\Providers\FileManager\Zip\ZipSource;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\FileManager\Zip\ZipTargetScanner;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;
use Closure;
use Throwable;
use WP_Mock;

require_once __DIR__ . '/ZipJobTestCase.php';

/**
 * B3e: start, step, status, cancel and download of the current user's zip jobs, with the rights checked again
 * before every step and download.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipDownloadJobsTest extends ZipJobTestCase
{
    /**
     * @var Closure(array, int): ZipSource
     */
    private Closure $scan;

    private int $scannersBuilt = 0;

    /**
     * @var array<int, array{0: string, 1: array}>
     */
    private array $logged = [];

    /**
     * Starts with a scanner that allows both source files.
     */
    protected function setUp(): void
    {
        parent::setUp();
        WP_Mock::setUp();
        $this->scan = fn () => $this->source();
    }

    /**
     * Resets WP_Mock after the temp folder is gone.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        WP_Mock::tearDown();
    }

    public function testStartStoresTargetsRootAndNameAndLogsTheStart(): void
    {
        $record = $this->jobs()->start(self::TARGETS);

        $this->assertSame(ZipJobRecord::RUNNING, $record->status());
        $this->assertSame(self::TARGETS, $record->targets());
        $this->assertSame($this->root, $record->rootPath());
        $this->assertSame('files.zip', $record->zipName());
        $this->assertSame(2, $record->progress()->entriesTotal());
        $this->assertSame([ZipDownloadJobs::LOG_START], $this->loggedCommands());
        $this->assertSame(LocalFileSystemDriver::class, $this->logged[0][1]['driver']);
        $this->assertCount(2, $this->logged[0][1]['files']);
    }

    public function testStartPassesTheSizeLimitAndDropsDuplicateHashes(): void
    {
        $seen       = [];
        $this->scan = function (array $hashes, int $maxBytes) use (&$seen) {
            $seen = [$hashes, $maxBytes];

            return $this->source();
        };

        $record = $this->jobs(self::USER_A, 5000)->start(['l1_YQ', 'l1_YQ']);

        $this->assertSame([['l1_YQ', 'l1_YQ'], 5000], $seen);
        $this->assertSame(['l1_YQ'], $record->targets());
    }

    public function testOneTargetNamesTheZip(): void
    {
        $this->scan = fn () => $this->source($this->root, [$this->fileEntry('a.txt')]);

        $this->assertSame('a.txt.zip', $this->jobs()->start(['l1_YS50eHQ'])->zipName());
    }

    public function testRefusedScanStartsNothing(): void
    {
        $this->scan = static fn () => throw new ZipSourceException(ZipSourceException::NO_PERMISSION);

        $this->assertThrowsReason(ZipSourceException::NO_PERMISSION, fn () => $this->jobs()->start(self::TARGETS));
        $this->assertNull($this->store->forUser(self::USER_A));
        $this->assertSame([], $this->logged);
    }

    public function testStepsRunToTheEndAndLogTheFinishOnce(): void
    {
        $jobs = $this->jobs();
        $id   = $jobs->start(self::TARGETS)->id();

        $record = $jobs->step($id);
        $again  = $jobs->step($id);

        $this->assertSame(ZipJobRecord::FINISHED, $record->status());
        $this->assertTrue($record->progress()->isFinished());
        $this->assertSame(ZipJobRecord::FINISHED, $again->status());
        $this->assertSame([ZipDownloadJobs::LOG_START, ZipDownloadJobs::LOG_FINISH], $this->loggedCommands());
    }

    public function testStatusReadsTheRecordWithoutBuildingTheScanner(): void
    {
        $id                  = $this->jobs()->start(self::TARGETS)->id();
        $this->scannersBuilt = 0;

        $record = $this->jobs()->status($id);

        $this->assertSame($id, $record->id());
        $this->assertSame(0, $this->scannersBuilt);
    }

    public function testCancelDeletesTheJob(): void
    {
        $id = $this->jobs()->start(self::TARGETS)->id();

        $this->jobs()->cancel($id);

        $this->assertNull($this->store->forUser(self::USER_A));
        $this->assertSame([], $this->jobFolders());
        $this->assertThrowsReason(ZipJobException::NOT_FOUND, fn () => $this->jobs()->status($id));
    }

    public function testDownloadsShareTheLockButKeepCleanupOut(): void
    {
        $id  = $this->finishedJobId();
        $zip = $this->jobs()->openDownload($id);

        try {
            $this->assertSame('PK', file_get_contents($zip->path(), false, null, 0, 2));
            $this->assertSame('files.zip', $zip->fileName());
            $this->assertSame('"' . $id . '"', $zip->etag());
            $this->jobs()->openDownload($id)->close();
            ResumableZipWriter::whileLocked($this->folder->jobDir($id), static fn () => null);
            $this->fail('Cleanup took the lock of a zip that is being downloaded.');
        } catch (ZipJobBusyException $e) {
            $this->addToAssertionCount(1);
        } finally {
            $zip->close();
        }

        $this->jobs()->openDownload($id)->close();
        $this->assertNotNull($this->store->forUser(self::USER_A));
    }

    public function testDownloadOfARunningJobIsNotFinished(): void
    {
        $id = $this->jobs()->start(self::TARGETS)->id();

        $this->assertThrowsReason(ZipJobException::NOT_FINISHED, fn () => $this->jobs()->openDownload($id));
    }

    public function testAnotherUsersJobIsNotFound(): void
    {
        $id = $this->finishedJobId();

        foreach ($this->idCalls() as $call) {
            $this->assertThrowsReason(ZipJobException::NOT_FOUND, fn () => $call($this->jobs(self::USER_B), $id));
        }

        $this->assertNotNull($this->store->forUser(self::USER_A));
    }

    public function testBadIdIsRefusedBeforeAnyScan(): void
    {
        foreach ($this->idCalls() as $call) {
            $this->assertThrowsReason(ZipJobException::INVALID_ID, fn () => $call($this->jobs(), '../x'));
        }

        $this->assertSame(0, $this->scannersBuilt);
    }

    public function testRightsRemovedBeforeAStepStopTheJob(): void
    {
        $id         = $this->jobs()->start(self::TARGETS)->id();
        $this->scan = static fn () => throw new ZipSourceException(ZipSourceException::NO_PERMISSION, 'Denied by rule.');

        $this->assertThrowsReason(ZipSourceException::NO_PERMISSION, fn () => $this->jobs()->step($id));
        $this->assertNull($this->store->forUser(self::USER_A));
        $this->assertSame([], $this->jobFolders());
    }

    public function testTargetsThatNowPointToAnotherRootStopTheJob(): void
    {
        $id         = $this->jobs()->start(self::TARGETS)->id();
        $this->scan = fn () => $this->source($this->tempDir);

        $this->assertThrowsReason(ZipSourceException::NO_PERMISSION, fn () => $this->jobs()->step($id));
        $this->assertNull($this->store->forUser(self::USER_A));
    }

    public function testRightsRemovedBeforeTheDownloadStopTheJob(): void
    {
        $id         = $this->finishedJobId();
        $this->scan = static fn () => throw new ZipSourceException(ZipSourceException::NOT_FOUND);

        $this->assertThrowsReason(ZipSourceException::NOT_FOUND, fn () => $this->jobs()->openDownload($id));
        $this->assertNull($this->store->forUser(self::USER_A));
        $this->assertSame([], $this->jobFolders());
    }

    public function testWriterFailureInAStepFailsTheJobAndLogsIt(): void
    {
        $entries    = $this->entries();
        $this->scan = fn () => $this->source(null, $entries);
        $id         = $this->jobs()->start(self::TARGETS)->id();
        unlink($this->root . '/a.txt');

        try {
            $this->jobs()->step($id);
            $this->fail('A failed step must throw.');
        } catch (ZipWriterException $e) {
            $this->assertSame(ZipJobRecord::FAILED, $this->store->forUser(self::USER_A)->status());
        }

        $this->assertSame([ZipDownloadJobs::LOG_START, ZipDownloadJobs::LOG_FAIL], $this->loggedCommands());
    }

    public function testBusyStepKeepsTheJob(): void
    {
        $id     = $this->jobs()->start(self::TARGETS)->id();
        $holder = ResumableZipWriter::open($this->folder->jobDir($id), self::SECRET);

        try {
            $this->assertThrowsReason(ZipJobException::BUSY, fn () => $this->jobs()->step($id));
        } finally {
            $holder->close();
        }

        $this->assertTrue($this->store->forUser(self::USER_A)->isRunning());
    }

    public function testGuestsAreNotSupported(): void
    {
        WP_Mock::userFunction('get_current_user_id', ['return' => 0]);

        $this->assertThrowsReason(ZipSourceException::NOT_SUPPORTED, fn () => ZipDownloadJobs::forCurrentUser(fn () => $this->fail('No scanner for guests.')));
    }

    /**
     * Every call that takes a job ID.
     *
     * @return array<string, Closure(ZipDownloadJobs, string): mixed>
     */
    private function idCalls(): array
    {
        return [
            'step'     => static fn (ZipDownloadJobs $jobs, string $id) => $jobs->step($id),
            'status'   => static fn (ZipDownloadJobs $jobs, string $id) => $jobs->status($id),
            'cancel'   => static fn (ZipDownloadJobs $jobs, string $id) => $jobs->cancel($id),
            'download' => static fn (ZipDownloadJobs $jobs, string $id) => $jobs->openDownload($id)->close(),
        ];
    }

    /**
     * Returns the jobs of a user over the shared store, with the test scanner and a recording log.
     */
    private function jobs(int $userId = self::USER_A, int $maxBytes = 0): ZipDownloadJobs
    {
        $log = $this->createStub(LogService::class);
        $log->method('save')->willReturnCallback(function (string $command, array $details) {
            $this->logged[] = [$command, $details];

            return true;
        });

        return new ZipDownloadJobs($this->service($userId), fn () => $this->buildScanner(), $log, $maxBytes);
    }

    /**
     * Builds a scanner that runs the test's current scan closure, and counts how often one is built.
     */
    private function buildScanner(): ZipTargetScanner
    {
        ++$this->scannersBuilt;

        return new class(fn (array $hashes, int $maxBytes) => ($this->scan)($hashes, $maxBytes)) implements ZipTargetScanner {
            private Closure $scan;

            public function __construct(Closure $scan)
            {
                $this->scan = $scan;
            }

            public function scan(array $hashes, int $maxBytes = 0): ZipSource
            {
                return ($this->scan)($hashes, $maxBytes);
            }
        };
    }

    /**
     * Returns a zip source over the root's files, on a stub volume whose root is the given folder.
     *
     * @param null|ZipSourceEntry[] $targets
     */
    private function source(?string $rootPath = null, ?array $targets = null): ZipSource
    {
        $volume = $this->createStub(LocalFileSystemDriver::class);
        $volume->method('root')->willReturn('l1_Lw');
        $volume->method('getPath')->willReturn($rootPath ?? $this->root);

        return new ZipSource($volume, $targets ?? $this->entries());
    }

    /**
     * Starts a job and runs it to the end.
     */
    private function finishedJobId(): string
    {
        $jobs = $this->jobs();
        $id   = $jobs->start(self::TARGETS)->id();
        $jobs->step($id);

        return $id;
    }

    /**
     * Returns the logged commands in order.
     */
    private function loggedCommands(): array
    {
        return array_column($this->logged, 0);
    }

    /**
     * Asserts that a call throws a zip exception with the given reason.
     */
    private function assertThrowsReason(string $reason, Closure $call): void
    {
        try {
            $call();
        } catch (ZipJobException|ZipSourceException $e) {
            $this->assertSame($reason, $e->reason());

            return;
        } catch (Throwable $e) {
            $this->fail('Expected reason ' . $reason . ', got ' . \get_class($e) . ': ' . $e->getMessage());
        }

        $this->fail('Expected reason ' . $reason . ', nothing was thrown.');
    }
}
