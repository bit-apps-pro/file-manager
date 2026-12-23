<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Http\EndpointGuard;
use BitApps\FM\Drive\Http\StorageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Storage endpoints must use https (unless allowed) and never reach cloud metadata addresses.
 *
 * @internal
 *
 * @coversNothing
 */
class EndpointGuardTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testHttpsPublicHostPasses(): void
    {
        self::guard(['52.216.1.1'])->check('https://s3.amazonaws.com/bucket');
        $this->addToAssertionCount(1);
    }

    public function testHttpRefusedUnlessInsecureAllowed(): void
    {
        self::guard(['10.0.0.5'], true)->check('http://minio.local:9000/b');

        $this->expectException(StorageException::class);
        self::guard(['10.0.0.5'])->check('http://minio.local:9000/b');
    }

    public function testOtherSchemesRefused(): void
    {
        $this->expectException(StorageException::class);
        self::guard(['10.0.0.5'], true)->check('file:///etc/passwd');
    }

    #[DataProvider('metadataAddresses')]
    public function testMetadataAddressesRefused(string $ip): void
    {
        $this->expectException(StorageException::class);
        self::guard([$ip])->check('https://evil.example.com/');
    }

    public static function metadataAddresses(): array
    {
        return [
            'aws v4'        => ['169.254.169.254'],
            'link-local v4' => ['169.254.0.1'],
            'link-local v6' => ['fe80::1'],
            'aws v6'        => ['fd00:ec2::254'],
            'v4 mapped v6'  => ['::ffff:169.254.169.254'],
        ];
    }

    public function testAnyBadAddressAmongManyRefuses(): void
    {
        $this->expectException(StorageException::class);
        self::guard(['52.216.1.1', '169.254.169.254'])->check('https://mixed.example.com/');
    }

    public function testIpLiteralHostIsCheckedWithoutDns(): void
    {
        $guard = new EndpointGuard(false, static function (): array {
            throw new \LogicException('DNS must not be used for an IP literal.');
        });

        $this->expectException(StorageException::class);
        $guard->check('https://[fe80::1]/x');
    }

    public function testPrivateAddressAllowed(): void
    {
        self::guard(['10.0.0.5'])->check('https://minio.internal/b');
        $this->addToAssertionCount(1);
    }

    public function testUnresolvableHostRefused(): void
    {
        $this->expectException(StorageException::class);
        self::guard([])->check('https://nowhere.invalid/');
    }

    public function testHostIsResolvedOncePerGuard(): void
    {
        $lookups = 0;
        $guard   = new EndpointGuard(false, static function (string $host) use (&$lookups): array {
            ++$lookups;

            return ['203.0.113.10'];
        });

        $guard->check('https://s3.example.com/a');
        $guard->check('https://s3.example.com/b');

        $this->assertSame(1, $lookups);
    }

    public function testRefusedHostIsCheckedAgain(): void
    {
        $lookups = 0;
        $guard   = new EndpointGuard(false, static function (string $host) use (&$lookups): array {
            ++$lookups;

            return ['169.254.169.254'];
        });

        foreach (['https://s3.example.com/a', 'https://s3.example.com/b'] as $url) {
            try {
                $guard->check($url);
            } catch (StorageException $e) {
                $this->assertSame('This storage address is not allowed.', $e->getMessage());
            }
        }

        $this->assertSame(2, $lookups);
    }

    private static function guard(array $ips, bool $allowInsecure = false): EndpointGuard
    {
        return new EndpointGuard($allowInsecure, static fn (string $host): array => $ips);
    }
}
