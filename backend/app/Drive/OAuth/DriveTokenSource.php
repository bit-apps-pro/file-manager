<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\DriveTokenStore;

/**
 * Gives one drive's storage a valid access token; a refresh runs once under the drive's lock, and an ended sign-in marks the drive.
 */
final class DriveTokenSource implements TokenSource
{
    private const REFRESH_MARGIN_SECONDS = 120;

    private int $driveId;

    private DriveTokenStore $store;

    private OAuthClient $client;

    /**
     * @var callable(): int
     */
    private $clock;

    private ?OAuthTokens $tokens = null;

    /**
     * Uses the drive ID, the token store, the service's token client and a clock in Unix seconds.
     */
    public function __construct(int $driveId, DriveTokenStore $store, OAuthClient $client, callable $clock)
    {
        $this->driveId = $driveId;
        $this->store   = $store;
        $this->client  = $client;
        $this->clock   = $clock;
    }

    /**
     * Returns the access token, refreshing it first when it runs out within two minutes.
     */
    public function accessToken(): string
    {
        $this->tokens ??= $this->savedTokens();
        if ($this->tokens->expiresWithin(self::REFRESH_MARGIN_SECONDS, ($this->clock)())) {
            return $this->refresh($this->tokens);
        }

        return $this->tokens->accessToken();
    }

    /**
     * Refreshes the access token after the service refused it, and returns the new one.
     */
    public function forceRefresh(): string
    {
        return $this->refresh($this->tokens ?? $this->savedTokens());
    }

    /**
     * Under the lock, uses the tokens another request saved since $seen was read, or asks the service for new ones.
     */
    private function refresh(OAuthTokens $seen): string
    {
        $this->tokens = $this->store->withLock($this->driveId, function () use ($seen): OAuthTokens {
            $current = $this->savedTokens();
            if ($current->accessToken() !== $seen->accessToken() && !$current->expiresWithin(self::REFRESH_MARGIN_SECONDS, ($this->clock)())) {
                return $current;
            }

            return $this->renew($current);
        });

        return $this->tokens->accessToken();
    }

    /**
     * Asks the service for a new access token and saves it; an ended sign-in marks the drive and throws SignInRequired.
     */
    private function renew(OAuthTokens $current): OAuthTokens
    {
        $drive = $this->store->find($this->driveId);

        try {
            $answer = $this->client->refresh($drive->settings(), $this->store->open($drive));
        } catch (SignInRequired $e) {
            $this->store->markNeedsReconnect($this->driveId, $e->getMessage());

            throw $e;
        }

        $tokens = OAuthTokens::fromAnswer($answer, ($this->clock)(), $current);
        $this->store->saveTokens($this->driveId, $tokens);

        return $tokens;
    }

    /**
     * Returns the drive's saved tokens, or throws SignInRequired when it has none.
     */
    private function savedTokens(): OAuthTokens
    {
        return $this->store->tokens($this->driveId) ?? throw new SignInRequired(SignInRequired::NOT_SIGNED_IN);
    }
}
