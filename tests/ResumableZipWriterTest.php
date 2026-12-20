<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\ZipCompression;
use BitApps\FM\Providers\FileManager\Zip\ZipJobBusyException;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ZipWriterTestCase.php';

/**
 * Zip structure, stepping, resume and ZIP64 behaviour of the resumable zip writer.
 *
 * @internal
 *
 * @coversNothing
 */
class ResumableZipWriterTest extends ZipWriterTestCase
{
    private const SPLIT_FILE_SIZE = 3500000;

    private const ENTRY_COUNT_FOR_ZIP64 = 65536;

    private const ZIP64_END_SIGNATURE = "PK\x06\x06";

    private const ZIP64_LOCATOR_SIGNATURE = "PK\x06\x07";

    public function testStoreAndDeflateEntriesRoundTrip(): void
    {
        $text = str_repeat("line of text\n", 5000);
        $this->makeFile('docs/readme.txt', $text);
        $this->makeFile('docs/photo.jpg', random_bytes(70000));
        $this->makeFile('docs/empty.txt', '');
        $this->makeFile('docs/empty.png', '');
        $this->startJob([
            $this->folderEntry('docs'),
            $this->fileEntry('docs/readme.txt'),
            $this->fileEntry('docs/photo.jpg'),
            $this->fileEntry('docs/empty.txt'),
            $this->fileEntry('docs/empty.png'),
        ]);

        $this->assertSame(1, $this->runJob());
        $this->assertZipHolds([
            'docs/'           => '',
            'docs/readme.txt' => $text,
            'docs/photo.jpg'  => file_get_contents($this->root . '/docs/photo.jpg'),
            'docs/empty.txt'  => '',
            'docs/empty.png'  => '',
        ]);
        $this->assertLessThan(\strlen($text) / 10, filesize($this->zipPath()) - 70000);
    }

    public function testCompressedExtensionsAreStoredAndOthersDeflated(): void
    {
        $this->makeFile('a.txt', str_repeat('a', 1000));
        $this->makeFile('b.JPG', str_repeat('b', 1000));
        $this->makeFile('c.docx', str_repeat('c', 1000));
        $this->startJob([$this->folderEntry('dir'), $this->fileEntry('a.txt'), $this->fileEntry('b.JPG'), $this->fileEntry('c.docx')]);
        $this->runJob();

        $this->assertSame(
            ['dir/' => ZipCompression::STORE, 'a.txt' => ZipCompression::DEFLATE, 'b.JPG' => ZipCompression::STORE, 'c.docx' => ZipCompression::STORE],
            $this->zipMethods()
        );
    }

    #[DataProvider('compressionChoices')]
    public function testCompressionChoiceByExtension(string $name, int $method): void
    {
        $this->assertSame($method, ZipCompression::methodFor(new ZipSourceEntry($name, '/x', 1, 0, false)));
    }

    public static function compressionChoices(): array
    {
        return [
            'text'         => ['notes.txt', ZipCompression::DEFLATE],
            'no extension' => ['Makefile', ZipCompression::DEFLATE],
            'php'          => ['index.php', ZipCompression::DEFLATE],
            'svg'          => ['logo.svg', ZipCompression::DEFLATE],
            'jpeg'         => ['a/photo.jpeg', ZipCompression::STORE],
            'upper case'   => ['VIDEO.MP4', ZipCompression::STORE],
            'zip'          => ['backup.zip', ZipCompression::STORE],
            'tar gz'       => ['backup.tar.gz', ZipCompression::STORE],
            'office'       => ['sheet.xlsx', ZipCompression::STORE],
            'pdf'          => ['manual.pdf', ZipCompression::STORE],
        ];
    }

    #[DataProvider('splitModes')]
    public function testOneFileSplitOverManySteps(string $name, int $method): void
    {
        $content = random_bytes(intdiv(self::SPLIT_FILE_SIZE, 2)) . str_repeat('compressible ', intdiv(self::SPLIT_FILE_SIZE, 26));
        $this->makeFile($name, $content);
        $this->startJob([$this->fileEntry($name)]);

        $this->assertGreaterThanOrEqual(4, $this->runJob(0.0));
        $this->assertZipHolds([$name => $content]);
        $this->assertSame([$name => $method], $this->zipMethods());
    }

