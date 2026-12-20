<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * Removal of a drive record; cloud files are kept.
 */
class DriveDeleteRequest extends DriveRequest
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
