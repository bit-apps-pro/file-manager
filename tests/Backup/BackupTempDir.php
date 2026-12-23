<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * A throwaway folder for backup tests, with helpers to fill it and read it back.
 */
trait BackupTempDir
{
    private string $dir;

    /**
     * Creates an empty temp folder.
     */
    private function makeTempDir(): void
    {
        $this->dir = sys_get_temp_dir() . '/bfm-backup-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    /**
     * Deletes the temp folder and everything in it, links as links.
     */
    private function removeTempDir(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->dir);
    }

    /**
     * Writes files (relative path => content) below the temp folder.
     */
    private function writeFiles(array $files): void
    {
        foreach ($files as $path => $content) {
            $full = $this->dir . '/' . $path;
            if (!is_dir(\dirname($full))) {
                mkdir(\dirname($full), 0700, true);
            }

            file_put_contents($full, $content);
        }
    }

    /**
     * Returns the names and contents of a zip held in a string.
     *
     * @return array<string, string>
     */
    private function unzip(string $bytes): array
    {
        $file = $this->dir . '/check-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($file, $bytes);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($file, ZipArchive::CHECKCONS), 'The part must be a valid zip.');
        $contents = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name            = (string) $zip->getNameIndex($i);
            $contents[$name] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($file);

        return $contents;
    }

    /**
     * Returns a deadline far in the future.
     */
    private static function later(): int
    {
        return hrtime(true) + 60 * 1000000000;
    }
}
