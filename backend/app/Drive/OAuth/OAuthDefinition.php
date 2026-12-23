<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\HttpResponse;

/**
 * How a service signs in: its URLs, scopes, PKCE and extra parameters; a service overrides a method only for what data cannot say.
 */
class OAuthDefinition
{
    private string $authorizeUrl;

    private string $tokenUrl;

    private ?string $revokeUrl;

    /**
     * @var string[]
     */
    private array $scopes;

    private string $scopeSeparator;

    private bool $pkce;

    private array $extraParams;

    /**
     * Keeps the sign-in data; URLs may hold {setting} placeholders, filled from the drive's settings.
     */
    public function __construct(string $authorizeUrl, string $tokenUrl, ?string $revokeUrl, array $scopes, string $scopeSeparator, bool $pkce, array $extraParams = [])
    {
        $this->authorizeUrl   = $authorizeUrl;
        $this->tokenUrl       = $tokenUrl;
        $this->revokeUrl      = $revokeUrl;
        $this->scopes         = $scopes;
        $this->scopeSeparator = $scopeSeparator;
        $this->pkce           = $pkce;
        $this->extraParams    = $extraParams;
    }

    /**
     * Returns the URL the admin's browser goes to for the sign-in, without its query.
     */
    public function authorizeUrl(array $settings): string
    {
        return self::fill($this->authorizeUrl, $settings);
    }

    /**
     * Returns the token URL; $callback is the sign-in callback's query, empty on a refresh.
     */
    public function tokenUrl(array $settings, array $callback): string
    {
        return self::fill($this->tokenUrl, $settings);
    }

    /**
     * Returns the URL that ends a sign-in, or null when the service has none.
     */
    public function revokeUrl(array $settings): ?string
    {
        return $this->revokeUrl === null ? null : self::fill($this->revokeUrl, $settings);
    }

    /**
     * Tells whether the revoke URL takes the token in its query instead of a form body.
     */
    public function revokesInQuery(): bool
    {
        return false;
    }

    /**
     * Tells whether the revoke URL ends the sign-in of the access token that authorizes the call, instead of taking the refresh token.
     */
    public function revokesAccessToken(): bool
    {
        return false;
    }

    /**
     * Returns the scopes as the service wants them in the sign-in URL.
     */
    public function scope(): string
    {
        return implode($this->scopeSeparator, $this->scopes);
    }

    /**
     * Tells whether the sign-in uses PKCE (S256).
     */
    public function pkce(): bool
    {
        return $this->pkce;
    }

    /**
     * Returns the service's extra sign-in URL parameters.
     */
    public function extraParams(): array
    {
        return $this->extraParams;
    }

    /**
     * Returns settings to save from the first token answer and the callback query (such as API hosts); none by default.
     */
    public function apiSettings(array $answer, array $callback): array
    {
        return [];
    }

    /**
     * Tells whether a refresh answer means the sign-in has ended (revoked or expired refresh token).
     */
    public function isRevokedAnswer(HttpResponse $response): bool
    {
        $answer = json_decode($response->body(), true);

        return \in_array($response->status(), [400, 401], true) && \is_array($answer) && ($answer['error'] ?? '') === 'invalid_grant';
    }

    /**
     * Returns the message for an ended sign-in, shown on the Drives screen.
     */
    public function revokedMessage(string $label): string
    {
        return \sprintf('%s ended the sign-in. Sign in again.', $label);
    }

    /**
     * Replaces {name} placeholders with the URL-encoded settings of the same name.
     */
    protected static function fill(string $url, array $settings): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => rawurlencode((string) ($settings[$m[1]] ?? '')), $url);
    }
}
