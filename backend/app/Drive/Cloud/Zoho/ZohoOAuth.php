<?php

namespace BitApps\FM\Drive\Cloud\Zoho;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\OAuth\OAuthError;

/**
 * Zoho's sign-in: it starts at the chosen data center, and the account's own data center (from the callback) decides the hosts.
 */
final class ZohoOAuth extends OAuthDefinition
{
    /**
     * WorkDrive scopes; the download host also checks ZohoFiles.files.READ.
     */
    private const SCOPES = [
        'WorkDrive.files.READ',
        'ZohoFiles.files.READ',
        'WorkDrive.files.CREATE',
        'WorkDrive.files.UPDATE',
        'WorkDrive.teamfolders.READ',
        'WorkDrive.team.READ',
        'WorkDrive.users.READ',
    ];

    private const REVOKED = 'invalid_code';

    /**
     * Sets Zoho's comma-separated scopes and offline access; the URLs come from the data center.
     */
    public function __construct()
    {
        parent::__construct('', '', null, self::SCOPES, ',', false, ['access_type' => 'offline', 'prompt' => 'consent']);
    }

    /**
     * Returns the sign-in URL of the data center the admin picked.
     */
    public function authorizeUrl(array $settings): string
    {
        return 'https://' . ZohoHosts::accountsHost((string) ($settings['dataCenter'] ?? '')) . '/oauth/v2/auth';
    }

    /**
     * Returns the token URL: on the callback, at the account's accounts server (only a listed one); on a refresh, at the saved one.
     */
    public function tokenUrl(array $settings, array $callback): string
    {
        $host = $callback === [] ? self::savedAccountsHost($settings) : ZohoHosts::accountsHost(self::callbackDataCenter($callback));

        return 'https://' . $host . '/oauth/v2/token';
    }

    /**
     * Returns the revoke URL at the saved accounts host.
     */
    public function revokeUrl(array $settings): ?string
    {
        return 'https://' . self::savedAccountsHost($settings) . '/oauth/v2/token/revoke';
    }

    /**
     * Zoho takes the token to revoke in the query.
     */
    public function revokesInQuery(): bool
    {
        return true;
    }

    /**
     * Returns the account's accounts host and API host; the token's api_domain must belong to the callback's data center.
     */
    public function apiSettings(array $answer, array $callback): array
    {
        $dataCenter = self::callbackDataCenter($callback);
        $apiHost    = ZohoHosts::apiHostOfDomain($dataCenter, (string) ($answer['api_domain'] ?? ''))
            ?? throw new OAuthError(OAuthError::EXCHANGE_FAILED, 'Zoho sent an API server that does not match your data center. Sign in again.');

        return ['accountsHost' => ZohoHosts::accountsHost($dataCenter), 'apiHost' => $apiHost];
    }

    /**
     * Zoho answers a revoked or deleted refresh token with the error invalid_code.
     */
    public function isRevokedAnswer(HttpResponse $response): bool
    {
        $answer = json_decode($response->body(), true);

        return \is_array($answer) && ($answer['error'] ?? '') === self::REVOKED;
    }

    /**
     * Returns the data center of the callback's accounts-server, or refuses one that is not on Zoho's list.
     */
    private static function callbackDataCenter(array $callback): string
    {
        return ZohoHosts::dataCenterOfAccountsServer((string) ($callback['accounts-server'] ?? ''))
            ?? throw new OAuthError(OAuthError::EXCHANGE_FAILED, 'Zoho sent the sign-in back from an unknown server. Sign in again.');
    }

    /**
     * Returns the accounts host saved by the sign-in when it is a listed one, else the picked data center's.
     */
    private static function savedAccountsHost(array $settings): string
    {
        $saved = (string) ($settings['accountsHost'] ?? '');

        return ZohoHosts::dataCenterOfAccountsServer('https://' . $saved) === null
            ? ZohoHosts::accountsHost((string) ($settings['dataCenter'] ?? ''))
            : $saved;
    }
}
