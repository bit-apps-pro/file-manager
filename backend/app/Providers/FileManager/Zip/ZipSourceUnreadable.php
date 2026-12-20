<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * A source file could not be opened or read to its listed size; only reading the source throws it, never writing the zip.
 */
final class ZipSourceUnreadable extends ZipWriterException
{
}
