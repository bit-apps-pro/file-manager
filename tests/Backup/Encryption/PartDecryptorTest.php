<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Encryption;

use BitApps\FM\Backup\Encryption\PartDecryptError;
use BitApps\FM\Backup\Encryption\PartDecryptor;
use BitApps\FM\Backup\Encryption\PartFormat;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';
require_once __DIR__ . '/PartCipherFixture.php';

/**
 * A changed, cut, padded or reordered encrypted part never decrypts into a plain file without an error.
 *
 * @internal
 *
 * @coversNothing
 */
final class PartDecryptorTest extends TestCase
{
    use BackupTempDir;
    use PartCipherFixture;

    private const MIB = 1048576;

    private string $encrypted;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->makeCipherKeys();
        $this->encrypted = $this->encryptFile($this->plainFile($this->dir . '/part.zip', 3 * self::MIB), $this->dir . '/part.zip.enc');
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testFlippedByteFails(): void
    {
        $this->changeBytes(static function (string $bytes): string {
            $bytes[2 * PartFormat::SEALED_CHUNK] = \chr(\ord($bytes[2 * PartFormat::SEALED_CHUNK]) ^ 1);

            return $bytes;
        });

        $this->assertDecryptFails('a piece does not decrypt');
    }

    public function testCutOnAChunkBorderFails(): void
    {
        $this->changeBytes(static fn (string $bytes): string => substr($bytes, 0, PartFormat::HEAD_BYTES + 2 * PartFormat::SEALED_CHUNK));

        $this->assertDecryptFails('the file ends too early');
    }

    public function testCutInsideAChunkFails(): void
    {
        $this->changeBytes(static fn (string $bytes): string => substr($bytes, 0, -100));

        $this->assertDecryptFails('a piece does not decrypt');
    }

    public function testExtraBytesAfterTheEndFail(): void
    {
        $this->changeBytes(static fn (string $bytes): string => $bytes . 'extra');

        $this->assertDecryptFails('there is data after the end');
    }

    public function testSwappedChunksFail(): void
    {
        $this->changeBytes(static function (string $bytes): string {
            $first  = substr($bytes, PartFormat::HEAD_BYTES, PartFormat::SEALED_CHUNK);
            $second = substr($bytes, PartFormat::HEAD_BYTES + PartFormat::SEALED_CHUNK, PartFormat::SEALED_CHUNK);

            return substr($bytes, 0, PartFormat::HEAD_BYTES) . $second . $first . substr($bytes, PartFormat::HEAD_BYTES + 2 * PartFormat::SEALED_CHUNK);
        });

        $this->assertDecryptFails('a piece does not decrypt');
    }

    public function testWrongMagicFails(): void
    {
        $this->changeBytes(static fn (string $bytes): string => 'PK' . substr($bytes, 2));

        $this->assertDecryptFails('the file does not start like an encrypted backup part');
    }

    public function testWrongKeyFails(): void
    {
        $this->expectException(PartDecryptError::class);
        $this->expectExceptionMessage('a piece does not decrypt');

        $this->decryptFile($this->encrypted, $this->dir . '/out.zip', random_bytes(32));
    }

    public function testRangesStartWithTheHeadThenWholeChunks(): void
    {
        $decryptor = PartDecryptor::start($this->key, $this->box);
        $size      = PartFormat::HEAD_BYTES + 20 * PartFormat::SEALED_CHUNK;

        $this->assertSame(PartFormat::HEAD_BYTES + 8 * PartFormat::SEALED_CHUNK, $decryptor->nextRangeLength(0, $size));
        $this->assertSame(8 * PartFormat::SEALED_CHUNK, $decryptor->nextRangeLength(PartFormat::HEAD_BYTES + 8 * PartFormat::SEALED_CHUNK, $size));
        $this->assertSame(4 * PartFormat::SEALED_CHUNK, $decryptor->nextRangeLength(PartFormat::HEAD_BYTES + 16 * PartFormat::SEALED_CHUNK, $size));
    }

    /**
     * Rewrites the encrypted test file through the given change.
     */
    private function changeBytes(callable $change): void
    {
        file_put_contents($this->encrypted, $change((string) file_get_contents($this->encrypted)));
    }

    /**
     * Asserts that decrypting the test file fails with the reason.
     */
    private function assertDecryptFails(string $reason): void
    {
        $this->expectException(PartDecryptError::class);
        $this->expectExceptionMessage($reason);

        $this->decryptFile($this->encrypted, $this->dir . '/out.zip');
    }
}
