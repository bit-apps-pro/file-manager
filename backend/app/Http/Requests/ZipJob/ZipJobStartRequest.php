<?php

namespace BitApps\FM\Http\Requests\ZipJob;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Http\Rules\ValidZipTargetsRule;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;

/**
 * Start of a background zip: the elFinder hashes of the selected files and folders.
 */
class ZipJobStartRequest extends Request
{
    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [
            'targets' => ['required', 'array', ValidZipTargetsRule::class],
        ];
    }
}
