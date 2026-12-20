<?php

namespace BitApps\FM\Http\Requests\Restore;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Rules\BackupIdRule;

/**
 * A request to see what a restore of one backup would do, before it starts.
 */
class RestorePreviewRequest extends BackupRequest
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
