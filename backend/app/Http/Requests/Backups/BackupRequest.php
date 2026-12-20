<?php

namespace BitApps\FM\Http\Requests\Backups;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;

/**
 * A request to a backups route: only site admins on a single site may send it (also used as is by get, step and cancel).
 */
class BackupRequest extends Request
{
    /**
     * Tells whether the current user may manage backups here.
     */
    public function authorize()
    {
        return current_user_can('manage_options') && !is_multisite();
    }

    /**
     * Returns the validation rules.
     */
    public function rules()
    {
        return [];
    }
}
