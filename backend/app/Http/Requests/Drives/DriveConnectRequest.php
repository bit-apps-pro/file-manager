<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * Start of a sign-in for a saved drive; the answer is the service's sign-in URL.
 */
class DriveConnectRequest extends DriveRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'id' => ['required', 'integer'],
        ];
    }
}
