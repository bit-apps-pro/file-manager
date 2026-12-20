<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\OAuth;

use BitApps\FM\Drive\OAuth\OAuthTokens;
use PHPUnit\Framework\TestCase;

/**
 * The tokens of a signed-in drive, as kept in its sealed secrets.
 *
 * @internal
 *
 * @coversNothing
 */
final class OAuthTokensTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testRoundTripThroughSecrets(): void
    {
        $tokens = new OAuthTokens('AT-1', 1000, 'RT-1');

        $this->assertEquals($tokens, OAuthTokens::fromSecrets(['clientSecret' => 'CS'] + $tokens->toSecrets()));
        $this->assertSame(['accessToken' => 'AT-1', 'expiresAt' => 1000, 'refreshToken' => 'RT-1'], $tokens->toSecrets());
    }

    public function testNoRefreshTokenMeansNoTokens(): void
    {
        $this->assertNull(OAuthTokens::fromSecrets(['clientSecret' => 'CS']));
        $this->assertNull(OAuthTokens::fromSecrets(['refreshToken' => '']));
    }

    public function testExpiresWithin(): void
    {
        $tokens = new OAuthTokens('AT', 1000, 'RT');

        $this->assertTrue($tokens->expiresWithin(120, 900));
        $this->assertFalse($tokens->expiresWithin(120, 800));
    }

    public function testRefreshedKeepsTheOldRefreshTokenWhenNoneIsGiven(): void
    {
        $tokens = (new OAuthTokens('AT', 1000, 'RT'))->withRefreshed('AT-2', 5000, null);

        $this->assertSame(['accessToken' => 'AT-2', 'expiresAt' => 5000, 'refreshToken' => 'RT'], $tokens->toSecrets());
        $this->assertSame('RT-2', (new OAuthTokens('AT', 1000, 'RT'))->withRefreshed('AT-2', 5000, 'RT-2')->refreshToken());
    }

    public function testKeyNamesAreTheTokenSecrets(): void
    {
        $this->assertSame(['accessToken', 'expiresAt', 'refreshToken'], OAuthTokens::SECRET_KEYS);
    }
}
