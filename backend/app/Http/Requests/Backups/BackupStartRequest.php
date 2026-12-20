<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Rules\BooleanRule;

/**
 * A request to start a backup on a drive with the chosen parts.
 */
class BackupStartRequest extends BackupRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'driveId'   => ['required', 'integer'],
            'database'  => ['nullable', BooleanRule::class],
            'files'     => ['nullable', BooleanRule::class],
            'core'      => ['nullable', BooleanRule::class],
            'wpConfig'  => ['nullable', BooleanRule::class],
            'pauseSite' => ['nullable', BooleanRule::class],
        ];
    }
}
