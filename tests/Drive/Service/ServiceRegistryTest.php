<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Service;

use BitApps\FM\Drive\Service\ServiceDefinition;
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

        $names = array_map(static fn (ServiceField $field): string => $field->name(), $s3->fields());

        $this->assertSame('S3-compatible', $s3->label());
        $this->assertSame('keys', $s3->kind());
        $this->assertSame(['endpoint', 'region', 'bucket', 'pathStyle', 'prefix', 'allowInsecure', 'accessKey', 'secretKey'], $names);
        $this->assertSame([], $s3->guide());
        $this->assertSame(['accessKey', 'secretKey'], $s3->secretKeys());
    }

    public function testRegistryListsTheServicesInTheOrderOfTheForm(): void
    {
        $keys = array_map(static fn (ServiceDefinition $service): string => $service->key(), ServiceRegistry::forSite()->all());

        $this->assertSame(['s3', 'google', 'onedrive', 'dropbox', 'zoho'], $keys);
    }

    public function testUnknownServiceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This drive service is not supported.');

        ServiceRegistry::forSite()->get('ftp');
    }

    public function testPublicArrayHasNoSecretValues(): void
    {
        $public = ServiceRegistry::forSite()->get('s3')->toPublicArray();

        $this->assertSame('s3', $public['id']);
        $this->assertSame('keys', $public['kind']);
        $this->assertSame(['name' => 'accessKey', 'label' => 'Access key', 'type' => 'secret', 'required' => true, 'options' => [], 'help' => ''], $public['fields'][6]);
        $this->assertArrayHasKey('limits', $public);
        $this->assertArrayNotHasKey('value', $public['fields'][6]);
    }
}
