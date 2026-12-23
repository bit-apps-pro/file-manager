<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Encryption\PartFormat;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Backup\Restore\DamagedPart;
use BitApps\FM\Backup\Restore\PartFetch;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Tests\Backup\BackupTempDir;
use BitApps\FM\Tests\Backup\Encryption\PartCipherFixture;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Drive/InMemoryStorage.php';
require_once __DIR__ . '/../BackupTempDir.php';
require_once __DIR__ . '/../Encryption/PartCipherFixture.php';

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
    use PartCipherFixture;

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

    public function testEncryptedPartIsStoredAsPlainZip(): void
    {
        [$plain, $encrypted] = $this->encryptedPart(10 * PartFormat::CHUNK + 5);

        $steps = $this->fetchAll($this->encryptedFetch($encrypted), $this->partKey());

        $this->assertGreaterThan(1, $steps);
        $this->assertSame($plain, file_get_contents($this->local()));
        $this->assertSame([basename($this->local())], array_values(array_diff(scandir($this->dir), ['.', '..', 'source.zip', 'source.zip.enc'])));
    }

    public function testEncryptedRangesStayOnChunkBorders(): void
    {
        [, $encrypted] = $this->encryptedPart(24 * PartFormat::CHUNK);

        $this->fetchAll($this->encryptedFetch($encrypted), $this->partKey());

        $this->assertSame(3, $this->storage->callCount('downloadRange'));
    }

    public function testCrashAfterAppendBeforeSaveRepeatsTheRange(): void
    {
        [$plain, $encrypted] = $this->encryptedPart(20 * PartFormat::CHUNK);
        $fetch               = $this->encryptedFetch($encrypted);
        $fetch->step($this->storage, 0, $this->partKey());
        $saved = $fetch->state();
        PartFetch::fromState($saved)->step($this->storage, 0, $this->partKey());

        $this->fetchAll(PartFetch::fromState($saved), $this->partKey());

        $this->assertSame($plain, file_get_contents($this->local()));
    }

    public function testEncryptedPartCutOnAChunkBorderIsDamaged(): void
    {
        [, $encrypted]                      = $this->encryptedPart(3 * PartFormat::CHUNK);
        $cut                                = substr($encrypted, 0, PartFormat::HEAD_BYTES + 2 * PartFormat::SEALED_CHUNK);
        $this->storage->items[self::REMOTE] = $cut;

        $this->expectException(DamagedPart::class);
        $this->expectExceptionMessage('The backup part wp-content-001.zip is damaged: the file ends too early.');

        $this->fetchAll(PartFetch::start(self::REMOTE, $this->local(), \strlen($cut), hash('sha256', $cut), true), $this->partKey());
    }

    public function testFlippedByteInAnEncryptedPartIsDamaged(): void
    {
        [, $encrypted]                          = $this->encryptedPart(3 * PartFormat::CHUNK);
        $encrypted[PartFormat::HEAD_BYTES + 10] = \chr(\ord($encrypted[PartFormat::HEAD_BYTES + 10]) ^ 1);
        $this->storage->items[self::REMOTE]     = $encrypted;

        $this->expectException(DamagedPart::class);
        $this->expectExceptionMessage('a piece does not decrypt');

        $this->fetchAll(PartFetch::start(self::REMOTE, $this->local(), \strlen($encrypted), hash('sha256', $encrypted), true), $this->partKey());
    }

    /**
     * Puts an encrypted part of the given plain size on the test drive and returns its plain and encrypted bytes.
     *
     * @return array{0: string, 1: string}
     */
    private function encryptedPart(int $plainSize): array
    {
        $this->makeCipherKeys();
        $plainFile                          = $this->plainFile($this->dir . '/source.zip', $plainSize);
        $encrypted                          = (string) file_get_contents($this->encryptFile($plainFile, $this->dir . '/source.zip.enc'));
        $this->storage->items[self::REMOTE] = $encrypted;

        return [(string) file_get_contents($plainFile), $encrypted];
    }

    /**
     * Starts the download of the encrypted test part as stored on the drive.
     */
    private function encryptedFetch(string $encrypted): PartFetch
    {
        return PartFetch::start(self::REMOTE, $this->local(), \strlen($encrypted), hash('sha256', $encrypted), true);
    }

    /**
     * Returns the test key with its box.
     */
    private function partKey(): PartKey
    {
        return new PartKey($this->key, $this->box);
    }

    private function local(): string
    {
        return $this->dir . '/wp-content-001.zip';
    }

    private function fetchAll(PartFetch $fetch, ?PartKey $key = null): int
    {
        for ($steps = 1; $steps < 100; ++$steps) {
            if ($fetch->step($this->storage, 0, $key)) {
                return $steps;
            }

            $fetch = PartFetch::fromState($fetch->state());
        }

        $this->fail('The part was not fetched.');
    }
}
