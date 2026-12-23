<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * Search for users to add to a drive's access rules.
 */
class DriveUsersRequest extends DriveRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'search' => ['sanitize:text', 'nullable', 'string'],
        ];
    }
}
