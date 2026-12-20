<?php

namespace BitApps\FM\Http\Requests\Drives;

if (! \defined('ABSPATH')) {
    exit;
}

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;
use BitApps\FM\Vendor\BitApps\WPKit\Utils\Capabilities;

/**
 * A request to a drives route: only drive managers may send it.
 */
abstract class DriveRequest extends Request
{
    /**
     * Tells whether the current user may manage drives.
     */
    public function authorize()
    {
        return Capabilities::filter(DriveAccess::MANAGE_CAPABILITY, DriveAccess::MANAGE_DEFAULT);
    }
}
