<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * Connection test of new or saved drive settings; for a saved drive, empty secret fields mean "keep the saved ones".
 */
class DriveTestRequest extends DriveRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'id'                => ['nullable', 'integer'],
            'service'           => ['required', 'string'],
            'settings'          => ['required', 'array'],
            'secrets'           => ['nullable', 'array'],
            'secrets.accessKey' => ['nullable', 'string'],
            'secrets.secretKey' => ['nullable', 'string'],
        ];
    }
}
