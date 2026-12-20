<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Service;

use BitApps\FM\Drive\Service\ServiceField;
use BitApps\FM\Drive\Service\ServiceRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * The registry describes every drive service as data: fields, limits and public details.
 *
 * @internal
 *
 * @coversNothing
 */
final class ServiceRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        WP_Mock::userFunction('__', ['return_arg' => 0]);
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testRegistryListsS3WithItsFields(): void
    {
        $s3 = ServiceRegistry::forSite()->get('s3');

        $names   = array_map(static fn (ServiceField $field): string => $field->name(), $s3->fields());
        $secrets = array_values(array_map(static fn (ServiceField $field): string => $field->name(), array_filter($s3->fields(), static fn (ServiceField $field): bool => $field->secret())));

        $this->assertSame('S3-compatible', $s3->label());
        $this->assertSame('keys', $s3->kind());
        $this->assertSame(['endpoint', 'region', 'bucket', 'pathStyle', 'prefix', 'allowInsecure', 'accessKey', 'secretKey'], $names);
        $this->assertSame(['accessKey', 'secretKey'], $secrets);
        $this->assertSame([], $s3->guide());
        $this->assertSame($secrets, $s3->secretKeys());
    }

    public function testUnknownServiceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This drive service is not supported.');

        ServiceRegistry::forSite()->get('ftp');
    }

    public function testLabelOfAnUnknownServiceIsItsKey(): void
    {
        $this->assertSame('ftp', ServiceRegistry::forSite()->label('ftp'));
        $this->assertSame('S3-compatible', ServiceRegistry::forSite()->label('s3'));
    }

    public function testPublicArrayHasNoSecretValues(): void
    {
        $public = ServiceRegistry::forSite()->get('s3')->toPublicArray();

        $this->assertSame('s3', $public['id']);
        $this->assertSame('keys', $public['kind']);
        $this->assertSame(['name' => 'accessKey', 'label' => 'Access key', 'type' => 'secret', 'required' => true, 'secret' => true, 'options' => [], 'help' => ''], $public['fields'][6]);
        $this->assertArrayHasKey('limits', $public);
        $this->assertArrayNotHasKey('value', $public['fields'][6]);
    }

    public function testKeysListEveryService(): void
    {
        $this->assertContains('s3', ServiceRegistry::forSite()->keys());
    }
}
