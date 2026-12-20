<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Rules\BackupFileRule;
use BitApps\FM\Http\Rules\BackupIdRule;

/**
 * A request to download one file of a backup: only the manifest or a part name passes.
 */
class BackupDownloadRequest extends BackupRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'driveId'  => ['required', 'integer'],
            'backupId' => ['required', 'string', BackupIdRule::class],
            'file'     => ['required', 'string', BackupFileRule::class],
        ];
    }
}
