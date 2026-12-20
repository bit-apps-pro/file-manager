<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Rules\JobKindRule;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;

/**
 * A loopback request to run a backup or a restore in the background; the runner checks the signed token before any work.
 */
class BackupRunRequest extends Request
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'kind'  => ['required', 'string', JobKindRule::class],
            'id'    => ['required', 'string'],
            'tick'  => ['required', 'integer'],
            'token' => ['required', 'string'],
        ];
    }
}
