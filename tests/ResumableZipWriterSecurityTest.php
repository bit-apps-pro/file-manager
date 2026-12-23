<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\ResumableZipWriter;
use BitApps\FM\Providers\FileManager\Zip\SignedJsonFile;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;

require_once __DIR__ . '/ZipWriterTestCase.php';

/**
 * Security checks of the resumable zip writer: list format (S1), signed state (S2), source checks (S3) and write checks (S8).
 *
 * @internal
 *
 * @coversNothing
 */
class ResumableZipWriterSecurityTest extends ZipWriterTestCase
{
    // Mirrors the writer's private key derivation, so a test can forge a correctly signed state.
    private const KEY_CONTEXT = 'bit-file-manager/zip-job-state/v1';

    public function testNewlineInFileNameCannotAddSecondEntry(): void
    {
        $this->makeFile('secret.txt', 'must not be zipped');
        $this->makeFile("photos/a\nsecret.txt", 'photo');
        $this->startJob([$this->fileEntry("photos/a\nsecret.txt")]);

        $this->assertSame(1, substr_count(file_get_contents($this->jobDir . '/entries.jsonl'), "\n"));
        $this->runJob();
        $this->assertZipHolds(['photos/a_secret.txt' => 'photo']);
    }

    public function testNewlineAttackNameIsRefused(): void
    {
        $this->makeFile('a.txt', 'a');

        $this->expectException(ZipWriterException::class);
        $this->startJob([$this->fileEntry('a.txt', "photos/a\n../../../../wp-config.php")]);
    }

    public function testTamperedStateIsRefused(): void
    {
        $this->startJobWithOneFile();
        $stateFile = $this->jobDir . '/state.json';
        file_put_contents($stateFile, str_replace('"bytesTotal":5', '"bytesTotal":6', file_get_contents($stateFile)));

        $this->expectExceptionMessage('missing or wrong signature');
        ResumableZipWriter::open($this->jobDir, self::SECRET);
    }

    public function testUnsignedStateIsRefused(): void
    {
        $this->startJobWithOneFile();
        $stateFile = $this->jobDir . '/state.json';
        file_put_contents($stateFile, explode("\n", file_get_contents($stateFile), 2)[1]);

        $this->expectExceptionMessage('missing or wrong signature');
        ResumableZipWriter::open($this->jobDir, self::SECRET);
    }

    public function testWrongSecretIsRefused(): void
    {
        $this->startJobWithOneFile();

        $this->expectExceptionMessage('missing or wrong signature');
        ResumableZipWriter::open($this->jobDir, 'another-secret');
    }

    public function testChangedEntryListIsRefused(): void
    {
        $this->startJobWithOneFile();
        $extra = new ZipSourceEntry('wp-config.php', $this->root . '/a.txt', 5, 0, false);
        file_put_contents($this->jobDir . '/entries.jsonl', $extra->toJsonLine(), FILE_APPEND);

        $this->expectExceptionMessage('entry list was changed');
        ResumableZipWriter::open($this->jobDir, self::SECRET);
    }

    public function testStateCopiedToAnotherJobFolderIsRefused(): void
    {
        $this->startJobWithOneFile();
        rename($this->jobDir, $this->jobDir . '-copy');

        $this->expectExceptionMessage('does not belong to this job folder');
        ResumableZipWriter::open($this->jobDir . '-copy', self::SECRET);
    }

    public function testSignedStateCannotCreateOtherClasses(): void
    {
        $this->makeFile('big.bin', random_bytes(3000000));
        $this->startJob([$this->fileEntry('big.bin')])->step(0.0);
        $state                   = $this->stateFile()->read();
        $state['current']['crc'] = base64_encode(serialize(new ZipStateGadget()));
        $this->stateFile()->write($state);
        ZipStateGadget::$woken = false;

        try {
            ResumableZipWriter::open($this->jobDir, self::SECRET)->step(10.0);
            $this->fail('A forged CRC state was accepted.');
        } catch (ZipWriterException $e) {
            $this->assertStringContainsString('CRC state', $e->getMessage());
        }

        $this->assertFalse(ZipStateGadget::$woken);
    }

    public function testFileSwappedForSymlinkAfterStartFailsJob(): void
    {
        $outside = $this->tempDir . '/outside.txt';
        file_put_contents($outside, 'secret');
        $this->startJobWithOneFile();
        unlink($this->root . '/a.txt');
        symlink($outside, $this->root . '/a.txt');

        $this->expectExceptionMessage('symbolic link');
        $this->runJob();
    }

