<?php

namespace BitApps\FM\Http\Requests\Restore;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Requests\Backups\BackupRequest;
use BitApps\FM\Http\Rules\BackupIdRule;
use BitApps\FM\Http\Rules\RestoreOptionsRule;

/**
 * A request to start a restore of one backup with the chosen parts; typedId confirms a backup that is not signed by this site, passphrase opens an encrypted one.
 */
class RestoreStartRequest extends BackupRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'driveId'    => ['required', 'integer'],
            'backupId'   => ['required', 'string', BackupIdRule::class],
            'options'    => ['nullable', RestoreOptionsRule::class],
            'typedId'    => ['nullable', 'string', BackupIdRule::class],
            'passphrase' => ['nullable', 'string', 'max:4096'],
        ];
    }
}
