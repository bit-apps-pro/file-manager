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

    public function testAnswerWithoutRefreshTokenKeepsTheOldOne(): void
    {
        $old = new OAuthTokens('AT', 1000, 'RT');

        $this->assertEquals(new OAuthTokens('AT-2', 4600, 'RT'), OAuthTokens::fromAnswer(['access_token' => 'AT-2', 'expires_in' => 3600], 1000, $old));
        $this->assertEquals(new OAuthTokens('AT-2', 4600, 'RT-2'), OAuthTokens::fromAnswer(['access_token' => 'AT-2', 'expires_in' => 3600, 'refresh_token' => 'RT-2'], 1000, $old));
        $this->assertEquals(new OAuthTokens('AT-2', 4600, 'RT'), OAuthTokens::fromAnswer(['access_token' => 'AT-2', 'refresh_token' => ''], 1000, $old));
    }

    public function testKeyNamesAreTheTokenSecrets(): void
    {
        $this->assertSame(['accessToken', 'expiresAt', 'refreshToken'], OAuthTokens::SECRET_KEYS);
    }
}
