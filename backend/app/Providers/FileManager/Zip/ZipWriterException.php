<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Any failure that must stop a zip job; the caller fails the job and deletes its files.
 */
final class ZipWriterException extends RuntimeException
{
}
