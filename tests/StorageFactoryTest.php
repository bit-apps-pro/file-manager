<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Drive/FakeHttpTransport.php';

/**
 * Building a storage from a drive record or from form input.
 *
 * @internal
 *
 * @coversNothing
 */
class StorageFactoryTest extends TestCase
{
    private const SETTINGS = ['endpoint' => 'http://minio.local:9000', 'region' => 'us-east-1', 'bucket' => 'bucket1', 'pathStyle' => true, 'allowInsecure' => true];

    private FakeHttpTransport $http;

    private ?bool $insecureAsked = null;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
    }

    public function testDriveStorageUsesTheSealedSecretsAndInsecureFlag(): void
    {
        $box   = new SecretBox('salt');
        $drive = new DriveRecord(1, 'D', 's3', 'connected', self::SETTINGS, $box->seal(['accessKey' => 'AK1', 'secretKey' => 'SK1']), [], 1);
        $this->http->queue(new HttpResponse(200, [], '<ListBucketResult/>'));

        $this->factory($box)->forDrive($drive)->test();

        $this->assertTrue($this->insecureAsked);
        $this->assertStringContainsString('Credential=AK1/', $this->http->sent()[0]->headers()['authorization']);
        $this->assertStringStartsWith('http://minio.local:9000/bucket1?', $this->http->sent()[0]->url());
    }

    public function testUnreadableSecretsThrowSecretUnreadable(): void
    {
        $drive = new DriveRecord(1, 'D', 's3', 'connected', self::SETTINGS, (new SecretBox('old-salt'))->seal(['accessKey' => 'A', 'secretKey' => 'S']), [], 1);

        $this->expectException(SecretUnreadable::class);
        $this->factory(new SecretBox('new-salt'))->forDrive($drive);
    }

    public function testUnknownServiceRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->factory(new SecretBox('salt'))->forSettings('ftp', self::SETTINGS, ['accessKey' => 'A', 'secretKey' => 'S']);
    }

    public function testMissingKeysRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->factory(new SecretBox('salt'))->forSettings('s3', self::SETTINGS, ['accessKey' => 'A']);
    }

    private function factory(SecretBox $box): StorageFactory
    {
        return new StorageFactory($box, function (bool $allowInsecure) {
            $this->insecureAsked = $allowInsecure;

            return $this->http;
        });
    }
}
