<?php

namespace BitApps\FM\Http\Services\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\BackupError;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use Throwable;

/**
 * Answers for the backup and restore routes: the action's result, or an error with only a safe message.
 */
final class BackupResponse
{
    /**
     * Runs the action and answers its result, or the error it raised.
     */
    public static function of(callable $action): Response
    {
        try {
            return Response::success($action());
        } catch (Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * Turns a failure into an answer with a safe message.
     */
    public static function error(Throwable $e): Response
    {
        $error = BackupError::of($e);

        return Response::error([], $error->status())->message($error->message());
    }
}