    public function testFolderSwappedForSymlinkInsideRootFailsJob(): void
    {
        $this->makeFile('public/a.txt', 'public');
        $this->makeFile('private/a.txt', 'private');
        $this->startJob([$this->fileEntry('public/a.txt')]);
        // Warms PHP's realpath cache, as an earlier file read in the same step would.
        realpath($this->root . '/public/a.txt');
        $this->swapFolderForSymlinkInAnotherProcess('public', 'private');

        $this->expectExceptionMessage('passes a symbolic link');
        $this->runJob();
    }

    public function testRootReplacedAfterStartIsRefused(): void
    {
        mkdir($this->tempDir . '/outside');
        file_put_contents($this->tempDir . '/outside/a.txt', 'secret');
        $this->startJobWithOneFile();
        rename($this->root, $this->root . '-old');
        symlink($this->tempDir . '/outside', $this->root);

        $this->expectExceptionMessage('root was replaced');
        ResumableZipWriter::open($this->jobDir, self::SECRET);
    }

    public function testPathOutsideRootFailsJob(): void
    {
        file_put_contents($this->tempDir . '/outside.txt', 'secret');
        $this->startJob([new ZipSourceEntry('outside.txt', $this->tempDir . '/outside.txt', 6, 0, false)]);

        $this->expectExceptionMessage('outside the root');
        $this->runJob();
    }

    public function testDotDotPathLeavingRootFailsJob(): void
    {
        file_put_contents($this->tempDir . '/outside.txt', 'secret');
        $this->startJob([new ZipSourceEntry('outside.txt', $this->root . '/../outside.txt', 6, 0, false)]);

        $this->expectExceptionMessage('leaves the root');
        $this->runJob();
    }

    public function testFolderListedAsFileFailsJob(): void
    {
        mkdir($this->root . '/dir');
        $this->startJob([new ZipSourceEntry('dir', $this->root . '/dir', 0, 0, false)]);

        $this->expectExceptionMessage('not a regular file');
        $this->runJob();
    }

    public function testShortWriteThrows(): void
    {
        stream_wrapper_register(ShortWriteStream::PROTOCOL, ShortWriteStream::class);

        try {
            $handle = fopen(ShortWriteStream::PROTOCOL . '://disk', 'wb');
            $this->expectExceptionMessage('the disk may be full');
            FileOps::write($handle, 'more than the disk can take');
        } finally {
            stream_wrapper_unregister(ShortWriteStream::PROTOCOL);
        }
    }

    public function testEmptySecretIsRefused(): void
    {
        $this->expectExceptionMessage('secret key is required');
        ResumableZipWriter::start($this->jobDir, $this->root, '', []);
    }

    /** Starts a job holding one 5-byte file, a.txt. */
    private function startJobWithOneFile(): void
    {
        $this->makeFile('a.txt', 'hello');
        $this->startJob([$this->fileEntry('a.txt')]);
    }

    /** Replaces a folder with a symlink from outside PHP, which (unlike PHP's rename) does not clear PHP's realpath cache. */
    private function swapFolderForSymlinkInAnotherProcess(string $folder, string $target): void
    {
        $path = escapeshellarg($this->root . '/' . $folder);
        exec('mv ' . $path . ' ' . $path . '-old && ln -s ' . escapeshellarg($this->root . '/' . $target) . ' ' . $path, $output, $code);
        $this->assertSame(0, $code);
    }

    /** Opens the job state with the same key the writer derives. */
    private function stateFile(): SignedJsonFile
    {
        return new SignedJsonFile($this->jobDir . '/state.json', hash_hmac('sha256', self::KEY_CONTEXT, self::SECRET, true));
    }
}

/**
 * A class an attacker would like unserialize() to create; records any wake-up.
 *
 * @internal
 */
final class ZipStateGadget
{
    public static bool $woken = false;

    /** Records that the object was created by unserialize(). */
    public function __wakeup(): void
    {
        self::$woken = true;
    }
}

/**
 * A stream with room for only 4 bytes, like a nearly full disk.
 *
 * @internal
 */
final class ShortWriteStream
{
    public const PROTOCOL = 'bfm-short-write';

    private const CAPACITY = 4;

    /** @var resource|null */
    public $context;

    private int $free = self::CAPACITY;

    /** Opens the fake stream. */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /** Accepts data until the room is used up. */
    public function stream_write(string $data): int
    {
        $written = min(\strlen($data), $this->free);
        $this->free -= $written;

        return $written;
    }
}
