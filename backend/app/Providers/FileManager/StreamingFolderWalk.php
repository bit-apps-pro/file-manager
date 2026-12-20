<?php

namespace BitApps\FM\Providers\FileManager;

use FilesystemIterator;
use Generator;
use UnexpectedValueException;

\defined('ABSPATH') || exit();

/**
 * Lists a folder one item at a time through the driver's own stat, so big folders list with flat memory; use only in elFinderVolumeLocalFileSystem subclasses.
 */
trait StreamingFolderWalk
{
    /**
     * Yields path => elFinder stat for each regular file and folder in a folder inside the root; links and special files are left out, and no stat stays cached.
     *
     * @return Generator<string, array>
     */
    public function streamFolder(string $dirPath): Generator
    {
        if (!$this->_inpath($dirPath, $this->root)) {
            return;
        }

        foreach ($this->listFolder($dirPath) as $path => $item) {
            if ($item->isLink() || !($item->isFile() || $item->isDir())) {
                continue;
            }

            try {
                yield $path => $this->statByName($path);
            } finally {
                unset($this->cache[$path], $this->dirsCache[$path]);
            }
        }
    }

    /**
     * Opens the folder listing; a folder the disk refuses to list gives no items.
     */
    private function listFolder(string $dirPath): iterable
    {
        try {
            return new FilesystemIterator($dirPath, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException $e) {
            return [];
        }
    }

    /**
     * Stats one item with extension-based mime: content sniffing per file is wasted I/O when only files and folders matter.
     */
    private function statByName(string $path): array
    {
        $mimeDetect       = $this->mimeDetect;
        $this->mimeDetect = 'internal';

        try {
            return $this->stat($path);
        } finally {
            $this->mimeDetect = $mimeDetect;
        }
    }
}
