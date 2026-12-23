<?php

namespace BitApps\FM\Http\Requests\ZipJob;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;

/**
 * A request about one zip job; the job service checks the exact ID form before any lookup.
 */
class ZipJobIdRequest extends Request
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'id' => ['required', 'string'],
        ];
    }
}
