<?php

namespace BitApps\FM\Http;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Config;

/**
 * The admin-ajax routes that act on elFinder volumes, in two twins: admin area, and shortcode ("zip-job/front/...", "connector_front").
 *
 * The action name tells which volumes a request sees, so a zip job route must resolve hashes like the connector
 * call that made them.
 */
final class ConnectorActions
{
    public const CONNECTOR = 'connector';

    public const ZIP_JOB_START = self::ZIP_JOB_PREFIX . 'start';

    public const ZIP_JOB_STEP = self::ZIP_JOB_PREFIX . 'step';

    public const ZIP_JOB_STATUS = self::ZIP_JOB_PREFIX . 'status';

    public const ZIP_JOB_CANCEL = self::ZIP_JOB_PREFIX . 'cancel';

    public const ZIP_JOB_DOWNLOAD = self::ZIP_JOB_PREFIX . 'download';

    private const ZIP_JOB_PREFIX = 'zip-job/';

    private const ZIP_JOB_FRONTEND_PREFIX = 'zip-job/front/';

    private const ROUTES = [
        self::CONNECTOR,
        self::ZIP_JOB_START,
        self::ZIP_JOB_STEP,
        self::ZIP_JOB_STATUS,
        self::ZIP_JOB_CANCEL,
        self::ZIP_JOB_DOWNLOAD,
    ];

    private const FRONTEND_SUFFIX = '_front';

    /**
     * Returns the route path of the admin-area route, or of its shortcode twin (zip-job/front/start, connector_front).
     */
    public static function route(string $route, bool $frontend): string
    {
        if (!$frontend) {
            return $route;
        }

        return strpos($route, self::ZIP_JOB_PREFIX) === 0
            ? self::ZIP_JOB_FRONTEND_PREFIX . substr($route, \strlen(self::ZIP_JOB_PREFIX))
            : $route . self::FRONTEND_SUFFIX;
    }

    /**
     * Tells whether an admin-ajax action is an admin-area route.
     */
    public static function isAdmin(string $action): bool
    {
        return \in_array($action, self::actions(false), true);
    }

    /**
     * Tells whether an admin-ajax action is a shortcode route.
     */
    public static function isFrontend(string $action): bool
    {
        return \in_array($action, self::actions(true), true);
    }

    /**
     * Returns the full admin-ajax action names of one twin.
     *
     * @return string[]
     */
    private static function actions(bool $frontend): array
    {
        return array_map(static fn (string $route) => Config::withPrefix(self::route($route, $frontend)), self::ROUTES);
    }
}
