<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use BitApps\FM\Config;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

/**
 * The private folder that holds one sub-folder per zip job; every delete stays inside it and never follows a link.
 */
final class ZipJobFolder
{
    public const DIR_NAME = '.zipjobs';

    private string $baseDir;

    /**
     * @var callable(string): (false|float)
     */
    private $diskFreeSpace;

    /**
     * @var callable(string): bool
     */
    private $isValidId;

    /**
     * @param null|callable(string): (false|float) $diskFreeSpace free bytes on the disk of a folder; defaults to disk_free_space()
     * @param null|callable(string): bool          $isValidId     tells whether a job ID has the exact allowed form; defaults to ZipJobId::isValid()
     */
    public function __construct(string $baseDir, ?callable $diskFreeSpace = null, ?callable $isValidId = null)
    {
        $this->baseDir       = rtrim($baseDir, '/\\');
        $this->diskFreeSpace = $diskFreeSpace ?? [self::class, 'systemDiskFreeSpace'];
        $this->isValidId     = $isValidId     ?? [ZipJobId::class, 'isValid'];
    }

    /**
     * Returns the jobs folder of the current site, below the plugin upload folder.
     */
    public static function forSite(): self
    {
        return new self(Config::uploadBaseDir() . DIRECTORY_SEPARATOR . self::DIR_NAME);
    }

    /**
     * Returns the jobs folder path.
     */
    public function baseDir(): string
    {
        return $this->baseDir;
    }

    /**
     * Free bytes reported by disk_free_space(), or false when the host disabled it or it fails.
     *
     * @return false|float
     */
    public static function systemDiskFreeSpace(string $dir)
    {
        // open_basedir or a missing mount makes it warn; false already means "unknown" here.
        return \function_exists('disk_free_space') ? @disk_free_space($dir) : false;
    }

    /**
     * Creates the jobs folder (owner-only) with the plugin's index.php and deny .htaccess.
     */
    public function prepare(): void
    {
        $this->assertBaseIsNotLink();
        FileOps::makePrivateDir($this->baseDir);
        bitapps_fm_harden_dir($this->baseDir);
    }

    /**
     * Returns the folder of a job; refuses (ZipJobException INVALID_ID) an ID that is not in the allowed form.
     */
    public function jobDir(string $id): string
    {
        if (!($this->isValidId)($id)) {
            throw new ZipJobException(ZipJobException::INVALID_ID);
        }

        return $this->baseDir . DIRECTORY_SEPARATOR . $id;
    }

    /**
     * Returns the IDs of the job folders present (real folders with a valid ID name only).
     *
     * @return string[]
     */
    public function ids(): array
    {
        $names = is_dir($this->baseDir) ? scandir($this->baseDir) : [];

        return array_values(array_filter($names === false ? [] : $names, [$this, 'has']));
    }

    /**
     * Tells whether a real job folder (not a link) with this ID exists.
     */
    public function has(string $id): bool
    {
        return ($this->isValidId)($id) && is_dir($this->jobDir($id)) && !is_link($this->jobDir($id));
    }

    /**
     * Returns when a job folder last changed (Unix time), or null when it is gone.
     */
    public function modifiedAt(string $id): ?int
    {
        $dir  = $this->jobDir($id);
        $time = is_dir($dir) ? filemtime($dir) : false;

        return $time === false ? null : $time;
    }

    /**
     * Deletes a job folder and its content; a missing folder is fine, a link or a path outside the jobs folder is refused.
     */
    public function delete(string $id): void
    {
        $dir = $this->jobDir($id);
        if (!file_exists($dir) && !is_link($dir)) {
            return;
        }

        $this->assertInsideBase($dir);
        self::removeTree($dir);
    }

    /**
     * Deletes the whole jobs folder, hardening files included.
     */
    public function deleteAll(): void
    {
        $this->assertBaseIsNotLink();
        if (is_dir($this->baseDir)) {
            self::removeTree($this->baseDir);
        }
    }

    /**
     * Returns the free bytes on the jobs folder's disk, or null when the host does not tell.
     */
    public function freeBytes(): ?int
    {
        $free = ($this->diskFreeSpace)(is_dir($this->baseDir) ? $this->baseDir : \dirname($this->baseDir));

        return \is_float($free) || \is_int($free) ? (int) $free : null;
    }

    /**
     * Deletes a folder bottom-up; links inside are removed as links, never followed.
     */
    public static function removeTree(string $dir): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            self::removeItem($path, $item->isDir() && !$item->isLink());
        }

        self::removeItem($dir, true);
    }

    /**
     * Throws unless the path is a real folder (no link) directly inside the real jobs folder.
     */
    private function assertInsideBase(string $dir): void
    {
        $this->assertBaseIsNotLink();
        $base = realpath($this->baseDir);
        if ($base === false || is_link($dir) || !is_dir($dir) || realpath($dir) !== $base . DIRECTORY_SEPARATOR . basename($dir)) {
            throw new UnexpectedValueException('Refused to delete a zip job path outside the jobs folder: ' . $dir);
        }
    }

    /**
     * Throws when the jobs folder itself is a link, so no delete can reach its target.
     */
    private function assertBaseIsNotLink(): void
    {
        if (is_link($this->baseDir)) {
            throw new UnexpectedValueException('The zip jobs folder is a link: ' . $this->baseDir);
        }
    }

    /**
     * Deletes one folder or file; throws when it stays.
     */
    private static function removeItem(string $path, bool $isFolder): void
    {
        if (!($isFolder ? rmdir($path) : unlink($path))) {
            throw new UnexpectedValueException('Could not delete the zip job path ' . $path);
        }
    }
}
