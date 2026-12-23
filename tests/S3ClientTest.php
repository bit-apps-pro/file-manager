<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\S3\S3Client;
use BitApps\FM\Drive\S3\S3Config;
use BitApps\FM\Drive\S3\SigV4Signer;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Drive/FakeHttpTransport.php';

/**
 * Raw S3 calls: URLs, signing headers, XML answers, S3 error bodies and multipart uploads.
 *
 * @internal
 *
 * @coversNothing
 */
class S3ClientTest extends TestCase
{
    private const NS = 'xmlns="http://s3.amazonaws.com/doc/2006-03-01/"';

    private const SECRET = 'SECRET-KEY-VALUE';

    private FakeHttpTransport $http;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
    }

    public function testListObjectsReadsKeysPrefixesAndToken(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<ListBucketResult ' . self::NS . '>'
            . '<Contents><Key>a.txt</Key><Size>12</Size><LastModified>2026-12-20T10:00:00.000Z</LastModified></Contents>'
            . '<Contents><Key>b.txt</Key><Size>0</Size><LastModified>2026-12-20T11:00:00.000Z</LastModified></Contents>'
            . '<CommonPrefixes><Prefix>photos/</Prefix></CommonPrefixes>'
            . '<NextContinuationToken>t2</NextContinuationToken></ListBucketResult>'));

        $result = $this->client()->listObjects('', '/', 't1');
        $url    = $this->http->sent()[0]->url();

        $this->assertSame([['key' => 'a.txt', 'size' => 12, 'modified' => 1797760800], ['key' => 'b.txt', 'size' => 0, 'modified' => 1797764400]], $result['objects']);
        $this->assertSame(['photos/'], $result['prefixes']);
        $this->assertSame('t2', $result['next']);
        $this->assertStringStartsWith('https://bucket1.s3.example.com/?', $url);
        $this->assertStringContainsString('list-type=2', $url);
        $this->assertStringContainsString('delimiter=%2F', $url);
        $this->assertStringContainsString('continuation-token=t1', $url);
    }

    public function testRequestsAreSignedWithPayloadHash(): void
    {
        $this->http->queue(new HttpResponse(200, [], ''));

        $this->client()->putObject('k.txt', 'hello', 'text/plain');
        $headers = $this->http->sent()[0]->headers();

        $this->assertSame(hash('sha256', 'hello'), $headers['x-amz-content-sha256']);
        $this->assertSame('text/plain', $headers['content-type']);
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential=AK/20261220/eu-west-1/s3/aws4_request', $headers['authorization']);
        $this->assertStringNotContainsString(self::SECRET, implode(' ', $headers));
    }

    public function testPathStyleAndVirtualHostUrls(): void
    {
        $path    = new S3Config('https://minio.example.com:9000', 'us-east-1', 'bucket1', true);
        $virtual = new S3Config('https://s3.example.com', 'us-east-1', 'bucket1', false);

        $this->assertSame('https://minio.example.com:9000/bucket1/docs/a.txt', $path->objectUrl('docs/a.txt'));
        $this->assertSame('https://bucket1.s3.example.com/docs/a.txt', $virtual->objectUrl('docs/a.txt'));
        $this->assertSame('https://minio.example.com:9000/bucket1?uploads=', $path->objectUrl('', ['uploads' => '']));
    }

    public function testErrorXmlBecomesStorageExceptionWithCode(): void
    {
        $this->http->queue(new HttpResponse(403, [], '<Error><Code>AccessDenied</Code><Message>Access Denied for ' . self::SECRET . '</Message></Error>'));

        try {
            $this->client()->headObject('a.txt');
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $this->assertSame(403, $e->status());
            $this->assertStringContainsString('AccessDenied', $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    public function testHeadObjectNotFoundIsNull(): void
    {
        $this->http->queue(new HttpResponse(404, [], ''));

        $this->assertNull($this->client()->headObject('missing.txt'));
    }

    public function testHeadObjectReadsSizeTimeAndType(): void
    {
        $this->http->queue(new HttpResponse(200, ['Content-Length' => '42', 'Last-Modified' => 'Sun, 20 Dec 2026 10:00:00 GMT', 'Content-Type' => 'image/png'], ''));

        $this->assertSame(['size' => 42, 'modified' => 1797760800, 'type' => 'image/png'], $this->client()->headObject('a.png'));
    }

    public function testDownloadErrorReadsTheErrorFromTheFileAndRemovesIt(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'bitfm');
        file_put_contents($file, '<Error><Code>NoSuchKey</Code></Error>');
        $this->http->queue(new HttpResponse(404, [], ''));

        try {
            $this->client()->getObjectToFile('gone.txt', $file, 'bytes=0-9');
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $this->assertStringContainsString('NoSuchKey', $e->getMessage());
            $this->assertFileDoesNotExist($file);
        }

        $sent = $this->http->sent()[0];
        $this->assertSame($file, $sent->saveTo());
        $this->assertSame('bytes=0-9', $sent->headers()['range']);
        $this->assertGreaterThan(20, $sent->timeout());
    }

    public function testLongWritesUseTheTransferTimeout(): void
    {
        $this->http->queue(new HttpResponse(200, [], ''));
        $this->http->queue(new HttpResponse(200, ['ETag' => '"p1"'], ''));
        $this->http->queue(new HttpResponse(200, [], '<CopyObjectResult ' . self::NS . '><ETag>"x"</ETag></CopyObjectResult>'));
        $this->http->queue(new HttpResponse(200, [], '<CompleteMultipartUploadResult ' . self::NS . '/>'));
        $client = $this->client();

        $client->putObject('a.txt', 'A');
        $client->uploadPart('big.bin', 'up1', 1, 'B');
        $client->copyObject('a.txt', 'b.txt');
        $client->completeMultipartUpload('big.bin', 'up1', [1 => '"p1"']);

        foreach ($this->http->sent() as $sent) {
            $this->assertGreaterThan(20, $sent->timeout());
        }
        $this->assertCount(4, $this->http->sent());
    }

    public function testCopyErrorInsideA200AnswerIsAnError(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<Error><Code>InternalError</Code></Error>'));

        $this->expectException(StorageException::class);
        $this->client()->copyObject('a b.txt', 'c.txt');
    }

    public function testCopySendsTheEncodedSource(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<CopyObjectResult ' . self::NS . '><ETag>"x"</ETag></CopyObjectResult>'));

        $this->client()->copyObject('a b.txt', 'c.txt');

        $this->assertSame('/bucket1/a%20b.txt', $this->http->sent()[0]->headers()['x-amz-copy-source']);
    }

    public function testDeleteObjectsSendsContentMd5AndEscapedKeys(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<DeleteResult ' . self::NS . '></DeleteResult>'));

        $this->client()->deleteObjects(['a&b.txt', 'c.txt']);
        $sent = $this->http->sent()[0];

        $this->assertSame('POST', $sent->method());
        $this->assertStringContainsString('delete=', $sent->url());
        $this->assertStringContainsString('<Key>a&amp;b.txt</Key>', $sent->body());
        $this->assertSame(base64_encode(md5($sent->body(), true)), $sent->headers()['content-md5']);
    }

    public function testDeleteObjectsReportsPerKeyErrors(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<DeleteResult ' . self::NS . '><Error><Key>a.txt</Key><Code>AccessDenied</Code></Error></DeleteResult>'));

        $this->expectException(StorageException::class);
        $this->client()->deleteObjects(['a.txt']);
    }

    public function testMultipartFlowSendsPartNumbersAndEtags(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<InitiateMultipartUploadResult ' . self::NS . '><UploadId>up-1</UploadId></InitiateMultipartUploadResult>'));
        $this->http->queue(new HttpResponse(200, ['ETag' => '"e1"'], ''));
        $this->http->queue(new HttpResponse(200, ['ETag' => '"e2"'], ''));
        $this->http->queue(new HttpResponse(200, [], '<CompleteMultipartUploadResult ' . self::NS . '></CompleteMultipartUploadResult>'));

        $client   = $this->client();
        $uploadId = $client->createMultipartUpload('big.bin', 'application/octet-stream');
        $etags    = [2 => $client->uploadPart('big.bin', $uploadId, 2, 'BB'), 1 => $client->uploadPart('big.bin', $uploadId, 1, 'AA')];
        $client->completeMultipartUpload('big.bin', $uploadId, $etags);
        $sent = $this->http->sent();

        $this->assertSame('up-1', $uploadId);
        $this->assertStringContainsString('partNumber=2', $sent[1]->url());
        $this->assertStringContainsString('uploadId=up-1', $sent[1]->url());
        $this->assertSame('<CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>"e2"</ETag></Part><Part><PartNumber>2</PartNumber><ETag>"e1"</ETag></Part></CompleteMultipartUpload>', $sent[3]->body());
    }

    public function testCompleteErrorInsideA200AnswerIsAnError(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<Error><Code>InvalidPart</Code></Error>'));

        $this->expectException(StorageException::class);
        $this->client()->completeMultipartUpload('big.bin', 'up-1', [1 => '"e1"']);
    }

    public function testOddKeysAreEncodedOnceInTheUrl(): void
    {
        $this->http->queue(new HttpResponse(200, [], ''));

        $this->client()->putObject('a b/ü+%.txt', 'x');

        $this->assertSame('https://bucket1.s3.example.com/a%20b/%C3%BC%2B%25.txt', $this->http->sent()[0]->url());
    }

    public function testExternalEntitiesAreNotLoaded(): void
    {
        $secretFile = tempnam(sys_get_temp_dir(), 'bitfm');
        file_put_contents($secretFile, 'XXE-LEAK');
        $this->http->queue(new HttpResponse(200, [], '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file://' . $secretFile . '">]>'
            . '<ListBucketResult ' . self::NS . '><Contents><Key>k&x;</Key><Size>1</Size><LastModified>2026-12-20T10:00:00Z</LastModified></Contents></ListBucketResult>'));

        $result = $this->client()->listObjects('');
        unlink($secretFile);

        $this->assertStringNotContainsString('XXE-LEAK', (string) json_encode($result));
    }

    #[DataProvider('badSettings')]
    public function testFromSettingsRefusesBadValues(array $settings): void
    {
        $this->expectException(\InvalidArgumentException::class);
        S3Config::fromSettings($settings + self::goodSettings());
    }

    public static function badSettings(): array
    {
        return [
            'no endpoint'      => [['endpoint' => '']],
            'not a url'        => [['endpoint' => 'minio']],
            'ftp endpoint'     => [['endpoint' => 'ftp://s3.example.com']],
            'bad region'       => [['region' => 'EU West']],
            'bad bucket'       => [['bucket' => 'My_Bucket']],
            'short bucket'     => [['bucket' => 'ab']],
            'dot-dot prefix'   => [['prefix' => 'a/../b']],
        ];
    }

    public function testFromSettingsNormalizesPrefixAndAcceptsAuto(): void
    {
        $config = S3Config::fromSettings(['prefix' => '/site/backups', 'region' => 'auto'] + self::goodSettings());

        $this->assertSame('site/backups/', $config->prefix());
        $this->assertSame('auto', $config->region());
        $this->assertSame('', S3Config::fromSettings(self::goodSettings())->prefix());
    }

    private static function goodSettings(): array
    {
        return ['endpoint' => 'https://s3.example.com', 'region' => 'eu-west-1', 'bucket' => 'bucket1', 'pathStyle' => false, 'prefix' => '', 'allowInsecure' => false];
    }

    private function client(): S3Client
    {
        return new S3Client(
            new S3Config('https://s3.example.com', 'eu-west-1', 'bucket1', false),
            new SigV4Signer('AK', self::SECRET, 'eu-west-1'),
            $this->http,
            static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-20T10:00:00Z')
        );
    }
}
