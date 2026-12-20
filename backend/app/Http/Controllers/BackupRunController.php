<?php

namespace BitApps\FM\Http\Controllers;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Backup\Job\BackupBackgroundRunner;
use BitApps\FM\Http\Requests\Backups\BackupRunRequest;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;

/**
 * The loopback route that runs a backup in the background; it needs no login, only a token signed for the running job and tick.
 */
final class BackupRunController
{
    /**
     * Runs the backup for a valid token; answers 403 for any other request.
     */
    public function run(BackupRunRequest $request)
    {
        $ran = (new BackupBackgroundRunner())->onLoopback((string) $request->id, (int) $request->tick, (string) $request->token);

        return $ran ? Response::success(null) : Response::error(null, 403);
    }
}
