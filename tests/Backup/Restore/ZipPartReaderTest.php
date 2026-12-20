<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\DamagedPart;
use BitApps\FM\Backup\Restore\ZipPartReader;
use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Tests\ZipWriterTestCase;

require_once __DIR__ . '/../../ZipWriterTestCase.php';

/**
 * Reads this plugin's own backup parts in steps: stored and deflated entries, ZIP64, resume, and every way a part can be damaged.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipPartReaderTest extends ZipWriterTestCase
{
    private const MB = 1048576;

    private const CENTRAL_SIGNATURE = "PK\x01\x02";

    private const CENTRAL_METHOD = 10;

    private const CENTRAL_CRC = 16;

    private const CENTRAL_SIZE = 24;

    private const CENTRAL_ATTRIBUTES = 38;

    private const CENTRAL_NAME = 46;

    private const LOCAL_NAME = 30;

    private string $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->target = $this->tempDir . '/staging';
        mkdir($this->target, 0700);
    }

    public function testExtractsStoredAndDeflatedEntries(): void
    {
        $this->buildZip(['plugins/a/a.php' => str_repeat('<?php echo 1;', 400), 'uploads/p.jpg' => random_bytes(5000), 'empty.txt' => ''], ['plugins', 'plugins/a']);

        $this->extractAll();

        $this->assertSame(str_repeat('<?php echo 1;', 400), file_get_contents($this->target . '/plugins/a/a.php'));
        $this->assertSame(file_get_contents($this->root . '/uploads/p.jpg'), file_get_contents($this->target . '/uploads/p.jpg'));
        $this->assertSame('', file_get_contents($this->target . '/empty.txt'));
        $this->assertDirectoryExists($this->target . '/plugins/a');
    }

    public function testEntryCountIsRead(): void
    {
        $this->buildZip(['a.txt' => 'a', 'b.txt' => 'b'], ['f']);

        $this->assertSame(3, ZipPartReader::open($this->zipPath(), 'wp-content')->entryCount());
    }

    public function testResumesAStoredEntryInTheMiddle(): void
    {
        $bytes = random_bytes(3 * self::MB + 10);
        $this->buildZip(['big.jpg' => $bytes]);

        $steps = $this->extractAll(0);

        $this->assertGreaterThanOrEqual(4, $steps);
        $this->assertSame($bytes, file_get_contents($this->target . '/big.jpg'));
    }

    public function testUnsavedTailOfAStoredEntryIsCutOnResume(): void
    {
        $bytes = random_bytes(2 * self::MB + 10);
        $this->buildZip(['big.jpg' => $bytes]);
        $cursor = $this->checked();
        $cursor = ZipPartReader::open($this->zipPath(), 'wp-content')->extractUntil($this->target, $cursor, 0);
        file_put_contents($this->target . '/big.jpg', str_repeat('x', 1000), FILE_APPEND);

        $this->extractAll(0, $cursor);

        $this->assertSame($bytes, file_get_contents($this->target . '/big.jpg'));
    }

    public function testDeflatedEntryRestartsAfterAnInterruptedStep(): void
    {
        $text = str_repeat('restore me ', 20000);
        $this->buildZip(['a.txt' => $text]);
        $cursor = $this->checked();
        file_put_contents($this->target . '/a.txt', 'half written junk');

        $this->extractAll(0, $cursor);

        $this->assertSame($text, file_get_contents($this->target . '/a.txt'));
    }

    public function testZip64PartIsRead(): void
    {
        $this->buildZip(['a.txt' => str_repeat('a', 300), 'b.jpg' => random_bytes(200)], ['f'], 16);

        $this->extractAll();

        $this->assertSame(str_repeat('a', 300), file_get_contents($this->target . '/a.txt'));
        $this->assertSame(200, filesize($this->target . '/b.jpg'));
    }

    public function testDatabasePartNamesKeepTheirFolder(): void
    {
        $this->buildZip(['database/000001.sql' => 'SELECT 1;'], ['database']);

        $this->extractAll(10 ** 18, [], 'database');

        $this->assertSame('SELECT 1;', file_get_contents($this->target . '/database/000001.sql'));
    }

    public function testBadNameRefusesThePartBeforeAnyWrite(): void
    {
        $this->buildZip(['aa.txt' => 'first', 'zz.txt' => 'second']);
        $this->patchCentral(1, self::CENTRAL_NAME, '../zzz');

        $this->assertDamaged('an entry has an unsafe name');
        $this->assertSame([], array_values(array_diff(scandir($this->target), ['.', '..'])));
    }

    public function testNameOutsideTheDatabaseFolderIsDamaged(): void
    {
        $this->buildZip(['database/000001.sql' => 'x', 'database/evil.php' => 'y'], ['database']);

        $this->assertDamaged('an entry has an unsafe name', 'database');
    }

    public function testLocalNameDifferentFromCentralIsDamaged(): void
    {
        $this->buildZip(['a.txt' => 'hello']);
        $this->patchAt(self::LOCAL_NAME, 'b');

        $this->assertDamaged('an entry does not match its header');
    }

    public function testCrcMismatchIsDamaged(): void
    {
        $this->buildZip(['a.txt' => 'hello']);
        $this->patchCentral(0, self::CENTRAL_CRC, pack('V', 12345));

        $this->assertDamaged('an entry does not match its checksum');
    }

    public function testInflatedSizeOverTheRecordIsDamaged(): void
    {
        $this->buildZip(['a.txt' => str_repeat('bomb ', 5000)]);
        $this->patchCentral(0, self::CENTRAL_SIZE, pack('V', 100));

        $this->assertDamaged('an entry is larger than its header says');
    }

    public function testSymlinkEntryIsDamaged(): void
    {
        $this->buildZip(['a.txt' => 'hello']);
        $this->patchCentral(0, self::CENTRAL_ATTRIBUTES, pack('V', 0120777 << 16));

        $this->assertDamaged('an entry is not a plain file or folder');
    }

    public function testUnknownMethodIsDamaged(): void
    {
        $this->buildZip(['a.txt' => 'hello']);
        $this->patchCentral(0, self::CENTRAL_METHOD, pack('v', 12));

        $this->assertDamaged('an entry uses an unknown compression');
    }

    public function testTruncatedPartIsDamaged(): void
    {
        $this->buildZip(['a.txt' => 'hello']);
        file_put_contents($this->zipPath(), substr((string) file_get_contents($this->zipPath()), 0, 40));

        $this->expectException(DamagedPart::class);
        ZipPartReader::open($this->zipPath(), 'wp-content');
    }

    public function testFileAndFolderWithTheSameNameIsDamaged(): void
    {
        $this->buildZip(['a' => 'file'], ['b']);
        $this->patchCentral(0, self::CENTRAL_NAME, 'a/');
        $this->patchAt(self::LOCAL_NAME, 'a/');

        $this->assertDamaged('a file and a folder have the same name');
    }

    /**
     * Builds a part from files (written below the root) and folders, the way the backup does.
     */
    private function buildZip(array $files, array $folders = [], int $zip64Threshold = 0xFFFFFFFF): void
    {
        $entries = [];
        foreach ($folders as $folder) {
            mkdir($this->root . '/' . $folder, 0700, true);
            $entries[] = $this->folderEntry($folder);
        }

        foreach ($files as $name => $content) {
            $this->makeFile($name, $content);
            $entries[] = $this->fileEntry($name);
        }

        ResumableZipWriter::start($this->jobDir, $this->root, self::SECRET, $entries, $zip64Threshold)->close();
        $this->runJob();
    }

    /**
     * Runs steps with fresh readers until the part is extracted; returns the step count.
     */
    private function extractAll(int $budgetNs = 10 ** 18, array $cursor = [], string $sourceId = 'wp-content'): int
    {
        for ($steps = 1; $steps < 10000; ++$steps) {
            $deadline = $budgetNs === 10 ** 18 ? PHP_INT_MAX : hrtime(true) + $budgetNs;
            $cursor   = ZipPartReader::open($this->zipPath(), $sourceId)->extractUntil($this->target, $cursor, $deadline);
            if (!empty($cursor['done'])) {
                return $steps;
            }
        }

        $this->fail('The part was not extracted.');
    }

    /**
     * Returns the cursor after the name check, before any entry is written.
     */
    private function checked(): array
    {
        $cursor = [];
        do {
            $cursor = ZipPartReader::open($this->zipPath(), 'wp-content')->extractUntil($this->target, $cursor, 0);
        } while (($cursor['phase'] ?? '') !== 'extract');

        return $cursor;
    }

    private function assertDamaged(string $reason, string $sourceId = 'wp-content'): void
    {
        try {
            $this->extractAll(10 ** 18, [], $sourceId);
            $this->fail('The part was not refused.');
        } catch (DamagedPart $e) {
            $this->assertSame('The backup part archive.zip is damaged: ' . $reason . '.', $e->getMessage());
        }
    }

    /**
     * Overwrites bytes of the n-th central record, at an offset from its start.
     */
    private function patchCentral(int $index, int $offset, string $bytes): void
    {
        $zip      = (string) file_get_contents($this->zipPath());
        $position = -1;
        for ($i = 0; $i <= $index; ++$i) {
            $position = (int) strpos($zip, self::CENTRAL_SIGNATURE, $position + 1);
        }

        $this->patchAt($position + $offset, $bytes);
    }

    private function patchAt(int $offset, string $bytes): void
    {
        $zip = (string) file_get_contents($this->zipPath());
        file_put_contents($this->zipPath(), substr_replace($zip, $bytes, $offset, \strlen($bytes)));
    }
}
