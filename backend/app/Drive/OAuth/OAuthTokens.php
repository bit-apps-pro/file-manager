<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

/**
 * The tokens of a signed-in drive: a short-lived access token and the refresh token that renews it.
 */
final class OAuthTokens
{
    public const SECRET_KEYS = ['accessToken', 'expiresAt', 'refreshToken'];

    private string $accessToken;

    private int $expiresAt;

    private string $refreshToken;

    /**
     * Uses the access token, its expiry time (Unix seconds) and the refresh token.
     */
    public function __construct(string $accessToken, int $expiresAt, string $refreshToken)
    {
        $this->accessToken  = $accessToken;
        $this->expiresAt    = $expiresAt;
        $this->refreshToken = $refreshToken;
    }

    /**
     * Reads the tokens from a drive's opened secrets; null when the drive was never signed in.
     */
    public static function fromSecrets(array $secrets): ?self
    {
        $refreshToken = (string) ($secrets['refreshToken'] ?? '');
        if ($refreshToken === '') {
            return null;
        }

        return new self((string) ($secrets['accessToken'] ?? ''), (int) ($secrets['expiresAt'] ?? 0), $refreshToken);
    }

    /**
     * Returns the tokens as secret fields, to merge into a drive's secrets.
     */
    public function toSecrets(): array
    {
        return ['accessToken' => $this->accessToken, 'expiresAt' => $this->expiresAt, 'refreshToken' => $this->refreshToken];
    }

    /**
     * Returns the access token.
     */
    public function accessToken(): string
    {
        return $this->accessToken;
    }

    /**
     * Returns the refresh token.
     */
    public function refreshToken(): string
    {
        return $this->refreshToken;
    }

    /**
     * Tells whether the access token runs out within $seconds of $now.
     */
    public function expiresWithin(int $seconds, int $now): bool
    {
        return $this->expiresAt - $now <= $seconds;
    }

    /**
     * Returns the tokens after a refresh; the old refresh token stays when the service sent no new one.
     */
    public function withRefreshed(string $accessToken, int $expiresAt, ?string $newRefreshToken): self
    {
        return new self($accessToken, $expiresAt, $newRefreshToken ?? $this->refreshToken);
    }
}
