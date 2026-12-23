<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\S3\SigV4Signer;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * AWS Signature Version 4, checked against AWS's own published vectors:
 * the aws-c-auth signing test suite (v4/get-vanilla, v4/get-vanilla-query-order-key-case) and the
 * "GET Object" example on the S3 page "Signature Calculations for the Authorization Header: Transferring Payload in a Single Chunk".
 *
 * @internal
 *
 * @coversNothing
 */
class SigV4SignerTest extends TestCase
{
    private const SUITE_KEY = 'AKIDEXAMPLE';

    private const SUITE_SECRET = 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY';

    private const SUITE_TIME = '2015-08-30T12:36:00Z';

    private const S3_DOCS_KEY = 'AKIAIOSFODNN7EXAMPLE';

    private const S3_DOCS_SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    private const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testAwsSuiteGetVanilla(): void
    {
        $signed = self::suiteSigner()->sign(new HttpRequest('GET', 'https://example.amazonaws.com/'), new DateTimeImmutable(self::SUITE_TIME));

        $this->assertSame('20150830T123600Z', $signed->headers()['x-amz-date']);
        $this->assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, SignedHeaders=host;x-amz-date, Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31',
            $signed->headers()['authorization']
        );
    }

    public function testAwsSuiteQueryOrder(): void
    {
        $signed = self::suiteSigner()->sign(new HttpRequest('GET', 'https://example.amazonaws.com/?Param2=value2&Param1=value1'), new DateTimeImmutable(self::SUITE_TIME));

        $this->assertStringEndsWith('Signature=b97d918cfa904a5beff61c982a1b6f458b799221646efd99d3219ec94cdf2500', $signed->headers()['authorization']);
    }

    public function testPresignMatchesAwsExample(): void
    {
        $signer = new SigV4Signer('AKIAIOSFODNN7EXAMPLE', self::S3_DOCS_SECRET, 'us-east-1');
        $url    = $signer->presign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', new DateTimeImmutable('2013-05-24T00:00:00Z'), 86400);

        $this->assertSame(
            'https://examplebucket.s3.amazonaws.com/test.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404',
            $url
        );
    }

    public function testPresignKeepsAndSignsAnExistingQuery(): void
    {
        $signer = new SigV4Signer('AKIAIOSFODNN7EXAMPLE', self::S3_DOCS_SECRET, 'us-east-1');
        $time   = new DateTimeImmutable('2013-05-24T00:00:00Z');
        $plain  = $signer->presign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', $time, 60);
        $named  = $signer->presign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt?response-content-disposition=attachment', $time, 60);

        $this->assertStringStartsWith('https://examplebucket.s3.amazonaws.com/test.txt?response-content-disposition=attachment&X-Amz-Algorithm=', $named);
        $this->assertNotSame(substr($plain, -64), substr($named, -64));
    }

    public function testS3DocsGetObjectWithRange(): void
    {
        $request = new HttpRequest('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', [
            'Range'                => 'bytes=0-9',
            'x-amz-content-sha256' => self::EMPTY_SHA256,
        ]);

        $authorization = (new SigV4Signer(self::S3_DOCS_KEY, self::S3_DOCS_SECRET, 'us-east-1'))
            ->sign($request, new DateTimeImmutable('2013-05-24T00:00:00Z'))
            ->headers()['authorization'];

        $this->assertStringContainsString('Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request', $authorization);
        $this->assertStringContainsString('SignedHeaders=host;range;x-amz-content-sha256;x-amz-date', $authorization);
        $this->assertStringEndsWith('Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $authorization);
    }

    public function testS3DocsListObjectsQuery(): void
    {
        $request = new HttpRequest('GET', 'https://examplebucket.s3.amazonaws.com/?max-keys=2&prefix=J', [
            'x-amz-content-sha256' => self::EMPTY_SHA256,
        ]);

        $authorization = (new SigV4Signer(self::S3_DOCS_KEY, self::S3_DOCS_SECRET, 'us-east-1'))
            ->sign($request, new DateTimeImmutable('2013-05-24T00:00:00Z'))
            ->headers()['authorization'];

        $this->assertStringEndsWith('Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $authorization);
    }

    public function testPathSegmentsEncodedOnce(): void
    {
        $this->assertSame('/a%20b/%C3%BC%2B%25.txt', SigV4Signer::canonicalUri('/a b/ü+%.txt'));
        $this->assertSame('/a%20b/%C3%BC%2B%25.txt', SigV4Signer::canonicalUri('/a%20b/%C3%BC%2B%25.txt'));
        $this->assertSame('/', SigV4Signer::canonicalUri(''));
    }

    private static function suiteSigner(): SigV4Signer
    {
        return new SigV4Signer(self::SUITE_KEY, self::SUITE_SECRET, 'us-east-1', 'service');
    }
}
