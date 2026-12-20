<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

/**
 * The start folder choices of a sign-in drive (no parent), or the folders inside one.
 */
class DriveFoldersRequest extends DriveRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'id'      => ['required', 'integer'],
            'parent'  => ['nullable', 'string'],
            'driveId' => ['nullable', 'string'],
        ];
    }
}
