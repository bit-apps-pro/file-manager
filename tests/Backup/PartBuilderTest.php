<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Job\PartBuilder;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once __DIR__ . '/../Drive/InMemoryStorage.php';
require_once __DIR__ . '/BackupTempDir.php';

/**
 * One backup part: pack a batch into a local zip, upload it in parts, then delete the local zip.
 *
 * @internal
 *
 * @coversNothing
 */
final class PartBuilderTest extends TestCase
{
    use BackupTempDir;

    private const SECRET = 'part-builder-test-secret';

    private const REMOTE = 'bit-file-manager-backups/site/20261220-120000-abcdef/wp-content-001.zip';

    private InMemoryStorage $storage;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->writeFiles(['root/a.txt' => str_repeat('a', 300), 'root/sub/b.txt' => 'bee']);
        $this->storage                 = new InMemoryStorage();
        $this->storage->uploadPartSize = 64;
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testPacksUploadsAndDeletesLocalZip(): void
    {
        $this->buildToEnd();

        $this->assertSame(['a.txt' => str_repeat('a', 300), 'sub/b.txt' => 'bee'], $this->unzip($this->storage->items[self::REMOTE]));
        $this->assertDirectoryDoesNotExist($this->dir . '/part');
        $this->assertSame(1, $this->storage->callCount('finishUpload'));
    }

    public function testEntriesOverTheDeflateLimitAreStored(): void
    {
        $this->buildToEnd(100);

        $zipFile = $this->dir . '/check.zip';
        file_put_contents($zipFile, $this->storage->items[self::REMOTE]);
        $zip = new ZipArchive();
        $zip->open($zipFile);
        $this->assertSame(ZipArchive::CM_STORE, $zip->statName('a.txt')['comp_method']);
        $this->assertSame(ZipArchive::CM_DEFLATE, $zip->statName('sub/b.txt')['comp_method']);
        $zip->close();
    }

    public function testDeflateLimitForBackupsIs256Mb(): void
    {
        $this->assertSame(256 * 1048576, PartBuilder::DEFLATE_MAX_BYTES);
    }

    public function testResultHasSizeSha256AndUnpackedBytes(): void
    {
        $result = $this->buildToEnd()->result();

        $stored = $this->storage->items[self::REMOTE];
        $this->assertSame(['file' => 'wp-content-001.zip', 'size' => \strlen($stored), 'sha256' => hash('sha256', $stored), 'rawBytes' => 303, 'skipped' => []], $result);
    }

    public function testUploadIsRecordedBeforeTheLocalZipIsDeleted(): void
    {
        $builder = $this->start();
        while ($builder->state()['phase'] !== PartBuilder::UPLOADED) {
            $this->assertFalse($builder->step(self::later()));
            $builder = PartBuilder::fromState($this->dir . '/part', self::SECRET, $this->storage, $builder->state());
        }

        $this->assertFileExists($this->dir . '/part/archive.zip');
        $this->assertTrue($builder->step(self::later()));
        $this->assertDirectoryDoesNotExist($this->dir . '/part');
    }

    public function testVanishedSourceIsSkipped(): void
    {
        $builder = $this->start();
        unlink($this->dir . '/root/sub/b.txt');
        while (!$builder->step(self::later()));

        $this->assertSame(['sub/b.txt'], $builder->result()['skipped']);
        $this->assertSame(['a.txt'], array_keys($this->unzip($this->storage->items[self::REMOTE])));
    }

    public function testAbortStopsTheUploadAndDeletesTheLocalZip(): void
    {
        $builder = $this->start();
        while ($builder->state()['phase'] === PartBuilder::PACK) {
            $builder->step(self::later());
        }

        $builder->step(self::later());
        $builder->abort();

        $this->assertSame(1, $this->storage->callCount('abortUpload'));
        $this->assertArrayNotHasKey(self::REMOTE, $this->storage->items);
        $this->assertDirectoryDoesNotExist($this->dir . '/part');
    }

    public function testStartReplacesALeftOverPackFolder(): void
    {
        $this->start();

        $this->buildToEnd();

        $this->assertArrayHasKey(self::REMOTE, $this->storage->items);
    }

    /**
     * Starts a part over the test root.
     */
    private function start(int $deflateMaxBytes = PartBuilder::DEFLATE_MAX_BYTES): PartBuilder
    {
        $entries = [
            new ZipSourceEntry('a.txt', $this->dir . '/root/a.txt', 300, 0, false),
            new ZipSourceEntry('sub/b.txt', $this->dir . '/root/sub/b.txt', 3, 0, false),
        ];

        return PartBuilder::start($this->dir . '/part', self::SECRET, $this->dir . '/root', $entries, true, $this->storage, self::REMOTE, $deflateMaxBytes);
    }

    /**
     * Runs a new part to the end, rebuilding the builder from its state between steps like separate requests do.
     */
    private function buildToEnd(int $deflateMaxBytes = PartBuilder::DEFLATE_MAX_BYTES): PartBuilder
    {
        $builder = $this->start($deflateMaxBytes);
        while (!$builder->step(self::later())) {
            $builder = PartBuilder::fromState($this->dir . '/part', self::SECRET, $this->storage, $builder->state());
        }

        return $builder;
    }
}
