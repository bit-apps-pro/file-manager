<?php

namespace BitApps\FM\Drive\Cloud\Dropbox;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\OAuth\OAuthDefinition;

/**
 * Dropbox's sign-in: only the file permissions the drive needs, offline access, and always a page that shows which account is used.
 */
final class DropboxOAuth extends OAuthDefinition
{
    private const AUTHORIZE_URL = 'https://www.dropbox.com/oauth2/authorize';

    private const TOKEN_URL = 'https://api.dropboxapi.com/oauth2/token';

    private const REVOKE_URL = 'https://api.dropboxapi.com/2/auth/token/revoke';

    private const SCOPES = ['account_info.read', 'files.metadata.read', 'files.metadata.write', 'files.content.read', 'files.content.write'];

    /**
     * Sets Dropbox's sign-in data; PKCE stays off, since Dropbox documents it only for apps without a secret.
     */
    public function __construct()
    {
        parent::__construct(self::AUTHORIZE_URL, self::TOKEN_URL, self::REVOKE_URL, self::SCOPES, ' ', false, ['token_access_type' => 'offline', 'force_reapprove' => 'true']);
    }

    /**
     * Dropbox ends the sign-in of the access token that makes the call.
     */
    public function revokesAccessToken(): bool
    {
        return true;
    }
}
