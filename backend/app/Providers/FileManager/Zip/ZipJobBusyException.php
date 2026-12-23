<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Another request holds the zip job; the caller answers "busy" and must not delete the job.
 */
final class ZipJobBusyException extends RuntimeException
{
}
