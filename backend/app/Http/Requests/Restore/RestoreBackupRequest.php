<?php

namespace BitApps\FM\Http\Requests\Restore;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Rules\BackupIdRule;

/**
 * A request that names one backup on one drive: to preview its restore, or to approve the restore request shown for it.
 */
class RestoreBackupRequest extends BackupRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'driveId'  => ['required', 'integer'],
            'backupId' => ['required', 'string', BackupIdRule::class],
        ];
    }
}
