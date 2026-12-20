<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

/**
 * The tokens of a signed-in drive: a short-lived access token and the refresh token that renews it.
 */
final class OAuthTokens
{
    public const SECRET_KEYS = ['accessToken', 'expiresAt', 'refreshToken'];

    private const DEFAULT_LIFETIME_SECONDS = 3600;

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
     * Reads a token answer (access_token, expires_in, refresh_token); the refresh token of $previous stays when the answer has none.
     */
    public static function fromAnswer(array $answer, int $now, ?self $previous = null): self
    {
        $refreshToken = \is_string($answer['refresh_token'] ?? null) && $answer['refresh_token'] !== ''
            ? $answer['refresh_token']
            : ($previous === null ? '' : $previous->refreshToken);

        return new self((string) $answer['access_token'], $now + (int) ($answer['expires_in'] ?? self::DEFAULT_LIFETIME_SECONDS), $refreshToken);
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
}
