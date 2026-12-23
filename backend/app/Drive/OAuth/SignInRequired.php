<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\Http\StorageException;

/**
 * The drive has no working sign-in: it was never signed in, or the service ended the sign-in.
 */
final class SignInRequired extends StorageException
{
    public const NOT_SIGNED_IN = 'Sign in to finish connecting this drive.';
}
