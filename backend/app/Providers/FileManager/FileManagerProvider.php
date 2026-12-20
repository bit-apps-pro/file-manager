<?php

namespace BitApps\FM\Providers\FileManager;

\defined('ABSPATH') or exit();

use BitApps\FM\Drive\Elfinder\RemoteVolumeDriver;
use BitApps\FM\Providers\FileManager\Options as FinderOptions;
use elFinder;

class FileManagerProvider
{
    /**
     * Options for elFinder
     *
     * @var FinderOptions
     */
    private $_finderOptions;

    public function __construct(FinderOptions $finderOptions)
    {
        $this->_finderOptions = $finderOptions;
    }

    /**
     * Builds the elFinder connector for the current request.
     */
    public function getFinder()
    {
        return new FinderConnector($this->createFinder());
    }

    /**
     * Builds elFinder with the options' volumes, so callers outside the connector see the same roots and rules.
     */
    public function createFinder(): elFinder
    {
        LocalFileSystemDriver::register();
        RemoteVolumeDriver::register();

        return new elFinder($this->_finderOptions->getOptions());
    }
}