    public static function splitModes(): array
    {
        return [
            'deflate' => ['big.bin', ZipCompression::DEFLATE],
            'store'   => ['big.zip', ZipCompression::STORE],
        ];
    }

    public function testKilledStepsWithUnsavedWritesResumeToValidZip(): void
    {
        $expected = $this->makeMixedFiles();
        $this->startJob($this->entriesFor($expected));
        $stateFile = $this->jobDir . '/state.json';

        for ($steps = 0; $steps < 100; ++$steps) {
            $savedState = file_get_contents($stateFile);
            // The killed run does all the work (patching headers the redo has not reached yet), so the redo stops elsewhere.
            ResumableZipWriter::open($this->jobDir, self::SECRET)->step(10.0);
            file_put_contents($stateFile, $savedState);
            file_put_contents($this->zipPath(), 'partial data of a killed step', FILE_APPEND);
            file_put_contents($this->jobDir . '/central.bin', 'partial record', FILE_APPEND);
            if (ResumableZipWriter::open($this->jobDir, self::SECRET)->step(0.0)->isFinished()) {
                break;
            }
        }

        $this->assertGreaterThan(3, $steps);
        $this->assertZipHolds($expected);
    }

    public function testOpenRollsBackUnsavedBytes(): void
    {
        $this->makeFile('a.txt', 'hello');
        $writer = $this->startJob([$this->fileEntry('a.txt')]);
        $writer->step(10.0);
        $writer->close();
        $size = filesize($this->zipPath());
        file_put_contents($this->zipPath(), 'junk', FILE_APPEND);
        clearstatcache();

        ResumableZipWriter::open($this->jobDir, self::SECRET);

        clearstatcache();
        $this->assertSame($size, filesize($this->zipPath()));
    }

    public function testFileShorterThanSavedStateIsRefused(): void
    {
        $this->makeFile('a.txt', 'hello');
        $this->startJob([$this->fileEntry('a.txt')])->step(10.0);
        file_put_contents($this->zipPath(), 'cut');

        $this->expectException(ZipWriterException::class);
        ResumableZipWriter::open($this->jobDir, self::SECRET);
    }

    public function testZip64EntryCountWithMoreThan65535Entries(): void
    {
        $this->makeFile('tiny.txt', 'x');
        $source   = $this->root . '/tiny.txt';
        $mtime    = filemtime($source);
        $entries  = static function () use ($source, $mtime) {
            for ($i = 0; $i < self::ENTRY_COUNT_FOR_ZIP64; ++$i) {
                yield $i % 2 === 0
                    ? new ZipSourceEntry('d/' . $i, $source, 0, $mtime, true)
                    : new ZipSourceEntry('f/' . $i . '.txt', $source, 1, $mtime, false);
            }
        };
        $this->startJob($entries());

        $progress = ResumableZipWriter::open($this->jobDir, self::SECRET)->step(60.0);

        $this->assertTrue($progress->isFinished());
        $this->assertSame(self::ENTRY_COUNT_FOR_ZIP64, $progress->entriesDone());
        $this->assertZip64EndRecords();
        $this->assertSame(0xFFFF, unpack('v', substr($this->zipTail(), -12, 2))[1]);
        $this->assertZipHolds($this->expectedEntryNames(self::ENTRY_COUNT_FOR_ZIP64));
    }

    public function testZip64FieldsWithLoweredThreshold(): void
    {
        $expected = [
            'empty.txt'     => '',
            'small.bin'     => random_bytes(500),
            'near.bin'      => random_bytes(9500),
            'large.bin'     => random_bytes(50000),
            'large.txt'     => str_repeat('zip64 ', 20000),
            'after/'        => '',
            'after/end.txt' => 'last entry, offset past the threshold',
        ];
        foreach ($expected as $name => $content) {
            if (substr($name, -1) !== '/') {
                $this->makeFile($name, $content);
            }
        }

        $this->startJob($this->entriesFor($expected), 10000);
        $this->runJob(0.0);

        $this->assertZip64EndRecords();
        $this->assertStringContainsString(pack('vv', 1, 16), $this->localHeaderOf('large.bin'));
        $this->assertStringNotContainsString(pack('vv', 1, 16), $this->localHeaderOf('small.bin'));
        $this->assertZipHolds($expected);
    }

