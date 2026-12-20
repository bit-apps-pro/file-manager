<?php

namespace BitApps\FM\Providers\FileManager\Zip;

\defined('ABSPATH') || exit();

/**
 * Checks the targets of a folder download and returns their zip source.
 */
interface ZipTargetScanner
{
    /**
     * Checks the targets (elFinder hashes) with the user's own rules and returns their zip source.
     *
     * @param array $hashes   elFinder hashes from the request
     * @param int   $maxBytes total size limit for the walk; 0 means no limit
     *
     * @throws ZipSourceException
     */
    public function scan(array $hashes, int $maxBytes = 0): ZipSource;
}
