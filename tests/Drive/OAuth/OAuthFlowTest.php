<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\OAuth;

use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\OAuth\Base64Url;
use BitApps\FM\Drive\OAuth\OAuthError;
use BitApps\FM\Drive\OAuth\OAuthFlow;
use BitApps\FM\Drive\OAuth\OAuthState;
use BitApps\FM\Drive\OAuth\OAuthTokens;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use BitApps\FM\Tests\Drive\FakeOAuthService;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/OAuthTestCase.php';

/**
 * Starting a sign-in and finishing it on the callback.
 *
 * @internal
 *
 * @coversNothing
 */
final class OAuthFlowTest extends OAuthTestCase
{
    private const REDIRECT = 'https://site.test/wp-admin/admin-post.php';

    private const TOKEN_ANSWER = ['access_token' => 'AT-NEW', 'expires_in' => 3600, 'refresh_token' => 'RT-NEW', 'token_type' => 'Bearer'];

    public function testStartUrlHasStatePkceAndRedirect(): void
    {
        $this->service->pkce = true;

        $url = $this->flow()->start($this->drive()->id(), 9);

        [$base, $query] = explode('?', $url, 2);
        parse_str($query, $params);
        $this->assertSame('https://auth.example.com/common/authorize', $base);
        $this->assertSame('code', $params['response_type']);
        $this->assertSame('CID', $params['client_id']);
        $this->assertSame(self::REDIRECT, $params['redirect_uri']);
        $this->assertSame('files offline', $params['scope']);
        $this->assertSame('consent', $params['prompt']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertStringStartsWith('bfm1.', $params['state']);

        $saved = (new OAuthState($this->clock()))->take($params['state'], 9);
        $this->assertSame($params['code_challenge'], Base64Url::encode(hash('sha256', $saved['verifier'], true)));
    }

    public function testStartWithoutPkceSendsNoChallenge(): void
    {
        parse_str((string) parse_url($this->flow()->start($this->drive()->id(), 9), PHP_URL_QUERY), $params);

        $this->assertArrayNotHasKey('code_challenge', $params);
    }

    public function testFinishExchangesTheCodeAndSavesTokens(): void
    {
        $drive = $this->drive();
        $state = $this->stateOf($this->flow()->start($drive->id(), 9));
        $this->answer(200, self::TOKEN_ANSWER);

        $id = $this->flow()->finish(['state' => $state, 'code' => 'C0DE'], 9);

        $request = $this->lastRequest();
        $this->assertSame($drive->id(), $id);
        $this->assertSame('POST', $request->method());
        $this->assertSame('https://auth.example.com/common/token', $request->url());
        $this->assertSame(
            ['grant_type' => 'authorization_code', 'code' => 'C0DE', 'redirect_uri' => self::REDIRECT, 'client_id' => 'CID', 'client_secret' => 'CS'],
            $this->formOf($request)
        );
        $this->assertEquals(new OAuthTokens('AT-NEW', self::NOW + 3600, 'RT-NEW'), $this->store->tokens($id));
        $this->assertSame(DriveStatus::CONNECTED, $this->records->find($id)->status());
        $this->assertNotNull($this->service->lastContext->tokens());
    }

    public function testFinishSendsTheVerifierWhenPkceIsOn(): void
    {
        $this->service->pkce = true;
        $state               = $this->stateOf($this->flow()->start($this->drive()->id(), 9));
        $this->answer(200, self::TOKEN_ANSWER);

        $this->flow()->finish(['state' => $state, 'code' => 'C0DE'], 9);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $this->formOf($this->lastRequest())['code_verifier']);
    }

    public function testFinishClearsTheOldReason(): void
    {
        $drive = $this->drive(['refreshToken' => 'RT-OLD']);
        $this->store->markNeedsReconnect($drive->id(), 'Cloud ended the sign-in. Sign in again.');
        $state = $this->stateOf($this->flow()->start($drive->id(), 9));
        $this->answer(200, self::TOKEN_ANSWER);

        $this->flow()->finish(['state' => $state, 'code' => 'C0DE'], 9);

        $this->assertArrayNotHasKey('statusReason', $this->records->find($drive->id())->settings());
    }

    public function testFailingTestAfterSignInSetsError(): void
    {
        $state                    = $this->stateOf($this->flow()->start($this->drive()->id(), 9));
        $this->service->onStorage = static function (): void {
            throw new StorageException('The drive did not answer.');
        };
        $this->answer(200, self::TOKEN_ANSWER);

        $id = $this->flow()->finish(['state' => $state, 'code' => 'C0DE'], 9);

        $this->assertSame(DriveStatus::ERROR, $this->records->find($id)->status());
        $this->assertSame([self::driveRow('drive.connect', FakeOAuthService::KEY, 'Cloud', [DriveStatus::TEST_FAILED_NOTE])], $this->activity);
    }

    public function testBadStateSavesNothing(): void
    {
        $drive = $this->drive();
        $this->flow()->start($drive->id(), 9);

        $error = $this->finishFails(['state' => 'bfm1.' . str_repeat('A', 43), 'code' => 'C0DE']);

        $this->assertSame(OAuthError::BAD_STATE, $error->reason());
        $this->assertSame('The sign-in link is old or was already used. Start the sign-in again.', $error->getMessage());
        $this->assertSame([], $this->http->sent());
    }