    public function testDefaultThresholdKeepsSmallZipsClassic(): void
    {
        $this->makeFile('a.txt', 'hello');
        $this->startJob([$this->fileEntry('a.txt')]);
        $this->runJob();

        $this->assertStringNotContainsString(self::ZIP64_END_SIGNATURE, $this->zipTail());
        $this->assertZipHolds(['a.txt' => 'hello']);
    }

    public function testEmptyJobBuildsEmptyZip(): void
    {
        $this->startJob([]);

        $this->assertSame(1, $this->runJob());
        $this->assertSame("PK\x05\x06" . str_repeat("\0", 18), file_get_contents($this->zipPath()));
    }

    public function testProgressCountsEntriesAndBytes(): void
    {
        $this->makeFile('a.txt', str_repeat('a', 100));
        $this->makeFile('b.txt', str_repeat('b', 50));
        $writer = $this->startJob([$this->folderEntry('d'), $this->fileEntry('a.txt'), $this->fileEntry('b.txt')]);

        $this->assertSame(
            ['bytesDone' => 0, 'bytesTotal' => 150, 'entriesDone' => 0, 'entriesTotal' => 3, 'finished' => false],
            $writer->progress()->toArray()
        );
        $this->assertSame(
            ['bytesDone' => 150, 'bytesTotal' => 150, 'entriesDone' => 3, 'entriesTotal' => 3, 'finished' => true],
            $writer->step(10.0)->toArray()
        );
    }

    public function testStepOnFinishedJobChangesNothing(): void
    {
        $this->makeFile('a.txt', 'hello');
        $this->startJob([$this->fileEntry('a.txt')]);
        $this->runJob();
        $zip = file_get_contents($this->zipPath());

        $progress = ResumableZipWriter::open($this->jobDir, self::SECRET)->step(10.0);

        $this->assertTrue($progress->isFinished());
        $this->assertSame($zip, file_get_contents($this->zipPath()));
    }

    public function testJobFilesArePrivate(): void
    {
        $this->makeFile('a.txt', 'hello');
        $this->startJob([$this->fileEntry('a.txt')])->step(10.0);

        $this->assertSame(0700, fileperms($this->jobDir) & 0777);
        foreach (['index.php', 'job.lock', 'entries.jsonl', 'archive.zip', 'central.bin', 'state.json'] as $file) {
            $this->assertSame(0600, fileperms($this->jobDir . '/' . $file) & 0777, $file);
        }

        $this->assertSame("<?php\n// Silence is golden.\n", file_get_contents($this->jobDir . '/index.php'));
    }

    public function testExistingJobFolderIsMadePrivate(): void
    {
        mkdir($this->jobDir, 0755, true);
        $this->startJob([]);

        $this->assertSame(0700, fileperms($this->jobDir) & 0777);
    }

    public function testSecondWriterOnSameJobIsBusyUntilClosed(): void
    {
        $writer = $this->startJob([]);

        try {
            ResumableZipWriter::open($this->jobDir, self::SECRET);
            $this->fail('A second writer got the job.');
        } catch (ZipJobBusyException $e) {
            $this->assertSame(0, filesize($this->zipPath()));
        }

        $writer->close();
        $this->assertTrue(ResumableZipWriter::open($this->jobDir, self::SECRET)->step(10.0)->isFinished());
    }

    public function testFinishedZipOpensForManyReadersButNotForAWriter(): void
    {
        $this->makeFile('a.txt', 'alpha');
        $this->startJob([$this->fileEntry('a.txt')])->close();
        $this->runJob();

        $first  = ResumableZipWriter::openFinished($this->jobDir, self::SECRET);
        $second = ResumableZipWriter::openFinished($this->jobDir, self::SECRET);

        try {
            ResumableZipWriter::open($this->jobDir, self::SECRET);
            $this->fail('A writer got a job that is being read.');
        } catch (ZipJobBusyException $e) {
            $this->assertSame($first->zipPath(), $second->zipPath());
        } finally {
            $first->close();
            $second->close();
        }
    }

