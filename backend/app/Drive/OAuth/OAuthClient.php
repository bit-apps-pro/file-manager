<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\StorageException;

/**
 * Talks to a service's sign-in URLs: code exchange, refresh and revoke. Errors never carry the answer body, which may hold tokens.
 */
final class OAuthClient
{
    private const TIMEOUT_SECONDS = 20;

    private OAuthDefinition $oauth;

    private HttpTransport $http;

    private string $label;

    /**
     * Uses the service's sign-in definition, the HTTP transport and the service label for messages.
     */
    public function __construct(OAuthDefinition $oauth, HttpTransport $http, string $label)
    {
        $this->oauth = $oauth;
        $this->http  = $http;
        $this->label = $label;
    }

    /**
     * Exchanges a callback's code for tokens; throws OAuthError when the service refuses or sends no refresh token.
     */
    public function exchange(array $settings, array $secrets, string $code, string $redirectUrl, ?string $verifier, array $callback): array
    {
        $params = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUrl] + self::clientParams($settings, $secrets);
        if ($verifier !== null) {
            $params['code_verifier'] = $verifier;
        }

        try {
            $answer = self::tokenAnswer($this->post($this->oauth->tokenUrl($settings, $callback), $params));
        } catch (StorageException $e) {
            throw new OAuthError(OAuthError::EXCHANGE_FAILED, $e->getMessage(), $e);
        }

        if ($answer === null || !\is_string($answer['refresh_token'] ?? null) || $answer['refresh_token'] === '') {
            throw new OAuthError(OAuthError::EXCHANGE_FAILED, \sprintf('%s did not accept the sign-in. Check the client ID, client secret and redirect URL, then sign in again.', $this->label));
        }

        return $answer;
    }

    /**
     * Refreshes the access token; throws SignInRequired when the sign-in has ended, StorageException on other failures.
     */
    public function refresh(array $settings, array $secrets): array
    {
        $params   = ['grant_type' => 'refresh_token', 'refresh_token' => (string) ($secrets['refreshToken'] ?? '')] + self::clientParams($settings, $secrets);
        $response = $this->post($this->oauth->tokenUrl($settings, []), $params);
        if ($this->oauth->isRevokedAnswer($response)) {
            throw new SignInRequired($this->oauth->revokedMessage($this->label));
        }

        return self::tokenAnswer($response)
            ?? throw new StorageException(\sprintf('%s did not answer the token refresh. Try again in a moment.', $this->label));
    }

    /**
     * Ends the sign-in where the service has a revoke URL; throws SignInRequired when it has ended already, StorageException when the service refuses.
     */
    public function revoke(array $settings, array $secrets): void
    {
        $url = $this->oauth->revokeUrl($settings);
        if ($url === null) {
            return;
        }

        $response = $this->oauth->revokesAccessToken()
            ? $this->revokeAccessToken($url, (string) $this->refresh($settings, $secrets)['access_token'])
            : $this->revokeRefreshToken($url, (string) ($secrets['refreshToken'] ?? ''));
        if (!$response->isOk()) {
            throw new StorageException(\sprintf('%s did not end the sign-in.', $this->label));
        }
    }

    /**
     * Sends the refresh token to the revoke URL, in the query or in a form body.
     */
    private function revokeRefreshToken(string $url, string $refreshToken): HttpResponse
    {
        return $this->oauth->revokesInQuery()
            ? $this->post($url . '?' . http_build_query(['token' => $refreshToken], '', '&', PHP_QUERY_RFC3986), [])
            : $this->post($url, ['token' => $refreshToken]);
    }

    /**
     * Calls the revoke URL with the access token as authorization and an empty JSON argument.
     */
    private function revokeAccessToken(string $url, string $accessToken): HttpResponse
    {
        $headers = ['Authorization' => 'Bearer ' . $accessToken, 'Content-Type' => 'application/json'];

        return $this->http->send(new HttpRequest('POST', $url, $headers, 'null', null, self::TIMEOUT_SECONDS));
    }

    /**
     * Returns the client ID and secret as token request fields.
     */
    private static function clientParams(array $settings, array $secrets): array
    {
        return ['client_id' => (string) ($settings['clientId'] ?? ''), 'client_secret' => (string) ($secrets['clientSecret'] ?? '')];
    }

    /**
     * Returns the decoded answer when it holds an access token, else null.
     */
    private static function tokenAnswer(HttpResponse $response): ?array
    {
        $answer = json_decode($response->body(), true);
        if (!$response->isOk() || !\is_array($answer) || !\is_string($answer['access_token'] ?? null) || $answer['access_token'] === '') {
            return null;
        }

        return $answer;
    }

    /**
     * Sends a form POST to a token URL.
     */
    private function post(string $url, array $params): HttpResponse
    {
        $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'];

        return $this->http->send(new HttpRequest('POST', $url, $headers, http_build_query($params, '', '&'), null, self::TIMEOUT_SECONDS));
    }
}
