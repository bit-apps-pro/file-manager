<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * Creation of a drive, or a change to a saved one ($id), with its access rules.
 */
class DriveSaveRequest extends DriveTestRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return parent::rules() + [
            'name'   => ['sanitize:text', 'required', 'string'],
            'access' => ['nullable', 'array'],
        ];
    }
}
