<?php

namespace BitApps\FM\Drive\Service;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\Google\GoogleOAuth;
use BitApps\FM\Drive\Cloud\Google\GoogleStorage;
use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Storage\Storage;

/**
 * Google Drive with the admin's own Google OAuth app.
 */
final class GoogleService extends ServiceDefinition
{
    public const KEY = 'google';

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
        return __('Google Drive', 'file-manager');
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
            new ServiceField('clientId', __('Client ID', 'file-manager'), ServiceField::TEXT, true, [], __('Ends with .apps.googleusercontent.com.', 'file-manager')),
            new ServiceField('clientSecret', __('Client secret', 'file-manager'), ServiceField::SECRET, true),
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
        return ['clientId', 'clientSecret'];
    }

    /**
     * @inheritDoc
     */
    public function cleanSettings(array $settings): array
    {
        return ['clientId' => self::requiredText($settings, 'clientId', 'Please enter the client ID.')] + self::cleanStartFolder($settings);
    }

    /**
     * @inheritDoc
     */
    public function oauth(): OAuthDefinition
    {
        return new GoogleOAuth();
    }

    /**
     * Google has a trash; the file manager's delete uses it.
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
            __('In the Google Cloud console, create a project and turn on the Google Drive API.', 'file-manager'),
            __('Set up the OAuth consent screen (External) and add yourself as a test user. An app left in Testing must sign in again every 7 days; to avoid that, add a home page and a privacy policy link under Branding, then publish the app ("In production").', 'file-manager'),
            __('Create an OAuth client ID of type "Web application".', 'file-manager'),
            __('Add the redirect URL shown here as an authorized redirect URI.', 'file-manager'),
            __('Copy the client ID and client secret into this form, save, and sign in. Google shows an "unverified app" notice once; continue as the app owner.', 'file-manager'),
        ];
    }

    /**
     * Returns the drive's Google storage from its start folder; a drive without a sign-in cannot have one.
     */
    public function storage(DriveContext $context): Storage
    {
        $tokens = $context->tokens() ?? throw new SignInRequired(SignInRequired::NOT_SIGNED_IN);
        $folder = (array) ($context->settings()['startFolder'] ?? []);

        $driveId = isset($folder['driveId']) ? (string) $folder['driveId'] : null;

        return new GoogleStorage(new CloudApi($context->transport(), $tokens), (string) ($folder['id'] ?? 'root'), $driveId, $context->box());
    }
}
