<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Rules\BooleanRule;

/**
 * Turning a drive on or off.
 */
class DriveToggleRequest extends DriveRequest
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'id'      => ['required', 'integer'],
            'enabled' => ['required', BooleanRule::class],
        ];
    }
}
