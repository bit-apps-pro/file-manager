<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\OAuth;

use BitApps\FM\Drive\OAuth\OAuthState;

require_once __DIR__ . '/OAuthTestCase.php';

/**
 * The one-use, per-user, short-lived sign-in state.
 *
 * @internal
 *
 * @coversNothing
 */
final class OAuthStateTest extends OAuthTestCase
{
    public function testStateIsOneUseAndBoundToTheUser(): void
    {
        $states = new OAuthState($this->clock());
        $state  = $states->create(9, 5, 'VERIFIER');

        $this->assertMatchesRegularExpression('/^bfm1\.[A-Za-z0-9_-]{43}$/', $state);
        $this->assertSame(['driveId' => 5, 'verifier' => 'VERIFIER'], $states->take($state, 9));
        $this->assertNull($states->take($state, 9));

        $other = $states->create(9, 5, null);
        $this->assertNull($states->take($other, 8));
        $this->assertNull($states->take($other, 9));
    }

    public function testExpiredStateIsRefused(): void
    {
        $states = new OAuthState($this->clock());
        $state  = $states->create(9, 5, null);

        $this->now += 601;

        $this->assertNull($states->take($state, 9));
    }

    public function testStateIsStoredUnderItsHashOnly(): void
    {
        $state = (new OAuthState($this->clock()))->create(9, 5, null);

        $this->assertSame(['bitapps_fm_oauth_' . hash('sha256', $state)], array_keys($this->transients));
        $this->assertStringNotContainsString(substr($state, 5), (string) json_encode($this->transients));
    }

    public function testOnlyThePluginStateIsOurs(): void
    {
        $this->assertTrue(OAuthState::isOurs('bfm1.abc'));
        $this->assertFalse(OAuthState::isOurs('other'));
        $this->assertNull((new OAuthState($this->clock()))->take('bfm1.short', 9));
    }
}
