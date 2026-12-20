<?php

namespace BitApps\FM\Drive\Service;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\Zoho\ZohoHosts;
use BitApps\FM\Drive\Cloud\Zoho\ZohoOAuth;
use BitApps\FM\Drive\Cloud\Zoho\ZohoStorage;
use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Storage\Storage;
use InvalidArgumentException;

/**
 * Zoho WorkDrive in any listed data center, with the admin's own Zoho client; files and backup parts are at most 20 MB.
 */
final class ZohoService extends ServiceDefinition
{
    public const KEY = 'zoho';

    private const AUTH_SCHEME = 'Zoho-oauthtoken';

    /**
     * @inheritDoc
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * @inheritDoc
     */
    public function label(): string
    {
        return __('Zoho WorkDrive', 'file-manager');
    }

    /**
     * @inheritDoc
     */
    public function kind(): string
    {
        return self::OAUTH;
    }

    /**
     * @inheritDoc
     */
    public function fields(): array
    {
        return [
            new ServiceField('clientId', __('Client ID', 'file-manager'), ServiceField::TEXT, true),
            new ServiceField('clientSecret', __('Client secret', 'file-manager'), ServiceField::SECRET, true),
            new ServiceField('dataCenter', __('Data center', 'file-manager'), ServiceField::SELECT, true, self::dataCenterLabels(), __('Where your Zoho account lives: the domain you sign in at.', 'file-manager')),
        ];
    }

    /**
     * @inheritDoc
     */
    public function secretKeys(): array
    {
        return ['clientSecret'];
    }

    /**
     * @inheritDoc
     */
    public function signInKeys(): array
    {
        return ['clientId', 'clientSecret', 'dataCenter'];
    }

    /**
     * The sign-in saves the account's accounts host and API host.
     */
    public function signInSettingKeys(): array
    {
        return ['accountsHost', 'apiHost'];
    }

    /**
     * Returns the client ID, a listed data center and the start folder.
     */
    public function cleanSettings(array $settings): array
    {
        $dataCenter = strtoupper(trim((string) ($settings['dataCenter'] ?? '')));
        if (!\in_array($dataCenter, ZohoHosts::dataCenters(), true)) {
            throw new InvalidArgumentException('Please pick the Zoho data center.');
        }

        return ['clientId' => self::requiredText($settings, 'clientId', 'Please enter the client ID.'), 'dataCenter' => $dataCenter] + self::cleanStartFolder($settings);
    }

    /**
     * @inheritDoc
     */
    public function oauth(): OAuthDefinition
    {
        return new ZohoOAuth();
    }

    /**
     * Files and backup parts are at most 20 MB, so each goes up in one short request; delete uses WorkDrive's trash.
     */
    public function limits(): ServiceLimits
    {
        return new ServiceLimits(ZohoStorage::MAX_FILE_BYTES, ZohoStorage::MAX_FILE_BYTES, true);
    }

    /**
     * @inheritDoc
     */
    public function guide(): array
    {
        return [
            __('In the Zoho API Console (api-console.zoho.com), add a client of type "Server-based Applications".', 'file-manager'),
            __('Add the redirect URL shown here as an authorized redirect URI.', 'file-manager'),
            __('If your Zoho account is in another data center than the console, open the client\'s Settings and turn on that data center.', 'file-manager'),
            __('Copy the client ID and client secret into this form, pick your data center, save, and sign in.', 'file-manager'),
            __('Zoho WorkDrive drives take files of at most 20 MB.', 'file-manager'),
        ];
    }

    /**
     * Returns the drive's WorkDrive storage at the API host its sign-in saved; without both a sign-in and that host there is none.
     */
    public function storage(DriveContext $context): Storage
    {
        $tokens  = $context->tokens() ?? throw new SignInRequired(SignInRequired::NOT_SIGNED_IN);
        $apiHost = (string) ($context->settings()['apiHost'] ?? '');
        if (ZohoHosts::dataCenterOfApiHost($apiHost) === null) {
            throw new SignInRequired(SignInRequired::NOT_SIGNED_IN);
        }

        $folder = (array) ($context->settings()['startFolder'] ?? []);

        return new ZohoStorage(new CloudApi($context->transport(), $tokens, self::AUTH_SCHEME), $apiHost, isset($folder['id']) ? (string) $folder['id'] : null, $context->box());
    }

    /**
     * Returns the data center choices of the form, code => label.
     */
    private static function dataCenterLabels(): array
    {
        return [
            'US' => __('United States (zoho.com)', 'file-manager'),
            'EU' => __('Europe (zoho.eu)', 'file-manager'),
            'IN' => __('India (zoho.in)', 'file-manager'),
            'AU' => __('Australia (zoho.com.au)', 'file-manager'),
            'JP' => __('Japan (zoho.jp)', 'file-manager'),
            'CA' => __('Canada (zohocloud.ca)', 'file-manager'),
            'SA' => __('Saudi Arabia (zoho.sa)', 'file-manager'),
            'UK' => __('United Kingdom (zoho.uk)', 'file-manager'),
        ];
    }
}
