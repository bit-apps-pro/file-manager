<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud;

use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Drive\Storage\UploadSession;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeCloudStorage.php';

/**
 * The shared base of REST cloud storages: paths, ranges, uploads, trash and locked files.
 *
 * @internal
 *
 * @coversNothing
 */
final class CloudStorageTest extends TestCase
{
    private FakeCloudStorage $storage;

    private string $docs;

    private string $tmp;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->storage = new FakeCloudStorage();
        $this->docs    = $this->storage->add('root', 'docs', null);
        $this->storage->add($this->docs, 'b.txt', '0123456789');
        $this->storage->add('root', 'a.txt', 'hello');
        $this->tmp = (string) tempnam(sys_get_temp_dir(), 'bfm-cloud-');
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
    }

    public function testListShowsChildrenWithPaths(): void
    {
        $items = $this->storage->list('docs');

        $this->assertSame(['docs/b.txt'], array_map(static fn (StorageItem $item): string => $item->path(), $items));
        $this->assertSame(10, $items[0]->size());
    }

    public function testStatOfRootIsAFolder(): void
    {
        $this->assertTrue($this->storage->stat('')->isFolder());
        $this->assertNull($this->storage->stat('docs/none.txt'));
    }

    public function testMissingFileFailsWithNotFound(): void
    {
        try {
            $this->storage->download('docs/none.txt', $this->tmp);
            $this->fail('A missing file was downloaded.');
        } catch (StorageException $e) {
            $this->assertSame(404, $e->status());
        }
    }

    public function testRangeAnswered206IsKept(): void
    {
        $this->storage->downloadRange('docs/b.txt', 2, 3, $this->tmp);

        $this->assertSame('234', file_get_contents($this->tmp));
    }

    public function testRangeAnswered200IsCut(): void
    {
        $this->storage->rangeMode = FakeCloudStorage::WHOLE;

        $this->storage->downloadRange('docs/b.txt', 2, 3, $this->tmp);

        $this->assertSame('234', file_get_contents($this->tmp));
    }

    public function testRangeAnswered200NearTheEndKeepsTheRest(): void
    {
        $this->storage->rangeMode = FakeCloudStorage::WHOLE;

        $this->storage->downloadRange('docs/b.txt', 8, 5, $this->tmp);

        $this->assertSame('89', file_get_contents($this->tmp));
    }

    public function testWrongContentRangeFails(): void
    {
        $this->storage->rangeMode = FakeCloudStorage::WRONG_RANGE;

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The cloud service did not send the asked part of the file.');

        $this->storage->downloadRange('docs/b.txt', 2, 3, $this->tmp);
    }

    public function testFailedRangeFails(): void
    {
        $this->storage->rangeMode = FakeCloudStorage::FAILED;

        $this->expectException(StorageException::class);

        $this->storage->downloadRange('docs/b.txt', 2, 3, $this->tmp);
    }

    public function testWriteSmallUsesSimpleUpload(): void
    {
        file_put_contents($this->tmp, 'tiny');

        $item = $this->storage->write('docs/new.txt', $this->tmp);

        $this->assertSame('docs/new.txt', $item->path());
        $this->assertSame('tiny', $this->storage->contentOf($this->docs, 'new.txt'));
        $this->assertContains('simpleUpload:new.txt:-', $this->storage->calls);
    }

    public function testWriteUsesSessionForBigFiles(): void
    {
        file_put_contents($this->tmp, 'abcdefghij');

        $item = $this->storage->write('docs/big.bin', $this->tmp);

        $this->assertSame(10, $item->size());
        $this->assertSame('abcdefghij', $this->storage->contentOf($this->docs, 'big.bin'));
        $this->assertSame(['openSession:big.bin:10', 'sendChunk:0:10', 'sendChunk:4:10', 'sendChunk:8:10'], array_values(array_filter(
            $this->storage->calls,
            static fn (string $call): bool => strpos($call, 'list:') !== 0
        )));
    }

    public function testWriteReplacesTheExistingFile(): void
    {
        file_put_contents($this->tmp, 'new!');

        $this->storage->write('a.txt', $this->tmp);

        $this->assertSame(1, $this->storage->countOf('root', 'a.txt'));
        $this->assertSame('new!', $this->storage->contentOf('root', 'a.txt'));
        $this->assertContains('simpleUpload:a.txt:id3', $this->storage->calls);
    }

    public function testWriteCreatesMissingParentFolders(): void
    {
        file_put_contents($this->tmp, 'tiny');

        $item = $this->storage->write('backups/site/manifest.json', $this->tmp);

        $this->assertSame('backups/site/manifest.json', $item->path());
        $this->assertSame(['createFolder:backups', 'createFolder:site'], array_values(preg_grep('/^createFolder/', $this->storage->calls)));
        $this->assertTrue($this->storage->stat('backups/site')->isFolder());
        $this->storage->download('backups/site/manifest.json', $this->tmp);
        $this->assertSame('tiny', file_get_contents($this->tmp));
    }

    public function testStartUploadCreatesMissingParentFolders(): void
    {
        $session = $this->storage->startUpload('docs/run/part.zip', 4);
        $item    = $this->storage->finishUpload($this->storage->uploadPart($session, 'abcd'));

        $this->assertSame('docs/run/part.zip', $item->path());
        $this->assertSame(['createFolder:run'], array_values(preg_grep('/^createFolder/', $this->storage->calls)));
    }

    public function testMakeFolderCreatesMissingParents(): void
    {
        $this->assertTrue($this->storage->makeFolder('x/y/z')->isFolder());

        $this->assertSame(['createFolder:x', 'createFolder:y', 'createFolder:z'], array_values(preg_grep('/^createFolder/', $this->storage->calls)));
    }

    public function testWriteUnderAFileFails(): void
    {
        file_put_contents($this->tmp, 'x');

        $this->expectException(StorageException::class);

        $this->storage->write('a.txt/inner.txt', $this->tmp);
    }

    public function testMoveIntoAMissingFolderFailsAndCreatesNothing(): void
    {
        try {
            $this->storage->move('a.txt', 'nope/c.txt');
            $this->fail('The move should fail.');
        } catch (StorageException $e) {
            $this->assertSame([], preg_grep('/^createFolder/', $this->storage->calls));
        }
    }

    public function testWriteOverAFolderFails(): void
    {
        file_put_contents($this->tmp, 'x');

        $this->expectException(StorageException::class);

        $this->storage->write('docs', $this->tmp);
    }

    public function testStartUploadGetsTheFileSize(): void
    {
        $session = $this->storage->startUpload('docs/part.zip', 6);
        $session = $this->storage->uploadPart($session, 'abcd');
        $session = $this->storage->uploadPart($session, 'ef');
        $item    = $this->storage->finishUpload($session);

        $this->assertSame(6, $session->total());
        $this->assertSame(4, $session->partSize());
        $this->assertSame('docs/part.zip', $item->path());
        $this->assertSame(6, $item->size());
        $this->assertContains('sendChunk:4:6', $this->storage->calls);
    }

    public function testStartUploadWithoutSizeFails(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->storage->startUpload('docs/part.zip');
    }

    public function testSessionIdIsSealedWhenABoxIsGiven(): void
    {
        $storage = new FakeCloudStorage(new SecretBox('salt'));
        $storage->add('root', 'docs', null);

        $session = $storage->startUpload('docs/part.zip', 4);
        $storage->finishUpload($storage->uploadPart($session, 'abcd'));
        $storage->abortUpload($session);

        $this->assertStringNotContainsString('session-0', $session->uploadId());
        $this->assertContains('sendChunk:0:4', $storage->calls);
        $this->assertContains('closeSession:session-0', $storage->calls);
    }

    public function testAbortClosesTheSession(): void
    {
        $session = $this->storage->startUpload('docs/part.zip', 6);

        $this->storage->abortUpload($session);

        $this->assertContains('closeSession:' . $session->uploadId(), $this->storage->calls);
    }

    public function testOldUploadSessionStateStillLoads(): void
    {
        $session = UploadSession::fromArray(['path' => 'p', 'uploadId' => 'u', 'partSize' => 5, 'parts' => [1 => 'e'], 'sent' => 5]);

        $this->assertSame(0, $session->total());
        $this->assertSame(9, UploadSession::fromArray((new UploadSession('p', 'u', 5, [], 0, 9))->toArray())->total());
    }

    public function testTrashUsesTrashItem(): void
    {
        $this->storage->trash('docs');

        $this->assertContains('trash:' . $this->docs, $this->storage->calls);
        $this->assertNull($this->storage->stat('docs'));
    }

    public function testDeleteUsesDeleteItem(): void
    {
        $this->storage->delete('a.txt');

        $this->assertContains('delete:id3', $this->storage->calls);
        $this->assertNull($this->storage->stat('a.txt'));
    }

    public function testMakeFolderReturnsTheExistingFolder(): void
    {
        $this->assertTrue($this->storage->makeFolder('docs')->isFolder());
        $this->assertTrue($this->storage->makeFolder('docs/new')->isFolder());

        $this->assertSame(['createFolder:new'], array_values(preg_grep('/^createFolder/', $this->storage->calls)));
    }

    public function testMoveRenamesIntoAnotherFolder(): void
    {
        $item = $this->storage->move('a.txt', 'docs/c.txt');

        $this->assertSame('docs/c.txt', $item->path());
        $this->assertSame('hello', $this->storage->contentOf($this->docs, 'c.txt'));
        $this->assertNull($this->storage->stat('a.txt'));
    }

    public function testCopyKeepsTheSource(): void
    {
        $this->storage->copy('a.txt', 'docs/a.txt');

        $this->assertNotNull($this->storage->stat('a.txt'));
        $this->assertSame('hello', $this->storage->contentOf($this->docs, 'a.txt'));
    }

    public function testLockedItemIsListedLocked(): void
    {
        $this->storage->add('root', 'Plan (Google Doc)', '', true);

        $this->assertTrue($this->storage->stat('Plan (Google Doc)')->locked());
        $this->assertFalse($this->storage->stat('a.txt')->locked());
    }

    public function testRootsListsChoicesThenChildFolders(): void
    {
        $this->assertSame([['id' => 'root', 'name' => 'My files']], $this->storage->roots(null));
        $this->assertSame([['id' => $this->docs, 'name' => 'docs']], $this->storage->roots('root'));
    }

    public function testTestListsTheRoot(): void
    {
        $this->storage->test();

        $this->assertSame(['list:root'], $this->storage->calls);
    }
}
