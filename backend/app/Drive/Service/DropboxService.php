<?php

namespace BitApps\FM\Drive\Service;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Cloud\Dropbox\DropboxApi;
use BitApps\FM\Drive\Cloud\Dropbox\DropboxOAuth;
use BitApps\FM\Drive\Cloud\Dropbox\DropboxStorage;
use BitApps\FM\Drive\OAuth\OAuthDefinition;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Storage\Storage;

/**
 * Dropbox with the admin's own Dropbox app, for the whole Dropbox, a team space or only the app's folder.
 */
final class DropboxService extends ServiceDefinition
{
    public const KEY = 'dropbox';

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
        return __('Dropbox', 'file-manager');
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
            new ServiceField('clientId', __('App key', 'file-manager'), ServiceField::TEXT, true),
            new ServiceField('clientSecret', __('App secret', 'file-manager'), ServiceField::SECRET, true),
        ];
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
        return ['clientId' => self::requiredText($settings, 'clientId', 'Please enter the app key.')] + self::cleanStartFolder($settings);
    }

    /**
     * @inheritDoc
     */
    public function oauth(): OAuthDefinition
    {
        return new DropboxOAuth();
    }

    /**
     * @inheritDoc
     */
    public function guide(): array
    {
        return [
            __('Open the Dropbox Developer Console and create an app with scoped access.', 'file-manager'),
            __('Pick the access type. "App folder" is the safer choice and enough for backups: the drive only sees its own folder. "Full Dropbox" also shows your existing files.', 'file-manager'),
            __('On the Permissions tab, turn on files.metadata.write, files.content.read and files.content.write, then press "Save changes". Do this before you sign in.', 'file-manager'),
            __('On the Settings tab, add the redirect URL shown here under Redirect URIs. Dropbox needs an https address, except for localhost.', 'file-manager'),
            __('Copy the app key and app secret into this form, save, and sign in.', 'file-manager'),
        ];
    }

    /**
     * Returns the drive's Dropbox storage from its start folder; a drive without a sign-in cannot have one.
     */
    public function storage(DriveContext $context): Storage
    {
        $tokens = $context->tokens() ?? throw new SignInRequired(SignInRequired::NOT_SIGNED_IN);
        $folder = (array) ($context->settings()['startFolder'] ?? []);
        $api    = new DropboxApi(new CloudApi($context->transport(), $tokens), isset($folder['driveId']) ? (string) $folder['driveId'] : null);

        return new DropboxStorage($api, (string) ($folder['id'] ?? DropboxStorage::MAIN_ROOT), $context->box());
    }
}
