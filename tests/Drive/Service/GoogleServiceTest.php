<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Service;

use BitApps\FM\Drive\Cloud\Google\GoogleStorage;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\GoogleService;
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
 * The Google Drive service: its form, its sign-in and its settings.
 *
 * @internal
 *
 * @coversNothing
 */
final class GoogleServiceTest extends TestCase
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
        $service = new GoogleService();
        $secret  = array_values(array_filter($service->fields(), static fn (ServiceField $field): bool => $field->secret()));

        $this->assertSame('google', $service->key());
        $this->assertSame('Google Drive', $service->label());
        $this->assertSame(ServiceDefinition::OAUTH, $service->kind());
        $this->assertSame(['clientId', 'clientSecret'], array_map(static fn (ServiceField $field): string => $field->name(), $service->fields()));
        $this->assertSame(['clientSecret'], array_map(static fn (ServiceField $field): string => $field->name(), $secret));
        $this->assertSame(['clientSecret'], $service->secretKeys());
        $this->assertSame(['clientId', 'clientSecret'], $service->signInKeys());
        $this->assertNotEmpty($service->guide());
    }

    public function testSignInUsesGoogleUrlsWithPkceAndOfflineAccess(): void
    {
        $oauth = (new GoogleService())->oauth();

        $this->assertSame('https://accounts.google.com/o/oauth2/v2/auth', $oauth->authorizeUrl([]));
        $this->assertSame('https://oauth2.googleapis.com/token', $oauth->tokenUrl([], []));
        $this->assertSame('https://oauth2.googleapis.com/revoke', $oauth->revokeUrl([]));
        $this->assertSame('https://www.googleapis.com/auth/drive', $oauth->scope());
        $this->assertTrue($oauth->pkce());
        $this->assertSame(['access_type' => 'offline', 'prompt' => 'consent'], $oauth->extraParams());
    }

    public function testEndedSignInMentionsTheTestingStatus(): void
    {
        $this->assertSame(
            'Google ended the sign-in. If your Google app is in Testing, set it to In production and sign in again.',
            (new GoogleService())->oauth()->revokedMessage('Google Drive')
        );
        $this->assertTrue((new GoogleService())->oauth()->isRevokedAnswer(new HttpResponse(400, [], '{"error":"invalid_grant"}')));
    }

    public function testCleanSettingsNeedsTheClientIdAndKeepsAStartFolder(): void
    {
        $clean = (new GoogleService())->cleanSettings([
            'clientId'    => ' 123.apps.googleusercontent.com ',
            'startFolder' => ['id' => 'D-1', 'name' => 'Team', 'driveId' => 'D-1', 'extra' => 'x'],
            'other'       => 'dropped',
        ]);

        $this->assertSame(['clientId' => '123.apps.googleusercontent.com', 'startFolder' => ['id' => 'D-1', 'name' => 'Team', 'driveId' => 'D-1']], $clean);

        $this->expectException(InvalidArgumentException::class);
        (new GoogleService())->cleanSettings(['clientId' => ' ']);
    }

    public function testStartFolderIdMayHoldAColon(): void
    {
        $folder = ['id' => 'id:a4ayc_80_OEAAAAAAAAAXw', 'name' => 'n'];

        $this->assertSame($folder, (new GoogleService())->cleanSettings(['clientId' => 'c', 'startFolder' => $folder])['startFolder']);
    }

    public function testBadStartFolderIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new GoogleService())->cleanSettings(['clientId' => 'c', 'startFolder' => ['id' => "x' or 1=1", 'name' => 'n']]);
    }

    public function testStorageNeedsASignIn(): void
    {
        $this->expectException(SignInRequired::class);

        (new GoogleService())->storage(new DriveContext(['clientId' => 'c'], [], new FakeHttpTransport()));
    }

    public function testStorageStartsAtTheStartFolder(): void
    {
        $storage = (new GoogleService())->storage(new DriveContext(['clientId' => 'c'], [], new FakeHttpTransport(), new FakeTokenSource()));

        $this->assertInstanceOf(GoogleStorage::class, $storage);
    }
}
