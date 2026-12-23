<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Rules\BackupIdRule;

/**
 * A request to delete one backup from a drive.
 */
class BackupDeleteRequest extends BackupRequest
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
