<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\ZipJobException;
use BitApps\FM\Providers\FileManager\Zip\ZipJobId;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecord;
use BitApps\FM\Providers\FileManager\Zip\ZipJobRecords;
use BitApps\FM\Providers\FileManager\Zip\ZipJobService;
use BitApps\FM\Providers\FileManager\Zip\ZipJobStore;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;
use Closure;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ZipJobTestCase.php';

/**
 * S6, S9, S12: job IDs are checked before any lookup or path, jobs belong to one user, one job per user,
 * a site cap, a disk check, clean failure on start, busy vs failed steps, and status without the writer.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipJobServiceTest extends ZipJobTestCase
{
    /**
     * Job IDs that must be refused.
     */
    public static function badIds(): array
    {
        return [
            'dot-dot path'     => ['../x'],
            'dot-dot to job'   => ['../' . str_repeat('a', 30)],
            'uppercase'        => [str_repeat('A', 32)],
            'short'            => [str_repeat('a', 31)],
            'long'             => [str_repeat('a', 33)],
            'trailing newline' => [str_repeat('a', 32) . "\n"],
            'empty'            => [''],
            'non-hex'          => [str_repeat('g', 32)],
        ];
    }

    /**
     * Every method that takes a job ID from outside.
     */
    public static function idMethods(): array
    {
        return [
            'step'         => [static fn (ZipJobService $jobs, string $id) => $jobs->step($id)],
            'status'       => [static fn (ZipJobService $jobs, string $id) => $jobs->status($id)],
            'cancel'       => [static fn (ZipJobService $jobs, string $id) => $jobs->cancel($id)],
            'openFinished' => [static fn (ZipJobService $jobs, string $id) => $jobs->openFinished($id)],
        ];
    }

    /**
     * Bad IDs crossed with every ID method.
     */
    public static function badIdCalls(): Generator
    {
        foreach (self::badIds() as $idName => [$id]) {
            foreach (self::idMethods() as $methodName => [$call]) {
                yield $methodName . ', ' . $idName => [$call, $id];
            }
        }
    }

    #[DataProvider('badIdCalls')]
    public function testBadIdIsRefusedBeforeAnyLookupOrFileAccess(Closure $call, string $id): void
    {
        $this->assertReason(ZipJobException::INVALID_ID, fn () => $call($this->service(), $id));
        $this->assertSame(0, $this->records->calls);
        $this->assertDirectoryDoesNotExist($this->jobsDir);
    }

    public function testGuestCannotHaveJobs(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service(0);
    }

    public function testStartCreatesAHardenedJobAndRecord(): void
    {
        $record = $this->startJob();

        $this->assertTrue(ZipJobId::isValid($record->id()));
        $this->assertSame(ZipJobRecord::RUNNING, $record->status());
        $this->assertSame(self::USER_A, $record->ownerId());
        $this->assertSame('files.zip', $record->zipName());
        $this->assertSame(2, $record->progress()->entriesTotal());
        $this->assertSame(2003, $record->progress()->bytesTotal());
        $this->assertSame([$record->id()], $this->jobFolders());
        $this->assertFileExists($this->jobsDir . '/index.php');
        $this->assertFileExists($this->jobsDir . '/.htaccess');
        $this->assertSame($record->toArray(), $this->service()->status($record->id())->toArray());
    }

    public function testStepsRunTheJobToFinished(): void
    {
        $id = $this->startJob()->id();

        $record = $this->service()->step($id);

        $this->assertSame(ZipJobRecord::FINISHED, $record->status());
        $this->assertTrue($record->progress()->isFinished());
        $this->assertSame(ZipJobRecord::FINISHED, $this->service()->status($id)->status());
        $this->assertSame(ZipJobRecord::FINISHED, $this->service()->step($id)->status());
    }

    public function testFinishedJobOpensForDownload(): void
    {
        $id = $this->startJob()->id();
        $this->service()->step($id);

        $writer = $this->service()->openFinished($id);

        $this->assertFileExists($writer->zipPath());
        $writer->close();
    }

    public function testRunningJobDoesNotOpenForDownload(): void
    {
        $id = $this->startJob()->id();

        $this->assertReason(ZipJobException::NOT_FINISHED, fn () => $this->service()->openFinished($id));
    }

    public function testAnotherUsersJobIsRefused(): void
    {
        $id     = $this->startJob(self::USER_A)->id();
        $other  = $this->service(self::USER_B);

        foreach (self::idMethods() as [$call]) {
            $this->assertReason(ZipJobException::NOT_FOUND, fn () => $call($other, $id));
        }

        $this->assertSame([$id], $this->jobFolders());
        $this->assertSame(ZipJobRecord::RUNNING, $this->service(self::USER_A)->status($id)->status());
    }

    public function testRecordOwnedBySomeoneElseInTheUsersSlotIsRefused(): void
    {
        $record                              = $this->startJob(self::USER_A);
        $this->records->slots[self::USER_B]  = $record->toArray();

        $this->assertReason(ZipJobException::NOT_FOUND, fn () => $this->service(self::USER_B)->status($record->id()));
    }

    public function testUnknownJobIsNotFound(): void
    {
        $this->startJob();

        $this->assertReason(ZipJobException::NOT_FOUND, fn () => $this->service()->status(ZipJobId::generate()));
    }

    public function testNewStartReplacesTheUsersPreviousJob(): void
    {
        $first  = $this->startJob();
        $second = $this->startJob();

        $this->assertSame([$second->id()], $this->jobFolders());
        $this->assertReason(ZipJobException::NOT_FOUND, fn () => $this->service()->status($first->id()));
        $this->assertSame(ZipJobRecord::RUNNING, $this->service()->status($second->id())->status());
    }

    public function testSiteCapRefusesAnotherRunningJob(): void
    {
        for ($user = 1; $user <= ZipJobService::MAX_RUNNING_JOBS; ++$user) {
            $this->startJob($user);
        }

        $this->assertReason(ZipJobException::SITE_BUSY, fn () => $this->startJob(100));
        $this->assertCount(ZipJobService::MAX_RUNNING_JOBS, $this->jobFolders());
        $this->assertNull($this->store->forUser(100));
    }

    public function testSiteCapLetsAUserReplaceTheirOwnJob(): void
    {
        for ($user = 1; $user <= ZipJobService::MAX_RUNNING_JOBS; ++$user) {
            $this->startJob($user);
        }

        $this->assertSame(ZipJobRecord::RUNNING, $this->startJob(1)->status());
    }

    public function testFinishedJobsDoNotCountAgainstTheSiteCap(): void
    {
        for ($user = 1; $user <= ZipJobService::MAX_RUNNING_JOBS; ++$user) {
            $this->service($user)->step($this->startJob($user)->id());
        }

        $this->assertSame(ZipJobRecord::RUNNING, $this->startJob(100)->status());
    }

    public function testEnoughDiskSpaceStarts(): void
    {
        $this->freeSpace = 1.0e6;

        $this->assertSame(ZipJobRecord::RUNNING, $this->startJob()->status());
    }

    public function testTooLittleDiskSpaceLeavesNoJob(): void
    {
        $this->freeSpace = 2000.0;

        $this->assertReason(ZipJobException::NO_SPACE, fn () => $this->startJob());
        $this->assertSame([], $this->jobFolders());
        $this->assertNull($this->store->forUser(self::USER_A));
    }

    public function testUnknownDiskSpaceStarts(): void
    {
        $this->freeSpace = false;

        $this->assertSame(ZipJobRecord::RUNNING, $this->startJob()->status());
    }

    public function testTooLargeDuringStartLeavesNoFolderAndNoRecord(): void
    {
        $previous = $this->startJob();
        $entries  = (function () {
            yield $this->fileEntry('a.txt');

            throw new ZipSourceException(ZipSourceException::TOO_LARGE);
        })();

        try {
            $this->service()->start($this->root, $entries, 'big.zip', self::TARGETS);
            $this->fail('A too_large source must stop the start.');
        } catch (ZipSourceException $e) {
            $this->assertSame(ZipSourceException::TOO_LARGE, $e->reason());
        }

        $this->assertSame([], $this->jobFolders());
        $this->assertNull($this->store->forUser(self::USER_A));
        $this->assertReason(ZipJobException::NOT_FOUND, fn () => $this->service()->status($previous->id()));
    }

    public function testWriterErrorDuringStartLeavesNoFolderAndNoRecord(): void
    {
        $this->expectException(ZipWriterException::class);

        try {
            $this->service()->start($this->root, ['not an entry'], 'bad.zip', self::TARGETS);
        } finally {
            $this->assertSame([], $this->jobFolders());
            $this->assertNull($this->store->forUser(self::USER_A));
        }
    }

    public function testBusyStepKeepsTheJob(): void
    {
        $id     = $this->startJob()->id();
        $holder = ResumableZipWriter::open($this->folder->jobDir($id), self::SECRET);

        try {
            $this->assertReason(ZipJobException::BUSY, fn () => $this->service()->step($id));
        } finally {
            $holder->close();
        }

        $this->assertSame([$id], $this->jobFolders());
        $this->assertSame(ZipJobRecord::RUNNING, $this->service()->status($id)->status());
        $this->assertSame(ZipJobRecord::FINISHED, $this->service()->step($id)->status());
    }

    public function testDamagedJobFailsAndItsFilesAreDeleted(): void
    {
        $id = $this->startJob()->id();
        file_put_contents($this->folder->jobDir($id) . '/state.json', '{"broken":true}');

        $record = $this->service()->step($id);

        $this->assertSame(ZipJobRecord::FAILED, $record->status());
        $this->assertSame([], $this->jobFolders());
        $this->assertSame(ZipJobRecord::FAILED, $this->service()->status($id)->status());
        $this->assertSame(ZipJobRecord::FAILED, $this->service()->step($id)->status());
    }

    public function testStepOfAJobReplacedDuringTheStepIsNotFound(): void
    {
        $old = $this->startJob();
        file_put_contents($this->folder->jobDir($old->id()) . '/state.json', '{"broken":true}');
        $newer   = ZipJobRecord::create(ZipJobId::generate(), self::USER_A, 'b.zip', time(), $this->root, self::TARGETS);
        $records = self::replacedAfterFirstRead($this->records, $newer);
        $service = new ZipJobService(self::USER_A, new ZipJobStore($records, $this->folder), self::SECRET);

        $this->assertReason(ZipJobException::NOT_FOUND, fn () => $service->step($old->id()));
        $this->assertSame($newer->id(), $this->store->forUser(self::USER_A)->id());
    }

    public function testStatusNeverOpensTheWriter(): void
    {
        $id     = $this->startJob()->id();
        $holder = ResumableZipWriter::open($this->folder->jobDir($id), self::SECRET);

        try {
            $this->assertSame(ZipJobRecord::RUNNING, $this->service()->status($id)->status());
        } finally {
            $holder->close();
        }

        unlink($this->folder->jobDir($id) . '/state.json');
        $this->assertSame(ZipJobRecord::RUNNING, $this->service()->status($id)->status());
    }

    public function testNoRecordIsStoredWhileTheWalkRuns(): void
    {
        $seen    = [];
        $entries = (function () use (&$seen): Generator {
            foreach ($this->entries() as $entry) {
                $seen[] = $this->store->forUser(self::USER_A);

                yield $entry;
            }
        })();

        $record = $this->service()->start($this->root, $entries, 'files.zip', self::TARGETS);

        $this->assertSame([null, null], $seen);
        $this->assertSame($record->id(), $this->store->forUser(self::USER_A)->id());
    }

    public function testCancelDeletesFilesAndRecord(): void
    {
        $id = $this->startJob()->id();

        $this->service()->cancel($id);

        $this->assertSame([], $this->jobFolders());
        $this->assertNull($this->store->forUser(self::USER_A));
    }

    public function testSaveIfCurrentDoesNotBringBackADeletedJob(): void
    {
        $record = $this->startJob();
        $this->store->delete($record);

        $this->store->saveIfCurrent($record->withStatus(ZipJobRecord::FAILED, time()));

        $this->assertNull($this->store->forUser(self::USER_A));
    }

    public function testOlderThanListsRecordsNotChangedSinceTheCutoff(): void
    {
        $old = $this->startJob(self::USER_A);
        $this->store->save($old->withStatus(ZipJobRecord::FINISHED, 1000));
        $new = $this->startJob(self::USER_B);

        $ids = array_map(static fn (ZipJobRecord $record) => $record->id(), $this->store->olderThan(2000));

        $this->assertSame([$old->id()], $ids);
        $this->assertNotContains($new->id(), $ids);
    }

    public function testOrphanIdsListsOldFoldersWithoutARecord(): void
    {
        $kept   = $this->startJob(self::USER_A);
        $orphan = $this->startJob(self::USER_B);
        $this->records->delete(self::USER_B);
        touch($this->folder->jobDir($orphan->id()), 1000);

        $this->assertSame([$orphan->id()], $this->store->orphanIds(2000));
        $this->assertSame([], $this->store->orphanIds(500));
        $this->assertNotContains($kept->id(), $this->store->orphanIds(PHP_INT_MAX));
    }

    public function testDeleteAllRemovesEveryRecordAndTheJobsFolder(): void
    {
        $this->startJob(self::USER_A);
        $this->startJob(self::USER_B);

        $this->store->deleteAll();

        $this->assertSame([], $this->records->all());
        $this->assertDirectoryDoesNotExist($this->jobsDir);
    }

    /**
     * Time limits and the step budget they give.
     */
    public static function timeLimits(): array
    {
        return [
            'no limit'       => [0, 10.0],
            'negative'       => [-1, 10.0],
            '30 s'           => [30, 10.0],
            '300 s'          => [300, 10.0],
            '15 s'           => [15, 5.0],
            '6 s'            => [6, 2.0],
        ];
    }

    #[DataProvider('timeLimits')]
    public function testStepBudgetIsASafeShareOfTheTimeLimit(int $limit, float $budget): void
    {
        $this->assertEqualsWithDelta($budget, ZipJobService::stepBudget($limit), 0.0001);
    }

    /**
     * Runs the call and checks it throws ZipJobException with the reason.
     */
    private function assertReason(string $reason, callable $call): void
    {
        try {
            $call();
        } catch (ZipJobException $e) {
            $this->assertSame($reason, $e->reason());

            return;
        }

        $this->fail('Expected ZipJobException ' . $reason);
    }

    /**
     * Wraps records so the user's slot gets the replacement right after the first read, like a start in a parallel request.
     */
    private static function replacedAfterFirstRead(ZipJobRecords $inner, ZipJobRecord $replacement): ZipJobRecords
    {
        return new class($inner, $replacement) implements ZipJobRecords {
            private ZipJobRecords $inner;

            private ?ZipJobRecord $replacement;

            public function __construct(ZipJobRecords $inner, ZipJobRecord $replacement)
            {
                $this->inner       = $inner;
                $this->replacement = $replacement;
            }

            public function forUser(int $userId): ?ZipJobRecord
            {
                $record = $this->inner->forUser($userId);
                if ($this->replacement !== null) {
                    $this->inner->save($this->replacement);
                    $this->replacement = null;
                }

                return $record;
            }

            public function save(ZipJobRecord $record): void
            {
                $this->inner->save($record);
            }

            public function delete(int $userId): void
            {
                $this->inner->delete($userId);
            }

            public function deleteAll(): void
            {
                $this->inner->deleteAll();
            }

            public function all(): array
            {
                return $this->inner->all();
            }
        };
    }
}
