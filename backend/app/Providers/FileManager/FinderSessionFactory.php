<?php

namespace BitApps\FM\Providers\FileManager;

use elFinderSession;

\defined('ABSPATH') || exit();

/**
 * Builds elFinder's session like elFinder does by default, except the cookie "secure" flag follows the site protocol.
 */
class FinderSessionFactory
{
    private const DEFAULT_CACHE_KEY = 'elFinderCaches';

    private const DEFAULT_NET_VOLUMES_KEY = 'elFinderNetVolumes';

    private const DEFAULT_SAME_SITE = 'Lax';

    /**
     * Creates the session object to pass to elFinder as its "session" option.
     */
    public static function create(): elFinderSession
    {
        return new elFinderSession(self::options(is_ssl()));
    }

    /**
     * Returns elFinderSession options, same as elFinder's defaults except for the "secure" cookie flag.
     *
     * @return array<string, mixed>
     */
    public static function options(bool $secureCookie): array
    {
        return [
            'base64encode' => false,
            'keys'         => [
                'default'   => self::DEFAULT_CACHE_KEY,
                'netvolume' => self::DEFAULT_NET_VOLUMES_KEY,
            ],
            // elFinder hard-codes secure=true, so browsers drop the cookie on http sites and zip download fails.
            'cookieParams' => [
                'path'     => '/',
                'secure'   => $secureCookie,
                'httponly' => true,
                'samesite' => \defined('ELFINDER_COOKIE_SAMESITE') ? ELFINDER_COOKIE_SAMESITE : self::DEFAULT_SAME_SITE,
            ],
        ];
    }
}