    public function testStateOfAnotherUserIsRefused(): void
    {
        $state = $this->stateOf($this->flow()->start($this->drive()->id(), 9));

        $this->assertSame(OAuthError::BAD_STATE, $this->finishFails(['state' => $state, 'code' => 'C0DE'], 8)->reason());
    }

    public function testStateOfADeletedDriveIsRefused(): void
    {
        $drive = $this->drive();
        $state = $this->stateOf($this->flow()->start($drive->id(), 9));
        $this->records->delete($drive->id());

        $this->assertSame(OAuthError::BAD_STATE, $this->finishFails(['state' => $state, 'code' => 'C0DE'])->reason());
        $this->assertSame([], $this->http->sent());
    }

    public function testDeniedSignInIsReported(): void
    {
        $state = $this->stateOf($this->flow()->start($this->drive()->id(), 9));

        $error = $this->finishFails(['state' => $state, 'error' => 'access_denied']);

        $this->assertSame(OAuthError::DENIED, $error->reason());
        $this->assertSame([], $this->http->sent());
    }

    #[DataProvider('refusals')]
    public function testOtherSignInErrorsAreReportedAsRefused(string $code): void
    {
        $state = $this->stateOf($this->flow()->start($this->drive()->id(), 9));

        $error = $this->finishFails(['state' => $state, 'error' => $code]);

        $this->assertSame(OAuthError::REFUSED, $error->reason());
        $this->assertSame("Fake Cloud refused the sign-in. Check the app's settings, then sign in again.", $error->getMessage());
        $this->assertSame([], $this->http->sent());
    }

    public static function refusals(): array
    {
        return [['unauthorized_client'], ['invalid_request'], ['server_error']];
    }

    public function testAFinishedSignInIsLogged(): void
    {
        $state = $this->stateOf($this->flow()->start($this->drive()->id(), 9));
        $this->answer(200, self::TOKEN_ANSWER);

        $this->flow()->finish(['state' => $state, 'code' => 'C0DE'], 9);

        $this->assertSame([self::driveRow('drive.connect', FakeOAuthService::KEY, 'Cloud')], $this->activity);
    }

    public function testAFailedSignInIsLoggedWithoutTheAnswer(): void
    {
        $state = $this->stateOf($this->flow()->start($this->drive()->id(), 9));
        $this->answer(400, ['error' => 'invalid_client', 'error_description' => 'RT-LEAK']);

        $message = $this->finishFails(['state' => $state, 'code' => 'C0DE'])->getMessage();

        $this->assertSame([self::driveRow('drive.connect_failed', FakeOAuthService::KEY, 'Cloud', [$message])], $this->activity);
        $this->assertStringNotContainsString('RT-LEAK', (string) json_encode($this->activity));
    }

    public function testASignInThatCannotBeSavedIsLogged(): void
    {
        $id    = $this->drive()->id();
        $state = $this->stateOf($this->flow()->start($id, 9));
        $this->records->save($this->records->find($id)->withSecrets('sealed with another site key'));

        try {
            $this->flow()->finish(['state' => $state, 'code' => 'C0DE'], 9);
            $this->fail('The sign-in was saved.');
        } catch (SecretUnreadable $e) {
            $this->assertSame([self::driveRow('drive.connect_failed', FakeOAuthService::KEY, 'Cloud', ['The sign-in could not be saved.'])], $this->activity);
        }
    }

    public function testABadStateIsNotLogged(): void
    {
        $this->finishFails(['state' => 'bfm1.' . str_repeat('A', 43), 'code' => 'C0DE']);

        $this->assertSame([], $this->activity);
    }

    public function testFailedExchangeHidesTheAnswer(): void
    {
        $drive = $this->drive();
        $state = $this->stateOf($this->flow()->start($drive->id(), 9));
        $this->answer(400, ['error' => 'invalid_client', 'error_description' => 'secret CS leaked RT-LEAK']);

        $error = $this->finishFails(['state' => $state, 'code' => 'C0DE']);

        $this->assertSame(OAuthError::EXCHANGE_FAILED, $error->reason());
        $this->assertStringNotContainsString('RT-LEAK', $error->getMessage());
        $this->assertStringNotContainsString('CS', $error->getMessage());
        $this->assertNull($this->store->tokens($drive->id()));
    }

    public function testAnswerWithoutRefreshTokenFails(): void
    {
        $state = $this->stateOf($this->flow()->start($this->drive()->id(), 9));
        $this->answer(200, ['access_token' => 'AT', 'expires_in' => 3600]);

        $this->assertSame(OAuthError::EXCHANGE_FAILED, $this->finishFails(['state' => $state, 'code' => 'C0DE'])->reason());
    }

    private function flow(): OAuthFlow
    {
        return new OAuthFlow($this->factory(), $this->store, new OAuthState($this->clock()), $this->http, self::REDIRECT, $this->clock(), $this->activityLog());
    }

    private function stateOf(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        return $params['state'];
    }

    private function finishFails(array $query, int $userId = 9): OAuthError
    {
        try {
            $this->flow()->finish($query, $userId);
        } catch (OAuthError $e) {
            return $e;
        }

        $this->fail('The sign-in was not refused.');
    }
}