    public function testReadOnlyWriterRefusesSteps(): void
    {
        $this->startJob([])->close();
        $this->runJob();
        $reader = ResumableZipWriter::openFinished($this->jobDir, self::SECRET);

        try {
            $this->expectExceptionMessage('only to read');
            $reader->step(10.0);
        } finally {
            $reader->close();
        }
    }

    public function testUnfinishedJobDoesNotOpenForReading(): void
    {
        $this->makeFile('a.txt', 'alpha');
        $this->startJob([$this->fileEntry('a.txt')])->close();

        $this->expectExceptionMessage('not finished');
        ResumableZipWriter::openFinished($this->jobDir, self::SECRET);
    }

    public function testClosedWriterRefusesSteps(): void
    {
        $writer = $this->startJob([]);
        $writer->close();

        $this->expectExceptionMessage('closed or failed');
        $writer->step(10.0);
    }

    public function testFailedWriterRefusesFurtherSteps(): void
    {
        $this->makeFile('log.txt', 'first part');
        $writer = $this->startJob([$this->fileEntry('log.txt')]);
        file_put_contents($this->root . '/log.txt', 'first');

        try {
            $writer->step(10.0);
            $this->fail('A short read was accepted.');
        } catch (ZipWriterException $e) {
            $this->assertStringContainsString('shorter', $e->getMessage());
        }

        $this->expectExceptionMessage('closed or failed');
        $writer->step(10.0);
    }

    public function testStartRefusesFolderThatHoldsAJob(): void
    {
        $this->startJob([])->close();

        $this->expectException(ZipWriterException::class);
        $this->startJob([]);
    }

    public function testStartRefusesMissingRoot(): void
    {
        $this->expectException(ZipWriterException::class);
        ResumableZipWriter::start($this->jobDir, $this->tempDir . '/missing', self::SECRET, []);
    }

    public function testFileGrownAfterScanIsCutAtScannedSize(): void
    {
        $this->makeFile('log.txt', 'first part');
        $this->startJob([$this->fileEntry('log.txt')]);
        file_put_contents($this->root . '/log.txt', ' and more', FILE_APPEND);

        $this->runJob();

        $this->assertZipHolds(['log.txt' => 'first part']);
    }

    public function testFileShrunkAfterScanFailsJob(): void
    {
        $this->makeFile('log.txt', 'first part');
        $this->startJob([$this->fileEntry('log.txt')]);
        file_put_contents($this->root . '/log.txt', 'first');

        $this->expectException(ZipWriterException::class);
        $this->runJob();
    }

    public function testSkipModeLeavesOutAVanishedFile(): void
    {
        $this->makeFile('a.txt', 'aaa');
        $this->makeFile('b.txt', 'bbb');
        $this->makeFile('c.txt', 'ccc');
        $this->startSkipJob([$this->fileEntry('a.txt'), $this->fileEntry('b.txt'), $this->fileEntry('c.txt')]);
        unlink($this->root . '/b.txt');

        $this->runJob();

        $this->assertZipHolds(['a.txt' => 'aaa', 'c.txt' => 'ccc']);
        $this->assertSame(['b.txt'], ResumableZipWriter::openFinished($this->jobDir, self::SECRET)->skippedEntries());
    }

    public function testSkipModeLeavesOutAFileThatShrankMidway(): void
    {
        $this->makeFile('a.txt', 'aaa');
        $this->makeFile('big.bin', random_bytes(3 * 1048576));
        $this->makeFile('c.txt', 'ccc');
        $this->startSkipJob([$this->fileEntry('a.txt'), $this->fileEntry('big.bin'), $this->fileEntry('c.txt')]);
        $this->stepOnce();
        $this->stepOnce();
        $this->assertGreaterThan(3, ResumableZipWriter::open($this->jobDir, self::SECRET)->progress()->bytesDone());
        file_put_contents($this->root . '/big.bin', 'short');

        $this->runJob(0.0);

        $this->assertZipHolds(['a.txt' => 'aaa', 'c.txt' => 'ccc']);
        $writer = ResumableZipWriter::openFinished($this->jobDir, self::SECRET);
        $this->assertSame(['big.bin'], $writer->skippedEntries());
        $this->assertSame(6, $writer->progress()->bytesDone());
        $this->assertSame(3, $writer->progress()->entriesDone());
    }

