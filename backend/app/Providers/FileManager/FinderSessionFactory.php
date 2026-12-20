<?php

namespace BitApps\FM\Providers\FileManager;

use elFinderSession;

\defined('ABSPATH') || exit();

/**
 * Builds elFinder's session with its own defaults, except the cookie "secure" flag follows the site protocol.
 */
class FinderSessionFactory
{
    private const DEFAULT_SAME_SITE = 'Lax';

    /**
     * Creates the session object to pass to elFinder as its "session" option.
     */
    public static function create(): elFinderSession
    {
        return new elFinderSession(self::options(is_ssl()));
    }

    /**
     * Returns the elFinderSession options; elFinder itself hard-codes secure=true, which breaks zip download on http.
     *
     * @return array<string, mixed>
     */
    public static function options(bool $secureCookie): array
    {
        return [
            'cookieParams' => [
                'secure'   => $secureCookie,
                'samesite' => \defined('ELFINDER_COOKIE_SAMESITE') ? ELFINDER_COOKIE_SAMESITE : self::DEFAULT_SAME_SITE,
            ],
        ];
    }
}
