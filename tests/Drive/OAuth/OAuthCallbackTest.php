<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\OAuth;

use BitApps\FM\Drive\DriveManager;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\OAuth\OAuthCallback;
use BitApps\FM\Drive\OAuth\OAuthFlow;
use BitApps\FM\Drive\OAuth\OAuthState;
use BitApps\FM\Http\Controllers\DriveController;
use BitApps\FM\Http\Requests\Drives\DriveConnectRequest;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use ReflectionClass;
use WP_Mock;

require_once __DIR__ . '/OAuthTestCase.php';

/**
 * The sign-in route and the callback that the service sends the admin back to.
 *
 * @internal
 *
 * @coversNothing
 */
final class OAuthCallbackTest extends OAuthTestCase
{
    private const SCREEN = 'https://site.test/wp-admin/admin.php?page=file-manager#/drives';

    private const TOKEN_ANSWER = ['access_token' => 'AT', 'expires_in' => 3600, 'refresh_token' => 'RT'];

    protected function tearDown(): void
    {
        Response::reset();
        $_GET = [];
        parent::tearDown();
    }

    public function testCallbackRedirectsWithOkAndDriveId(): void
    {
        $id    = $this->drive()->id();
        $state = $this->startSignIn($id);
        $this->answer(200, self::TOKEN_ANSWER);

        $url = $this->signInCallback()->redirectFor(['state' => $state, 'code' => 'C0DE'], 9, true);

        $this->assertSame(self::SCREEN . '?signin=ok&drive=' . $id, $url);
        $this->assertNotNull($this->store->tokens($id));
    }

    public function testCallbackWithStateOfAnotherUserSavesNothing(): void
    {
        $id    = $this->drive()->id();
        $state = $this->startSignIn($id);

        $url = $this->signInCallback()->redirectFor(['state' => $state, 'code' => 'C0DE'], 8, true);

        $this->assertSame(self::SCREEN . '?signin=bad_state', $url);
        $this->assertNull($this->store->tokens($id));
        $this->assertSame([], $this->http->sent());
    }

    public function testCallbackForDeletedDriveSavesNothing(): void
    {
        $id    = $this->drive()->id();
        $state = $this->startSignIn($id);
        $this->records->delete($id);

        $this->assertSame(self::SCREEN . '?signin=bad_state', $this->signInCallback()->redirectFor(['state' => $state, 'code' => 'C0DE'], 9, true));
        $this->assertSame([], $this->http->sent());
    }

    public function testCallbackRedirectsWithDeniedWhenTheUserSaidNo(): void
    {
        $state = $this->startSignIn($this->drive()->id());

        $this->assertSame(self::SCREEN . '?signin=denied', $this->signInCallback()->redirectFor(['state' => $state, 'error' => 'access_denied'], 9, true));
    }

    public function testCallbackThatCannotSaveShowsAMessage(): void
    {
        $id    = $this->drive()->id();
        $state = $this->startSignIn($id);
        $this->records->save($this->records->find($id)->withSecrets('sealed with another site key'));

        $this->assertSame(self::SCREEN . '?signin=failed', $this->signInCallback()->redirectFor(['state' => $state, 'code' => 'C0DE'], 9, true));
    }

    public function testCallbackNeedsTheDriveManager(): void
    {
        $id    = $this->drive()->id();
        $state = $this->startSignIn($id);

        $this->assertSame(self::SCREEN . '?signin=forbidden', $this->signInCallback()->redirectFor(['state' => $state, 'code' => 'C0DE'], 9, false));
        $this->assertNull($this->store->tokens($id));
    }

    public function testCallbackIgnoresOtherStates(): void
    {
        WP_Mock::userFunction('wp_unslash', ['return_arg' => 0]);
        WP_Mock::userFunction('sanitize_text_field', ['return_arg' => 0]);
        WP_Mock::userFunction('wp_safe_redirect', ['times' => 0]);
        $_GET = ['state' => 'someone-else', 'code' => 'C0DE'];

        OAuthCallback::handleRequest();

        $this->assertSame([], $this->http->sent());
    }

    public function testCallbackKeepsOnlyKnownQueryFields(): void
    {
        WP_Mock::userFunction('wp_unslash', ['return_arg' => 0]);
        WP_Mock::userFunction('sanitize_text_field', ['return' => static fn ($value): string => trim((string) $value)]);

        $query = OAuthCallback::cleanQuery(['state' => ' bfm1.x ', 'code' => '4/0Ab', 'accounts-server' => 'https://accounts.zoho.eu', 'action' => 'x', 'other' => ['a']]);

        $this->assertSame(['state' => 'bfm1.x', 'code' => '4/0Ab', 'accounts-server' => 'https://accounts.zoho.eu'], $query);
    }

    public function testConnectReturnsTheSignInUrl(): void
    {
        WP_Mock::userFunction('get_current_user_id', ['return' => 9]);
        $id = $this->drive()->id();

        $this->controller()->connect($this->connectRequest($id));

        $url = Response::getData()['url'];
        $this->assertStringStartsWith('https://auth.example.com/common/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame(['driveId' => $id, 'verifier' => null], (new OAuthState($this->clock()))->take($params['state'], 9));
    }

    public function testConnectForAKeysDriveIsRefused(): void
    {
        WP_Mock::userFunction('get_current_user_id', ['return' => 9]);
        $id = $this->records->save(new DriveRecord(null, 'S3', 's3', DriveStatus::CONNECTED, [], '', self::ACCESS, 9))->id();

        $this->controller()->connect($this->connectRequest($id));

        $this->assertSame('This drive does not use a sign-in.', Response::getMessage());
    }

    private function startSignIn(int $id): string
    {
        parse_str((string) parse_url($this->flow()->start($id, 9), PHP_URL_QUERY), $params);

        return $params['state'];
    }

    private function flow(): OAuthFlow
    {
        return new OAuthFlow($this->factory(), $this->store, new OAuthState($this->clock()), $this->http, 'https://site.test/wp-admin/admin-post.php', $this->clock());
    }

    private function signInCallback(): OAuthCallback
    {
        return new OAuthCallback($this->flow(), self::SCREEN);
    }

    private function controller(): DriveController
    {
        return new DriveController(new DriveManager($this->records, $this->box, $this->factory(), static fn (): int => 9, $this->store), $this->flow());
    }

    private function connectRequest(int $id): DriveConnectRequest
    {
        $request     = (new ReflectionClass(DriveConnectRequest::class))->newInstanceWithoutConstructor();
        $request->id = $id;

        return $request;
    }
}
