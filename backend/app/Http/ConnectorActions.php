<?php

namespace BitApps\FM\Http;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Config;

/**
 * The admin-ajax routes that act on elFinder volumes, in two twins: admin area, and shortcode ("_front").
 *
 * The action name tells which volumes a request sees, so a zip job route must resolve hashes like the connector
 * call that made them.
 */
final class ConnectorActions
{
    public const CONNECTOR = 'connector';

    public const ZIP_JOB_START = 'zip_job_start';

    public const ZIP_JOB_STEP = 'zip_job_step';

    public const ZIP_JOB_STATUS = 'zip_job_status';

    public const ZIP_JOB_CANCEL = 'zip_job_cancel';

    public const ZIP_JOB_DOWNLOAD = 'zip_job_download';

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
     * Returns the route path of the admin-area route, or of its shortcode twin.
     */
    public static function route(string $route, bool $frontend): string
    {
        return $frontend ? $route . self::FRONTEND_SUFFIX : $route;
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
