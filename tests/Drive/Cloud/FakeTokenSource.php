<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud;

use BitApps\FM\Drive\OAuth\TokenSource;

/**
 * A token source that hands out AT-1, then AT-2 after each forced refresh, for tests.
 */
final class FakeTokenSource implements TokenSource
{
    public int $refreshes = 0;

    /**
     * Returns the current token.
     */
    public function accessToken(): string
    {
        return 'AT-' . ($this->refreshes + 1);
    }

    /**
     * Moves to the next token.
     */
    public function forceRefresh(): string
    {
        ++$this->refreshes;

        return $this->accessToken();
    }
}
