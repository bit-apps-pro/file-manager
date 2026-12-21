<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Service;

use BitApps\FM\Drive\Cloud\Zoho\ZohoStorage;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\OAuth\OAuthClient;
use BitApps\FM\Drive\OAuth\OAuthError;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Drive\Service\ServiceField;
use BitApps\FM\Drive\Service\ZohoService;
use BitApps\FM\Tests\Drive\Cloud\FakeTokenSource;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/../FakeHttpTransport.php';
require_once __DIR__ . '/../Cloud/FakeTokenSource.php';

/**
 * The Zoho WorkDrive service: its form, its data-center hosts, its sign-in and its settings.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZohoServiceTest extends TestCase
{
    private const SCOPES = 'WorkDrive.files.READ,ZohoFiles.files.READ,WorkDrive.files.CREATE,WorkDrive.files.UPDATE,WorkDrive.teamfolders.READ,WorkDrive.team.READ,WorkDrive.users.READ';

    private const SIGNED_IN = ['clientId' => 'c', 'dataCenter' => 'US', 'accountsHost' => 'accounts.zoho.eu', 'apiHost' => 'www.zohoapis.eu'];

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

    public function testDescribesASignInServiceWithA20MbCap(): void
    {
        $service = new ZohoService();
        $fields  = array_map(static fn (ServiceField $field): array => $field->toArray(), $service->fields());

        $this->assertSame('zoho', $service->key());
        $this->assertSame('Zoho WorkDrive', $service->label());
        $this->assertSame(ServiceDefinition::OAUTH, $service->kind());
        $this->assertSame(['clientId', 'clientSecret', 'dataCenter'], array_column($fields, 'name'));
        $this->assertSame(ServiceField::SELECT, $fields[2]['type']);
        $this->assertSame(['US', 'EU', 'IN', 'AU', 'JP', 'CA', 'SA', 'UK'], array_keys($fields[2]['options']));
        $this->assertSame(['clientSecret'], $service->secretKeys());
        $this->assertSame(['clientId', 'clientSecret', 'dataCenter'], $service->signInKeys());
        $this->assertSame(['accountsHost', 'apiHost'], $service->signInSettingKeys());
        $this->assertSame(['maxPartBytes' => 20971520, 'maxFileBytes' => 20971520, 'trash' => true], $service->limits()->toArray());
        $this->assertNotEmpty($service->guide());
    }

    public function testSignInStartsAtTheChosenDataCenter(): void
    {
        $oauth = (new ZohoService())->oauth();

        $this->assertSame('https://accounts.zoho.eu/oauth/v2/auth', $oauth->authorizeUrl(['dataCenter' => 'EU']));
        $this->assertSame('https://accounts.zohocloud.ca/oauth/v2/auth', $oauth->authorizeUrl(['dataCenter' => 'CA']));
        $this->assertSame(self::SCOPES, $oauth->scope());
        $this->assertFalse($oauth->pkce());
        $this->assertSame(['access_type' => 'offline', 'prompt' => 'consent'], $oauth->extraParams());
    }

    public function testCodeIsExchangedAtTheAccountsServerOfTheCallback(): void
    {
        $url = (new ZohoService())->oauth()->tokenUrl(['dataCenter' => 'US'], ['code' => 'x', 'accounts-server' => 'https://accounts.zoho.in']);

        $this->assertSame('https://accounts.zoho.in/oauth/v2/token', $url);
    }

    #[DataProvider('foreignServers')]
    public function testCallbackHostOutsideTheListIsRefused(string $server): void
    {
        $this->expectException(OAuthError::class);

        (new ZohoService())->oauth()->tokenUrl(['dataCenter' => 'US'], ['code' => 'x', 'accounts-server' => $server]);
    }

    public static function foreignServers(): array
    {
        return [
            'other host'      => ['https://evil.example'],
            'look-alike host' => ['https://accounts.zoho.com.evil.example'],
            'plain http'      => ['http://accounts.zoho.com'],
            'with a path'     => ['https://accounts.zoho.com/x'],
            'missing'         => [''],
        ];
    }

    public function testSignInSavesTheHostsOfTheAccountDataCenter(): void
    {
        $settings = (new ZohoService())->oauth()->apiSettings(['api_domain' => 'https://www.zohoapis.in'], ['accounts-server' => 'https://accounts.zoho.in']);

        $this->assertSame(['accountsHost' => 'accounts.zoho.in', 'apiHost' => 'www.zohoapis.in'], $settings);
    }

    #[DataProvider('wrongApiDomains')]
    public function testApiDomainMustMatchTheDataCenter(string $apiDomain): void
    {
        $this->expectException(OAuthError::class);

        (new ZohoService())->oauth()->apiSettings(['api_domain' => $apiDomain], ['accounts-server' => 'https://accounts.zoho.in']);
    }

    public static function wrongApiDomains(): array
    {
        return [
            'other data center' => ['https://www.zohoapis.com'],
            'other host'        => ['https://evil.example'],
            'plain http'        => ['http://www.zohoapis.in'],
            'missing'           => [''],
        ];
    }

    public function testRefreshAndRevokeUseTheSavedAccountsHost(): void
    {
        $oauth = (new ZohoService())->oauth();

        $this->assertSame('https://accounts.zoho.eu/oauth/v2/token', $oauth->tokenUrl(self::SIGNED_IN, []));
        $this->assertSame('https://accounts.zoho.eu/oauth/v2/token/revoke', $oauth->revokeUrl(self::SIGNED_IN));
    }

    public function testRevokeSendsTheTokenInTheQuery(): void
    {
        $http = new FakeHttpTransport();
        $http->queue(new HttpResponse(200, [], '{"status":"success"}'));

        (new OAuthClient((new ZohoService())->oauth(), $http, 'Zoho WorkDrive'))->revoke(self::SIGNED_IN, 'RT 1');

        $this->assertSame('https://accounts.zoho.eu/oauth/v2/token/revoke?token=RT%201', $http->sent()[0]->url());
        $this->assertSame('', $http->sent()[0]->body());
    }

    public function testInvalidCodeAnswerMeansTheSignInEnded(): void
    {
        $oauth = (new ZohoService())->oauth();

        $this->assertTrue($oauth->isRevokedAnswer(new HttpResponse(200, [], '{"error":"invalid_code"}')));
        $this->assertFalse($oauth->isRevokedAnswer(new HttpResponse(200, [], '{"access_token":"a","expires_in":3600}')));
    }

    public function testCleanSettingsNeedsTheClientIdAndADataCenter(): void
    {
        $clean = (new ZohoService())->cleanSettings(['clientId' => ' c ', 'dataCenter' => 'EU', 'apiHost' => 'evil.example', 'startFolder' => ['id' => 'abc12', 'name' => 'My Folders']]);

        $this->assertSame(['clientId' => 'c', 'dataCenter' => 'EU', 'startFolder' => ['id' => 'abc12', 'name' => 'My Folders']], $clean);

        $this->expectException(InvalidArgumentException::class);
        (new ZohoService())->cleanSettings(['clientId' => 'c', 'dataCenter' => 'CN']);
    }

    public function testStorageNeedsASignIn(): void
    {
        $this->expectException(SignInRequired::class);

        (new ZohoService())->storage(new DriveContext(self::SIGNED_IN, [], new FakeHttpTransport()));
    }

    public function testStorageNeedsTheSavedApiHost(): void
    {
        $this->expectException(SignInRequired::class);

        (new ZohoService())->storage(new DriveContext(['clientId' => 'c', 'dataCenter' => 'US'], [], new FakeHttpTransport(), new FakeTokenSource()));
    }

    public function testStorageIsAZohoStorage(): void
    {
        $storage = (new ZohoService())->storage(new DriveContext(self::SIGNED_IN, [], new FakeHttpTransport(), new FakeTokenSource()));

        $this->assertInstanceOf(ZohoStorage::class, $storage);
    }
}
