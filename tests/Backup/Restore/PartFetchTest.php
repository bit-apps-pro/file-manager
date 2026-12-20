<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\DamagedPart;
use BitApps\FM\Backup\Restore\PartFetch;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Tests\Backup\BackupTempDir;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Drive/InMemoryStorage.php';
require_once __DIR__ . '/../BackupTempDir.php';

/**
 * Downloads one backup part in ranges across steps and checks its SHA-256 against the manifest.
 *
 * @internal
 *
 * @coversNothing
 */
final class PartFetchTest extends TestCase
{
    use BackupTempDir;

    private const REMOTE = 'bit-file-manager-backups/site/20261220-120000-abcdef/wp-content-001.zip';

    private const SIZE = 2 * PartFetch::CHUNK + 5;

    private InMemoryStorage $storage;

    private string $bytes;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->bytes                         = random_bytes(self::SIZE);
        $this->storage                       = new InMemoryStorage();
        $this->storage->items[self::REMOTE]  = $this->bytes;
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testDownloadsInChunksAndChecksTheHash(): void
    {
        $steps = $this->fetchAll(PartFetch::start(self::REMOTE, $this->local(), self::SIZE, hash('sha256', $this->bytes)));

        $this->assertSame(3, $steps);
        $this->assertSame($this->bytes, file_get_contents($this->local()));
        $this->assertSame(3, $this->storage->callCount('downloadRange'));
        $this->assertSame([basename($this->local())], array_values(array_diff(scandir($this->dir), ['.', '..'])));
    }

    public function testResumeCutsAnUnsavedTail(): void
    {
        $fetch = PartFetch::start(self::REMOTE, $this->local(), self::SIZE, hash('sha256', $this->bytes));
        $fetch->step($this->storage, 0);
        $saved = $fetch->state();
        file_put_contents($this->local(), 'junk from a lost step', FILE_APPEND);

        $this->fetchAll(PartFetch::fromState($saved));

        $this->assertSame($this->bytes, file_get_contents($this->local()));
    }

    public function testWrongHashIsDamaged(): void
    {
        $this->expectException(DamagedPart::class);
        $this->expectExceptionMessage('The backup part wp-content-001.zip is damaged: the file does not match its checksum.');
        $this->fetchAll(PartFetch::start(self::REMOTE, $this->local(), self::SIZE, str_repeat('0', 64)));
    }

    public function testShortRangeIsAStorageError(): void
    {
        $this->storage->items[self::REMOTE] = substr($this->bytes, 0, PartFetch::CHUNK + 1);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The backup file changed on the drive during the download.');
        $this->fetchAll(PartFetch::start(self::REMOTE, $this->local(), self::SIZE, hash('sha256', $this->bytes)));
    }

    public function testStateRoundTrips(): void
    {
        $fetch = PartFetch::start(self::REMOTE, $this->local(), self::SIZE, hash('sha256', $this->bytes));
        $fetch->step($this->storage, 0);

        $this->assertSame($fetch->state(), PartFetch::fromState($fetch->state())->state());
        $this->assertSame(PartFetch::CHUNK, $fetch->bytesDone());
    }

    private function local(): string
    {
        return $this->dir . '/wp-content-001.zip';
    }

    private function fetchAll(PartFetch $fetch): int
    {
        for ($steps = 1; $steps < 100; ++$steps) {
            if ($fetch->step($this->storage, 0)) {
                return $steps;
            }

            $fetch = PartFetch::fromState($fetch->state());
        }

        $this->fail('The part was not fetched.');
    }
}
