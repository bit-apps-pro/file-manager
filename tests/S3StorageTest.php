<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\S3\S3Client;
use BitApps\FM\Drive\S3\S3Config;
use BitApps\FM\Drive\S3\S3Storage;
use BitApps\FM\Drive\S3\SigV4Signer;
use BitApps\FM\Drive\Storage\UploadSession;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Drive/FakeHttpTransport.php';

/**
 * S3 storage: folders as key prefixes, paged listings, single and multipart writes, size limits and path safety.
 *
 * @internal
 *
 * @coversNothing
 */
class S3StorageTest extends TestCase
{
    private const PART = 4;

    private FakeHttpTransport $http;

    /**
     * @var string[]
     */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->tempFiles, 'is_file'));
    }

    public function testListShowsFoldersAndHidesMarker(): void
    {
        $this->http->queue(self::listing(['site/docs/' => 0, 'site/docs/a.txt' => 5], ['site/docs/img/']));

        $items = $this->storage('site/')->list('docs');

        $this->assertSame([['docs/a.txt', false, 5], ['docs/img', true, 0]], self::summary($items));
        $this->assertStringContainsString('prefix=site%2Fdocs%2F', $this->http->sent()[0]->url());
    }

    public function testListFollowsContinuationTokens(): void
    {
        $this->http->queue(self::listing(['a.txt' => 1], [], 'next-1'));
        $this->http->queue(self::listing(['b.txt' => 2]));

        $items = $this->storage()->list('');

        $this->assertSame([['a.txt', false, 1], ['b.txt', false, 2]], self::summary($items));
        $this->assertStringContainsString('continuation-token=next-1', $this->http->sent()[1]->url());
    }

    public function testStatOfRootIsAFolderWithoutRequests(): void
    {
        $item = $this->storage()->stat('');

        $this->assertTrue($item->isFolder());
        $this->assertSame([], $this->http->sent());
    }

    public function testStatOfFolderWithoutMarker(): void
    {
        $this->http->queue(new HttpResponse(404, [], ''));
        $this->http->queue(self::listing(['docs/a.txt' => 1]));

        $item = $this->storage()->stat('docs');

        $this->assertTrue($item->isFolder());
        $this->assertSame('docs', $item->name());
        $this->assertStringContainsString('max-keys=1', $this->http->sent()[1]->url());
    }

    public function testStatOfMissingPathIsNull(): void
    {
        $this->http->queue(new HttpResponse(404, [], ''));
        $this->http->queue(self::listing([]));

        $this->assertNull($this->storage()->stat('nothing'));
    }

    public function testDownloadRangeSendsRangeHeader(): void
    {
        $this->http->queue(new HttpResponse(206, [], 'cde'));
        $file = $this->tempFile('');

        $this->storage('site/')->downloadRange('b/part.zip', 2, 3, $file);

        $this->assertSame('bytes=2-4', $this->http->sent()[0]->headers()['range']);
        $this->assertStringEndsWith('/site/b/part.zip', $this->http->sent()[0]->url());
        $this->assertSame('cde', file_get_contents($file));
    }

    public function testDownloadRangeRefusesAnEmptyRange(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->storage()->downloadRange('b/part.zip', 0, 0, $this->tempFile(''));
    }

    public function testSmallFileWrittenInOneCall(): void
    {
        $this->http->queue(new HttpResponse(200, [], ''));

        $item = $this->storage()->write('a.txt', $this->tempFile('abc'));

        $this->assertCount(1, $this->http->sent());
        $this->assertSame('PUT', $this->http->sent()[0]->method());
        $this->assertSame('abc', $this->http->sent()[0]->body());
        $this->assertSame(3, $item->size());
    }

    public function testBigFileWrittenInParts(): void
    {
        $this->http->queue(self::uploadStarted());
        $this->http->queue(new HttpResponse(200, ['ETag' => '"p1"'], ''));
        $this->http->queue(new HttpResponse(200, ['ETag' => '"p2"'], ''));
        $this->http->queue(new HttpResponse(200, ['ETag' => '"p3"'], ''));
        $this->http->queue(new HttpResponse(200, [], '<CompleteMultipartUploadResult/>'));

        $item = $this->storage()->write('big.bin', $this->tempFile('AAAABBBBCC'));
        $sent = $this->http->sent();

        $this->assertSame(['AAAA', 'BBBB', 'CC'], [$sent[1]->body(), $sent[2]->body(), $sent[3]->body()]);
        $this->assertStringContainsString('<PartNumber>3</PartNumber><ETag>"p3"</ETag>', $sent[4]->body());
        $this->assertSame(10, $item->size());
    }

    public function testFailedPartAbortsTheUpload(): void
    {
        $this->http->queue(self::uploadStarted());
        $this->http->queue(new HttpResponse(200, ['ETag' => '"p1"'], ''));
        $this->http->queue(new HttpResponse(500, [], '<Error><Code>InternalError</Code></Error>'));
        $this->http->queue(new HttpResponse(204, [], ''));

        try {
            $this->storage()->write('big.bin', $this->tempFile('AAAABBBBCC'));
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $abort = $this->http->sent()[3];
            $this->assertSame('DELETE', $abort->method());
            $this->assertStringContainsString('uploadId=up-1', $abort->url());
        }
    }

    public function testFailedAbortKeepsTheFirstError(): void
    {
        $this->http->queue(self::uploadStarted());
        $this->http->queue(new HttpResponse(200, ['ETag' => '"p1"'], ''));
        $this->http->queue(new HttpResponse(500, [], '<Error><Code>InternalError</Code></Error>'));
        $this->http->queue(new HttpResponse(500, [], '<Error><Code>NoSuchUpload</Code></Error>'));

        try {
            $this->storage()->write('big.bin', $this->tempFile('AAAABBBBCC'));
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $this->assertStringContainsString('InternalError', $e->getMessage());
            $this->assertCount(4, $this->http->sent());
        }
    }

    public function testTemporaryLinkOnlyForHttps(): void
    {
        $link = $this->storage('backups/')->temporaryLink('site/a b.zip', 900);

        $this->assertStringStartsWith('https://bucket1.s3.example.com/backups/site/a%20b.zip?', (string) $link);
        $this->assertStringContainsString('X-Amz-Expires=900', (string) $link);
        $this->assertStringContainsString('response-content-disposition=attachment%3B%20filename%2A%3DUTF-8%27%27a%2520b.zip', (string) $link);
        $this->assertMatchesRegularExpression('/X-Amz-Signature=[0-9a-f]{64}$/', (string) $link);
        $this->assertSame([], $this->http->sent());

        $config = new S3Config('http://127.0.0.1:9000', 'us-east-1', 'bucket1', true, '', true);
        $local  = new S3Storage(new S3Client($config, new SigV4Signer('AK', 'SK', 'us-east-1'), $this->http), $config, self::PART);
        $this->assertNull($local->temporaryLink('a.zip', 900));
    }

    public function testTemporaryLinkLifetimeIsCapped(): void
    {
        $this->assertStringContainsString('X-Amz-Expires=3600', (string) $this->storage()->temporaryLink('a.zip', 999999));
    }

    public function testTemporaryLinkNeverHoldsTheSecretKey(): void
    {
        $config  = new S3Config('https://s3.example.com', 'eu-west-1', 'bucket1', false);
        $storage = new S3Storage(new S3Client($config, new SigV4Signer('AK', 'SECRET-123', 'eu-west-1'), $this->http), $config, self::PART);

        $this->assertStringNotContainsString('SECRET-123', (string) $storage->temporaryLink('a.zip', 60));
    }

    public function testCopyOverFiveGigabytesRefused(): void
    {
        $this->http->queue(new HttpResponse(200, ['Content-Length' => (string) (5 * 1024 ** 3 + 1)], ''));

        try {
            $this->storage()->copy('huge.iso', 'copy.iso');
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $this->assertCount(1, $this->http->sent());
        }
    }

    public function testFileMoveCopiesThenDeletes(): void
    {
        $this->http->queue(new HttpResponse(200, ['Content-Length' => '3'], ''));
        $this->http->queue(new HttpResponse(200, [], '<CopyObjectResult/>'));
        $this->http->queue(new HttpResponse(204, [], ''));

        $item = $this->storage()->move('a.txt', 'docs/a.txt');
        $sent = $this->http->sent();

        $this->assertSame(['HEAD', 'PUT', 'DELETE'], [$sent[0]->method(), $sent[1]->method(), $sent[2]->method()]);
        $this->assertSame('/bucket1/a.txt', $sent[1]->headers()['x-amz-copy-source']);
        $this->assertSame('docs/a.txt', $item->path());
    }

    public function testFolderMoveOverLimitRefused(): void
    {
        $keys = [];
        for ($i = 0; $i <= 1000; ++$i) {
            $keys['docs/f' . $i] = 1;
        }

        $this->http->queue(new HttpResponse(404, [], ''));
        $this->http->queue(self::listing(['docs/f0' => 1]));
        $this->http->queue(self::listing($keys));

        $this->expectException(StorageException::class);
        $this->storage()->move('docs', 'archive');
    }

    public function testDeleteFolderDeletesEveryKeyUnderIt(): void
    {
        $this->http->queue(self::listing(['docs/' => 0, 'docs/a.txt' => 1, 'docs/img/b.png' => 2]));
        $this->http->queue(new HttpResponse(200, [], '<DeleteResult/>'));

        $this->storage()->deleteFolder('docs');
        $body = $this->http->sent()[1]->body();

        $this->assertStringContainsString('<Key>docs/</Key>', $body);
        $this->assertStringContainsString('<Key>docs/img/b.png</Key>', $body);
    }

    public function testTrashOfAFileDeletesTheObject(): void
    {
        $this->http->queue(new HttpResponse(200, ['Content-Length' => '5'], ''));
        $this->http->queue(new HttpResponse(204, [], ''));

        $this->storage()->trash('docs/a.txt');

        $this->assertSame('DELETE', $this->http->sent()[1]->method());
        $this->assertStringEndsWith('/docs/a.txt', (string) parse_url($this->http->sent()[1]->url(), PHP_URL_PATH));
    }

    public function testTrashOfAFolderDeletesEveryKeyUnderIt(): void
    {
        $this->http->queue(new HttpResponse(404, [], ''));
        $this->http->queue(self::listing(['docs/a.txt' => 1]));
        $this->http->queue(self::listing(['docs/' => 0, 'docs/a.txt' => 1]));
        $this->http->queue(new HttpResponse(200, [], '<DeleteResult/>'));

        $this->storage()->trash('docs');

        $this->assertStringContainsString('<Key>docs/a.txt</Key>', $this->http->sent()[3]->body());
    }

    public function testDriveRootCannotBeDeleted(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->storage()->deleteFolder('');
    }

    #[DataProvider('unsafePaths')]
    public function testDotSegmentsAndAbsolutePathsRefused(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->storage()->delete($path);
    }

    public static function unsafePaths(): array
    {
        return ['parent' => ['../x'], 'inner parent' => ['a/../../b'], 'current' => ['a/./b'], 'absolute' => ['/abs']];
    }

    public function testPrefixIsApplied(): void
    {
        $this->http->queue(new HttpResponse(204, [], ''));

        $this->storage('site/')->delete('a.txt');

        $this->assertSame('https://bucket1.s3.example.com/site/a.txt', $this->http->sent()[0]->url());
    }

    public function testUploadSessionArrayRoundTrip(): void
    {
        $session = (new UploadSession('a.bin', 'up-1', 8))->withPart(1, '"e1"', 8)->withPart(2, '"e2"', 3);

        $copy = UploadSession::fromArray(json_decode((string) json_encode($session->toArray()), true));

        $this->assertSame([1 => '"e1"', 2 => '"e2"'], $copy->parts());
        $this->assertSame(11, $copy->sent());
        $this->assertSame(3, $copy->nextPartNumber());
        $this->assertSame('up-1', $copy->uploadId());
    }

    private function storage(string $prefix = ''): S3Storage
    {
        $config = new S3Config('https://s3.example.com', 'eu-west-1', 'bucket1', false, $prefix);

        return new S3Storage(new S3Client($config, new SigV4Signer('AK', 'SK', 'eu-west-1'), $this->http), $config, self::PART);
    }

    private function tempFile(string $content): string
    {
        $file              = (string) tempnam(sys_get_temp_dir(), 'bitfm');
        $this->tempFiles[] = $file;
        file_put_contents($file, $content);

        return $file;
    }

    private static function listing(array $objects, array $prefixes = [], string $next = ''): HttpResponse
    {
        $xml = '<ListBucketResult>';
        foreach ($objects as $key => $size) {
            $xml .= '<Contents><Key>' . $key . '</Key><Size>' . $size . '</Size><LastModified>2026-12-20T10:00:00Z</LastModified></Contents>';
        }

        foreach ($prefixes as $prefix) {
            $xml .= '<CommonPrefixes><Prefix>' . $prefix . '</Prefix></CommonPrefixes>';
        }

        return new HttpResponse(200, [], $xml . ($next === '' ? '' : '<NextContinuationToken>' . $next . '</NextContinuationToken>') . '</ListBucketResult>');
    }

    private static function uploadStarted(): HttpResponse
    {
        return new HttpResponse(200, [], '<InitiateMultipartUploadResult><UploadId>up-1</UploadId></InitiateMultipartUploadResult>');
    }

    private static function summary(array $items): array
    {
        return array_map(static fn ($item): array => [$item->path(), $item->isFolder(), $item->size()], $items);
    }
}
