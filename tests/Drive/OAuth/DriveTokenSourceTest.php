<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\OAuth;

use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\OAuth\DriveTokenSource;
use BitApps\FM\Drive\OAuth\OAuthClient;
use BitApps\FM\Drive\OAuth\OAuthTokens;
use BitApps\FM\Drive\OAuth\SignInRequired;

require_once __DIR__ . '/OAuthTestCase.php';

/**
 * Giving storages a valid access token and refreshing it once, under the drive's lock.
 *
 * @internal
 *
 * @coversNothing
 */
final class DriveTokenSourceTest extends OAuthTestCase
{
    public function testFreshTokenIsUsedWithoutRefresh(): void
    {
        $source = $this->source(new OAuthTokens('AT-1', self::NOW + 3600, 'RT-1'));

        $this->assertSame('AT-1', $source->accessToken());
        $this->assertSame([], $this->http->sent());
    }

    public function testRefreshSavesARotatedRefreshToken(): void
    {
        $source = $this->source(new OAuthTokens('AT-1', self::NOW + 60, 'RT-1'));
        $this->answer(200, ['access_token' => 'AT-2', 'expires_in' => 3600, 'refresh_token' => 'RT-2']);

        $this->assertSame('AT-2', $source->accessToken());
        $this->assertSame('AT-2', $source->accessToken());

        $this->assertCount(1, $this->http->sent());
        $this->assertSame('https://auth.example.com/common/token', $this->lastRequest()->url());
        $this->assertSame(
            ['grant_type' => 'refresh_token', 'refresh_token' => 'RT-1', 'client_id' => 'CID', 'client_secret' => 'CS'],
            $this->formOf($this->lastRequest())
        );
        $this->assertEquals(new OAuthTokens('AT-2', self::NOW + 3600, 'RT-2'), $this->store->tokens(1));
    }

    public function testRefreshKeepsTheOldRefreshTokenWhenNoneIsReturned(): void
    {
        $source = $this->source(new OAuthTokens('AT-1', self::NOW + 60, 'RT-1'));
        $this->answer(200, ['access_token' => 'AT-2', 'expires_in' => 3600]);

        $source->accessToken();

        $this->assertEquals(new OAuthTokens('AT-2', self::NOW + 3600, 'RT-1'), $this->store->tokens(1));
    }

    public function testConcurrentRefreshUsesTheTokenTheOtherRequestSaved(): void
    {
        $source = $this->source(new OAuthTokens('AT-1', self::NOW + 3600, 'RT-1'));
        $source->accessToken();
        $this->store->saveTokens(1, new OAuthTokens('AT-OTHER', self::NOW + 3600, 'RT-OTHER'));

        $this->assertSame('AT-OTHER', $source->forceRefresh());
        $this->assertSame([], $this->http->sent());
    }

    public function testForceRefreshAsksTheServiceWhenNobodyElseDid(): void
    {
        $source = $this->source(new OAuthTokens('AT-1', self::NOW + 3600, 'RT-1'));
        $source->accessToken();
        $this->answer(200, ['access_token' => 'AT-2', 'expires_in' => 3600, 'refresh_token' => 'RT-2']);

        $this->assertSame('AT-2', $source->forceRefresh());
    }

    public function testRevokedRefreshMarksNeedsReconnect(): void
    {
        $source = $this->source(new OAuthTokens('AT-1', self::NOW + 60, 'RT-1'));
        $this->answer(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']);

        $error = $this->refreshFails($source);

        $drive = $this->records->find(1);
        $this->assertInstanceOf(SignInRequired::class, $error);
        $this->assertSame('Fake Cloud ended the sign-in. Sign in again.', $error->getMessage());
        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $drive->status());
        $this->assertSame('Fake Cloud ended the sign-in. Sign in again.', $drive->settings()['statusReason']);
        $this->assertNull($this->store->tokens(1));
    }

    public function testFailedRefreshKeepsTheDrive(): void
    {
        $source = $this->source(new OAuthTokens('AT-1', self::NOW + 60, 'RT-1'));
        $this->answer(503, ['error' => 'temporarily_unavailable']);

        $error = $this->refreshFails($source);

        $this->assertNotInstanceOf(SignInRequired::class, $error);
        $this->assertSame('Fake Cloud did not answer the token refresh. Try again in a moment.', $error->getMessage());
        $this->assertSame(DriveStatus::CONNECTED, $this->records->find(1)->status());
        $this->assertEquals(new OAuthTokens('AT-1', self::NOW + 60, 'RT-1'), $this->store->tokens(1));
    }

    public function testTokensNeverAppearInExceptionMessages(): void
    {
        $source = $this->source(new OAuthTokens('AT-SECRET', self::NOW + 60, 'RT-SECRET'));
        $this->answer(400, ['error' => 'invalid_request', 'error_description' => 'bad RT-SECRET AT-SECRET CS']);

        $message = $this->refreshFails($source)->getMessage();

        $this->assertStringNotContainsString('SECRET', $message);
        $this->assertStringNotContainsString('CS', $message);
    }

    public function testDriveWithoutTokensAsksForSignIn(): void
    {
        $this->drive();
        $source = new DriveTokenSource(1, $this->store, new OAuthClient($this->service->oauth(), $this->http, 'Fake Cloud'), $this->clock());

        $this->expectException(SignInRequired::class);
        $this->expectExceptionMessage('Sign in to finish connecting this drive.');

        $source->accessToken();
    }

    private function source(OAuthTokens $tokens): DriveTokenSource
    {
        $drive = $this->drive($tokens->toSecrets());
        $this->records->save($drive->withStatus(DriveStatus::CONNECTED));

        return new DriveTokenSource($drive->id(), $this->store, new OAuthClient($this->service->oauth(), $this->http, 'Fake Cloud'), $this->clock());
    }

    private function refreshFails(DriveTokenSource $source): StorageException
    {
        try {
            $source->accessToken();
        } catch (StorageException $e) {
            return $e;
        }

        $this->fail('The refresh did not fail.');
    }
}
