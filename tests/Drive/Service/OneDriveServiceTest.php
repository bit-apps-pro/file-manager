<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Service;

use BitApps\FM\Drive\Cloud\OneDrive\OneDriveStorage;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\OneDriveService;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Drive\Service\ServiceField;
use BitApps\FM\Tests\Drive\Cloud\FakeTokenSource;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/../FakeHttpTransport.php';
require_once __DIR__ . '/../Cloud/FakeTokenSource.php';

/**
 * The OneDrive service: its form, its tenant-based sign-in and its settings.
 *
 * @internal
 *
 * @coversNothing
 */
final class OneDriveServiceTest extends TestCase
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

    public function testDescribesASignInService(): void
    {
        $service = new OneDriveService();

        $this->assertSame('onedrive', $service->key());
        $this->assertSame('OneDrive', $service->label());
        $this->assertSame(ServiceDefinition::OAUTH, $service->kind());
        $this->assertSame(['clientId', 'clientSecret', 'tenant'], array_map(static fn (ServiceField $field): string => $field->name(), $service->fields()));
        $this->assertSame(['clientSecret'], $service->secretKeys());
        $this->assertSame(['clientId', 'clientSecret', 'tenant'], $service->signInKeys());
        $this->assertNotEmpty($service->guide());
    }

    public function testTheTenantFieldExplainsSingleOrganizationApps(): void
    {
        $tenant = (new OneDriveService())->fields()[2]->toArray();

        $this->assertSame('Tenant ID', $tenant['label']);
        $this->assertStringContainsString('Directory (tenant) ID', $tenant['help']);
        $this->assertStringContainsString('Directory (tenant) ID', implode(' ', (new OneDriveService())->guide()));
    }

    public function testSignInUsesTheTenant(): void
    {
        $oauth = (new OneDriveService())->oauth();

        $this->assertSame('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/authorize', $oauth->authorizeUrl(['tenant' => 'contoso.onmicrosoft.com']));
        $this->assertSame('https://login.microsoftonline.com/common/oauth2/v2.0/token', $oauth->tokenUrl(['tenant' => 'common'], []));
        $this->assertNull($oauth->revokeUrl([]));
        $this->assertSame('Files.ReadWrite offline_access', $oauth->scope());
        $this->assertTrue($oauth->pkce());
    }

    public function testSignInAlwaysAsksWhichAccountToUse(): void
    {
        $this->assertSame(['prompt' => 'select_account'], (new OneDriveService())->oauth()->extraParams());
    }

    public function testTenantIsRequired(): void
    {
        $tenant = (new OneDriveService())->fields()[2]->toArray();
        $this->assertTrue($tenant['required']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Please enter the tenant ID.');

        (new OneDriveService())->cleanSettings(['clientId' => 'c', 'tenant' => ' ']);
    }

    public function testCommonTenantIsKept(): void
    {
        $this->assertSame(['clientId' => 'c', 'tenant' => 'common'], (new OneDriveService())->cleanSettings(['clientId' => 'c', 'tenant' => 'common']));
    }

    #[DataProvider('badTenants')]
    public function testBadTenantIsRefused(string $tenant): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new OneDriveService())->cleanSettings(['clientId' => 'c', 'tenant' => $tenant]);
    }

    public static function badTenants(): array
    {
        return ['path' => ['common/../x'], 'query' => ['common?x=1'], 'long' => [str_repeat('a', 65)], 'space' => ['a b']];
    }

    public function testStorageNeedsASignIn(): void
    {
        $this->expectException(SignInRequired::class);

        (new OneDriveService())->storage(new DriveContext(['clientId' => 'c'], [], new FakeHttpTransport()));
    }

    public function testStorageIsOneDrive(): void
    {
        $storage = (new OneDriveService())->storage(new DriveContext(['clientId' => 'c'], [], new FakeHttpTransport(), new FakeTokenSource()));

        $this->assertInstanceOf(OneDriveStorage::class, $storage);
    }
}
