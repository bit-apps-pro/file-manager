<?php

namespace BitApps\FM\Drive\Cloud\Google;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\OAuth\OAuthDefinition;

/**
 * Google's sign-in: full Drive scope, PKCE, offline access with a forced consent so a refresh token always comes back.
 */
final class GoogleOAuth extends OAuthDefinition
{
    private const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    private const SCOPE = 'https://www.googleapis.com/auth/drive';

    /**
     * Sets Google's sign-in data.
     */
    public function __construct()
    {
        parent::__construct(self::AUTHORIZE_URL, self::TOKEN_URL, self::REVOKE_URL, [self::SCOPE], ' ', true, ['access_type' => 'offline', 'prompt' => 'consent']);
    }

    /**
     * Returns Google's ended-sign-in message, which names the common cause: an app left in Testing loses tokens after 7 days.
     */
    public function revokedMessage(string $label): string
    {
        return 'Google ended the sign-in. If your Google app is in Testing, set it to In production and sign in again.';
    }
}
