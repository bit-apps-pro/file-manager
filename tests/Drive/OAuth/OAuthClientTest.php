<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\OAuth;

use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\OAuth\OAuthClient;
use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../FakeHttpTransport.php';

/**
 * Ending a sign-in: with the refresh token, or with a new access token for services that want one.
 *
 * @internal
 *
 * @coversNothing
 */
final class OAuthClientTest extends TestCase
{
    private const SECRETS = ['clientSecret' => 'CS', 'accessToken' => 'AT-old', 'expiresAt' => 1, 'refreshToken' => 'RT'];

    private FakeHttpTransport $http;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http = new FakeHttpTransport();
    }

    public function testRevokeSendsTheRefreshTokenByDefault(): void
    {
        $this->http->queue(new HttpResponse(200, [], ''));

        $this->client(false)->revoke(['clientId' => 'CID'], self::SECRETS);

        $sent = $this->http->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('https://api.example.com/revoke', $sent[0]->url());
        $this->assertSame('token=RT', $sent[0]->body());
    }

    public function testRevokeWithAccessTokenRefreshesFirst(): void
    {
        $this->http->queue(new HttpResponse(200, [], '{"access_token":"AT-new","expires_in":14400}'));
        $this->http->queue(new HttpResponse(200, [], ''));

        $this->client(true)->revoke(['clientId' => 'CID'], self::SECRETS);

        [$refresh, $revoke] = $this->http->sent();
        parse_str($refresh->body(), $form);
        $this->assertSame('https://api.example.com/token', $refresh->url());
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'RT', 'client_id' => 'CID', 'client_secret' => 'CS'], $form);
        $this->assertSame('POST', $revoke->method());
        $this->assertSame('https://api.example.com/revoke', $revoke->url());
        $this->assertSame('Bearer AT-new', $revoke->headers()['authorization']);
        $this->assertSame('application/json', $revoke->headers()['content-type']);
        $this->assertSame('null', $revoke->body());
    }

    public function testEndedSignInNeedsNoRevoke(): void
    {
        $this->http->queue(new HttpResponse(400, [], '{"error":"invalid_grant"}'));

        try {
            $this->client(true)->revoke(['clientId' => 'CID'], self::SECRETS);
            $this->fail('An ended sign-in must be reported.');
        } catch (SignInRequired $e) {
            $this->assertCount(1, $this->http->sent());
        }
    }

    private function client(bool $revokesAccessToken): OAuthClient
    {
        $oauth = new class ($revokesAccessToken) extends OAuthDefinition {
            private bool $withAccessToken;

            public function __construct(bool $withAccessToken)
            {
                parent::__construct('https://example.com/authorize', 'https://api.example.com/token', 'https://api.example.com/revoke', ['files'], ' ', false);
                $this->withAccessToken = $withAccessToken;
            }

            public function revokesAccessToken(): bool
            {
                return $this->withAccessToken;
            }
        };

        return new OAuthClient($oauth, $this->http, 'Example');
    }
}
