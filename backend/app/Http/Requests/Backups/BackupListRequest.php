<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * A request for the backups of this site on one drive.
 */
class BackupListRequest extends BackupRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'driveId' => ['required', 'integer'],
        ];
    }
}
