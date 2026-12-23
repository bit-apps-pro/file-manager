<?php

namespace BitApps\FM\Http\Services\ZipJob;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * The requested byte range lies outside the file; the answer is 416.
 */
final class UnsatisfiableRangeException extends RuntimeException
{
}
