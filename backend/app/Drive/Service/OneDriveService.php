<?php

namespace BitApps\FM\Drive\Service;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\OneDrive\OneDriveStorage;
use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Storage\Storage;
use InvalidArgumentException;

/**
 * OneDrive (personal, work or school) with the admin's own Microsoft app.
 */
final class OneDriveService extends ServiceDefinition
{
    public const KEY = 'onedrive';

    private const AUTHORIZE_URL = 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize';

    private const TOKEN_URL = 'https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token';

    private const SCOPES = ['Files.ReadWrite', 'offline_access'];

    private const DEFAULT_TENANT = 'common';

    private const TENANT = '/^[A-Za-z0-9.-]{1,64}$/';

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
        return __('OneDrive', 'file-manager');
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
            new ServiceField('clientId', __('Application (client) ID', 'file-manager'), ServiceField::TEXT, true),
            new ServiceField('clientSecret', __('Client secret', 'file-manager'), ServiceField::SECRET, true),
            new ServiceField('tenant', __('Tenant', 'file-manager'), ServiceField::TEXT, false, [], __('Use common for personal and work accounts.', 'file-manager')),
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
        return ['clientId', 'clientSecret', 'tenant'];
    }

    /**
     * Returns the client ID, the tenant (common when empty; it goes into the sign-in URL path, so only a plain name) and the start folder.
     */
    public function cleanSettings(array $settings): array
    {
        $tenant = trim((string) ($settings['tenant'] ?? ''));
        $tenant = $tenant === '' ? self::DEFAULT_TENANT : $tenant;
        if (!preg_match(self::TENANT, $tenant)) {
            throw new InvalidArgumentException('Please enter a valid tenant: common, organizations, consumers, or your tenant ID.');
        }

        return ['clientId' => self::requiredText($settings, 'clientId', 'Please enter the client ID.'), 'tenant' => $tenant] + self::cleanStartFolder($settings);
    }

    /**
     * Microsoft's sign-in for the tenant, with PKCE; it always asks which account to use, since browsers often hold a personal and a work one. Microsoft has no revoke URL.
     */
    public function oauth(): OAuthDefinition
    {
        return new OAuthDefinition(self::AUTHORIZE_URL, self::TOKEN_URL, null, self::SCOPES, ' ', true, ['prompt' => 'select_account']);
    }

    /**
     * OneDrive has a recycle bin; the file manager's delete uses it.
     */
    public function limits(): ServiceLimits
    {
        return new ServiceLimits(null, null, true);
    }

    /**
     * @inheritDoc
     */
    public function guide(): array
    {
        return [
            __('Sign in to the Microsoft Entra admin center (or Azure portal) with an account that belongs to a Microsoft Entra directory. A personal Microsoft account without a directory cannot register apps; create a directory first, for example by signing up for Azure.', 'file-manager'),
            __('Open App registrations and add a new registration.', 'file-manager'),
            __('For supported account types, pick "Any Entra ID Tenant + Personal Microsoft accounts".', 'file-manager'),
            __('Add a redirect URI of platform "Web" with the redirect URL shown here.', 'file-manager'),
            __('Under API permissions, add the Microsoft Graph delegated permissions Files.ReadWrite and offline_access.', 'file-manager'),
            __('Under Certificates & secrets, add a client secret. Copy its value and the application (client) ID into this form, save, and sign in.', 'file-manager'),
        ];
    }

    /**
     * Returns the drive's OneDrive storage from its start folder; a drive without a sign-in cannot have one.
     */
    public function storage(DriveContext $context): Storage
    {
        $tokens = $context->tokens() ?? throw new SignInRequired(SignInRequired::NOT_SIGNED_IN);
        $folder = (array) ($context->settings()['startFolder'] ?? []);

        return new OneDriveStorage(new CloudApi($context->transport(), $tokens), (string) ($folder['id'] ?? 'root'), $context->box());
    }
}