    public function testWithoutSkipModeAVanishedFileStillFails(): void
    {
        $this->makeFile('a.txt', 'aaa');
        $this->startJob([$this->fileEntry('a.txt')]);
        unlink($this->root . '/a.txt');

        $this->expectException(ZipWriterException::class);
        $this->runJob();
    }

    public function testSkipFlagSurvivesReopen(): void
    {
        $this->makeFile('a.txt', 'aaa');
        $this->makeFile('b.txt', 'bbb');
        $this->startSkipJob([$this->fileEntry('a.txt'), $this->fileEntry('b.txt')]);
        $this->stepOnce();
        unlink($this->root . '/b.txt');

        $this->runJob();

        $this->assertZipHolds(['a.txt' => 'aaa']);
        $this->assertSame(['b.txt'], ResumableZipWriter::openFinished($this->jobDir, self::SECRET)->skippedEntries());
    }

    /**
     * Starts a job that skips sources which vanish or shrink, and releases it like a finished request.
     */
    private function startSkipJob(array $entries): void
    {
        ResumableZipWriter::start($this->jobDir, $this->root, self::SECRET, $entries, 0xFFFFFFFF, true)->close();
    }

    /**
     * Runs one step with no time budget (one piece of work) in its own writer, like one request.
     */
    private function stepOnce(): void
    {
        $writer = ResumableZipWriter::open($this->jobDir, self::SECRET);
        $writer->step(0.0);
        $writer->close();
    }

    /**
     * Creates files of several kinds and sizes; returns zip name => content.
     *
     * @return array<string, string>
     */
    private function makeMixedFiles(): array
    {
        $expected = [
            'folder/'            => '',
            'folder/big.bin'     => random_bytes(2500000),
            'folder/big.mp4'     => random_bytes(2200000),
            'folder/text.txt'    => str_repeat("resume me\n", 150000),
            'folder/empty.txt'   => '',
            'folder/sub/'        => '',
            'folder/sub/one.txt' => '1',
        ];
        foreach ($expected as $name => $content) {
            if (substr($name, -1) !== '/') {
                $this->makeFile($name, $content);
            }
        }

        return $expected;
    }

    /**
     * Builds entries for zip names (folders end with "/") of files below the root.
     *
     * @return ZipSourceEntry[]
     */
    private function entriesFor(array $expected): array
    {
        $entries = [];
        foreach (array_keys($expected) as $name) {
            $entries[] = substr($name, -1) === '/' ? $this->folderEntry(rtrim($name, '/')) : $this->fileEntry($name);
        }

        return $entries;
    }

    /** Returns zip name => content for every entry of the big entry-count job. */
    private function expectedEntryNames(int $count): array
    {
        $names = [];
        for ($i = 0; $i < $count; ++$i) {
            $names[$i % 2 === 0 ? 'd/' . $i . '/' : 'f/' . $i . '.txt'] = $i % 2 === 0 ? '' : 'x';
        }

        return $names;
    }

    /** Checks that the zip ends with a ZIP64 end record, its locator and the classic end record. */
    private function assertZip64EndRecords(): void
    {
        $tail = $this->zipTail();
        $this->assertSame(self::ZIP64_END_SIGNATURE, substr($tail, -98, 4));
        $this->assertSame(self::ZIP64_LOCATOR_SIGNATURE, substr($tail, -42, 4));
    }

    /** Returns the last 200 bytes of the zip. */
    private function zipTail(): string
    {
        $zip = file_get_contents($this->zipPath());

        return substr($zip, -200);
    }

    /** Returns the local header (fixed part, name and extra) of the named entry. */
    private function localHeaderOf(string $name): string
    {
        $zip    = file_get_contents($this->zipPath());
        $offset = 0;
        while (($start = strpos($zip, "PK\x03\x04", $offset)) !== false) {
            $header = unpack('vnameLength/vextraLength', substr($zip, $start + 26, 4));
            if (substr($zip, $start + 30, $header['nameLength']) === $name) {
                return substr($zip, $start, 30 + $header['nameLength'] + $header['extraLength']);
            }

            $offset = $start + 4;
        }

        $this->fail('No local header for ' . $name);
    }
}
