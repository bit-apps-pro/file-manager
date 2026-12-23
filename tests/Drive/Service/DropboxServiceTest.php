<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Service;

use BitApps\FM\Drive\Cloud\Dropbox\DropboxStorage;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\DropboxService;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Drive\Service\ServiceField;
use BitApps\FM\Tests\Drive\Cloud\FakeTokenSource;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/../FakeHttpTransport.php';
require_once __DIR__ . '/../Cloud/FakeTokenSource.php';

/**
 * The Dropbox service: its form, its sign-in data and its settings.
 *
 * @internal
 *
 * @coversNothing
 */
final class DropboxServiceTest extends TestCase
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
        $service = new DropboxService();

        $this->assertSame('dropbox', $service->key());
        $this->assertSame('Dropbox', $service->label());
        $this->assertSame(ServiceDefinition::OAUTH, $service->kind());
        $this->assertSame(
            ['clientId' => 'App key', 'clientSecret' => 'App secret'],
            array_column(array_map(static fn (ServiceField $field): array => $field->toArray(), $service->fields()), 'label', 'name')
        );
        $this->assertSame(['clientSecret'], $service->secretKeys());
        $this->assertSame(['clientId', 'clientSecret'], $service->signInKeys());
        $this->assertNotEmpty($service->guide());
    }

    public function testSignInData(): void
    {
        $oauth = (new DropboxService())->oauth();

        $this->assertSame('https://www.dropbox.com/oauth2/authorize', $oauth->authorizeUrl([]));
        $this->assertSame('https://api.dropboxapi.com/oauth2/token', $oauth->tokenUrl([], []));
        $this->assertSame('https://api.dropboxapi.com/2/auth/token/revoke', $oauth->revokeUrl([]));
        $this->assertTrue($oauth->revokesAccessToken());
        $this->assertSame('account_info.read files.metadata.read files.metadata.write files.content.read files.content.write', $oauth->scope());
        $this->assertFalse($oauth->pkce());
        $this->assertSame(['token_access_type' => 'offline', 'force_reapprove' => 'true'], $oauth->extraParams());
    }

    public function testCleanSettingsKeepKnownKeys(): void
    {
        $clean = (new DropboxService())->cleanSettings(['clientId' => ' key ', 'startFolder' => ['id' => 'id:abc', 'name' => 'Backups'], 'other' => 'dropped']);

        $this->assertSame(['clientId' => 'key', 'startFolder' => ['id' => 'id:abc', 'name' => 'Backups']], $clean);
    }

    public function testEmptyAppKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Please enter the app key.');

        (new DropboxService())->cleanSettings(['clientId' => ' ']);
    }

    public function testStorageNeedsASignIn(): void
    {
        $this->expectException(SignInRequired::class);

        (new DropboxService())->storage(new DriveContext(['clientId' => 'c'], [], new FakeHttpTransport()));
    }

    public function testStorageIsDropbox(): void
    {
        $storage = (new DropboxService())->storage(new DriveContext(['clientId' => 'c'], [], new FakeHttpTransport(), new FakeTokenSource()));

        $this->assertInstanceOf(DropboxStorage::class, $storage);
    }

    public function testStorageUsesTheTeamSpace(): void
    {
        $http = new FakeHttpTransport();
        $http->queue(new HttpResponse(200, [], '{"entries":[],"cursor":"END","has_more":false}'));
        $settings = ['clientId' => 'c', 'startFolder' => ['id' => 'team', 'name' => 'Team space', 'driveId' => '7']];

        (new DropboxService())->storage(new DriveContext($settings, [], $http, new FakeTokenSource()))->test();

        $this->assertSame('{".tag":"root","root":"7"}', $http->sent()[0]->headers()['dropbox-api-path-root']);
    }
}
