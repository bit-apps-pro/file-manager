<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Upload\ResumableUpload;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../Drive/InMemoryStorage.php';

/**
 * Resumable upload of one local file: parts across steps, SHA-256 of the sent bytes, size check and abort.
 *
 * @internal
 *
 * @coversNothing
 */
class ResumableUploadTest extends TestCase
{
    private InMemoryStorage $storage;

    private string $file;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->storage                 = new InMemoryStorage();
        $this->storage->uploadPartSize = 4;
        $this->file                    = (string) tempnam(sys_get_temp_dir(), 'bfm-ru');
        file_put_contents($this->file, 'AAAABBBBCC');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testUploadsAllPartsAndReturnsSha256(): void
    {
        $progress = ResumableUpload::start($this->storage, $this->file, 'b/part.zip')->step(self::later());

        $this->assertTrue($progress->isFinished());
        $this->assertSame(10, $progress->sent());
        $this->assertSame(hash_file('sha256', $this->file), $progress->sha256());
        $this->assertSame(['AAAA', 'BBBB', 'CC'], $this->storage->partsSent);
        $this->assertSame(1, $this->storage->callCount('finishUpload'));
        $this->assertSame('AAAABBBBCC', $this->storage->items['b/part.zip']);
        $this->assertSame([10], $this->storage->startedSizes);
    }

    public function testResumesFromSavedStateWithoutResending(): void
    {
        $first = ResumableUpload::start($this->storage, $this->file, 'b/part.zip');
        $this->assertFalse($first->step(0)->isFinished());

        $second   = ResumableUpload::fromState($this->storage, $first->state());
        $this->assertFalse($second->step(0)->isFinished());
        $progress = ResumableUpload::fromState($this->storage, $second->state())->step(self::later());

        $this->assertSame(['AAAA', 'BBBB', 'CC'], $this->storage->partsSent);
        $this->assertSame(hash_file('sha256', $this->file), $progress->sha256());
    }

    public function testStateLostAfterTheLastPartIsRecoveredWithoutResending(): void
    {
        $upload = ResumableUpload::start($this->storage, $this->file, 'b/part.zip');
        $upload->step(0);
        $upload->step(0);
        $savedBeforeLastPart = $upload->state();
        $upload->step(self::later());

        $progress = ResumableUpload::fromState($this->storage, $savedBeforeLastPart)->step(self::later());

        $this->assertTrue($progress->isFinished());
        $this->assertSame(hash_file('sha256', $this->file), $progress->sha256());
        $this->assertSame(['AAAA', 'BBBB', 'CC'], $this->storage->partsSent);
        $this->assertSame(1, $this->storage->callCount('finishUpload'));
    }

    public function testResumeBeforeTheLastPartDoesNotAskTheDrive(): void
    {
        $upload = ResumableUpload::start($this->storage, $this->file, 'b/part.zip');
        $upload->step(0);

        ResumableUpload::fromState($this->storage, $upload->state());

        $this->assertSame(0, $this->storage->callCount('stat'));
    }

    public function testChangedLocalFileIsRefused(): void
    {
        $upload = ResumableUpload::start($this->storage, $this->file, 'b/part.zip');
        $upload->step(0);
        file_put_contents($this->file, 'AAAABBBBCCDD');

        $this->expectException(RuntimeException::class);
        ResumableUpload::fromState($this->storage, $upload->state());
    }

    public function testWrongRemoteSizeFails(): void
    {
        $this->storage->statSizeShift = -1;

        $this->expectException(StorageException::class);
        ResumableUpload::start($this->storage, $this->file, 'b/part.zip')->step(self::later());
    }

    public function testAbortCallsStorageAbort(): void
    {
        $upload = ResumableUpload::start($this->storage, $this->file, 'b/part.zip');
        $upload->step(0);
        $upload->abort();

        $this->assertSame(1, $this->storage->callCount('abortUpload'));
        $this->assertArrayNotHasKey('b/part.zip', $this->storage->items);
    }

    private static function later(): int
    {
        return hrtime(true) + 60 * 1000000000;
    }
}
