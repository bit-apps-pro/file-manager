<?php

namespace BitApps\FM\Drive\Elfinder;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

use BitApps\FM\Config;
use BitApps\FM\Drive\Cloud\CloudStorage;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\Storage\StorageItem;
use elFinderVolumeDriver;
use InvalidArgumentException;

/**
 * elFinder volume driver for any cloud drive: every file operation goes to a Storage, paths are '/'-separated.
 * Mount options (server side only): bitfmDriveId, bitfmService, bitfmCommands (granted commands), bitfmStorage, bitfmTemp.
 */
class RemoteVolumeDriver extends elFinderVolumeDriver
{
    public const DRIVER = Config::DRIVER_PREFIX . 'Remote';

    public const ALWAYS_DISABLED = ['archive', 'extract', 'chmod', 'resize', 'netmount'];

    private const SEPARATOR = '/';

    private const DIRECTORY_MIME = 'directory';

    protected $driverId = 'r';

    private ?Storage $storage = null;

    private ?DriveTempFolder $temp = null;

    /**
     * @var array<string, array<string, StorageItem>> folder path => child path => item
     */
    private array $listings = [];

    /**
     * @var array<int, string> stream id => temp file
     */
    private array $openFiles = [];

    private bool $listFailed = false;

    /**
     * Sets driver defaults: no thumbnails, no direct URLs, name-based MIME types, async sub-folder checks.
     */
    public function __construct()
    {
        $this->options = array_merge($this->options, [
            'path'            => self::SEPARATOR,
            'separator'       => self::SEPARATOR,
            'tmbPath'         => '',
            'tmbURL'          => '',
            'URL'             => '',
            'mimeDetect'      => 'internal',
            'checkSubfolders' => -1,
        ]);
    }

    /**
     * Makes the driver reachable by elFinder's "elFinderVolume" . driver lookup.
     */
    public static function register(): void
    {
        if (!class_exists('elFinderVolume' . self::DRIVER, false)) {
            class_alias(self::class, 'elFinderVolume' . self::DRIVER);
        }
    }

    /**
     * Returns the drive id this volume shows.
     */
    public function driveId(): int
    {
        return (int) ($this->options['bitfmDriveId'] ?? 0);
    }

    /**
     * Returns the service id of the drive.
     */
    public function service(): string
    {
        return (string) ($this->options['bitfmService'] ?? '');
    }

    /**
     * Returns the commands the current user may run on this drive.
     *
     * @return string[]
     */
    public function grantedCommands(): array
    {
        return array_values((array) ($this->options['bitfmCommands'] ?? []));
    }

    /**
     * Lists a folder; a failed listing returns false so elFinder shows the service error instead of an empty folder.
     *
     * @param mixed $hash
     */
    public function scandir($hash)
    {
        $this->listFailed = false;
        $files            = parent::scandir($hash);

        return $this->listFailed ? false : $files;
    }

    /**
     * Returns the private drive temp folder, made on first use so a folder problem never hides the drive.
     */
    public function getTempPath()
    {
        return $this->temp->path();
    }

    /**
     * Checks the mount options and always disables the commands a cloud drive cannot run.
     */
    protected function init()
    {
        if (!($this->options['bitfmStorage'] ?? null) instanceof Storage) {
            return $this->setError('The drive is not available.');
        }

        $this->storage                = $this->options['bitfmStorage'];
        $this->temp                   = $this->options['bitfmTemp'] ?? DriveTempFolder::forSite();
        $this->options['disabled']    = array_values(array_unique(array_merge((array) ($this->options['disabled'] ?? []), self::ALWAYS_DISABLED)));
        $this->options['separator']   = self::SEPARATOR;
        if ($this->storage instanceof CloudStorage && $this->isReloaded()) {
            $this->storage->refresh();
        }

        return true;
    }

    /**
     * Returns the parent folder path.
     *
     * @param mixed $path
     */
    protected function _dirname($path)
    {
        $parent = \dirname(self::SEPARATOR . ltrim($path, self::SEPARATOR));

        return $parent === '.' || $parent === '\\' ? self::SEPARATOR : $parent;
    }

    /**
     * Returns the last path segment.
     *
     * @param mixed $path
     */
    protected function _basename($path)
    {
        return basename($path);
    }

    /**
     * Joins a folder path and a name.
     *
     * @param mixed $dir
     * @param mixed $name
     */
    protected function _joinPath($dir, $name)
    {
        return rtrim($dir, self::SEPARATOR) . self::SEPARATOR . $name;
    }

    /**
     * Returns the path with '.' and '..' resolved and one leading separator.
     *
     * @param mixed $path
     */
    protected function _normpath($path)
    {
        $parts = [];
        foreach (explode(self::SEPARATOR, (string) $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return self::SEPARATOR . implode(self::SEPARATOR, $parts);
    }

    /**
     * Returns the path relative to the root.
     *
     * @param mixed $path
     */
    protected function _relpath($path)
    {
        return self::storagePath($path);
    }

    /**
     * Returns the absolute path of a path relative to the root.
     *
     * @param mixed $path
     */
    protected function _abspath($path)
    {
        return $this->_normpath($path);
    }

    /**
     * Returns the path shown to the user, starting with the drive name.
     *
     * @param mixed $path
     */
    protected function _path($path)
    {
        $relative = $this->_relpath($path);

        return $this->rootName . ($relative === '' ? '' : self::SEPARATOR . $relative);
    }

    /**
     * Tells whether a path is the parent itself or inside it.
     *
     * @param mixed $path
     * @param mixed $parent
     */
    protected function _inpath($path, $parent)
    {
        return $path === $parent || $parent === self::SEPARATOR || strpos($path, rtrim($parent, self::SEPARATOR) . self::SEPARATOR) === 0;
    }

    /**
     * Returns the elFinder stat of a path, from the parent's listing when it was already read.
     *
     * @param mixed $path
     */
    protected function _stat($path)
    {
        if ($path === self::SEPARATOR) {
            return ['mime' => self::DIRECTORY_MIME, 'ts' => 0, 'size' => 0, 'read' => true, 'write' => true];
        }

        $parent = $this->_dirname($path);
        $item   = isset($this->listings[$parent])
            ? ($this->listings[$parent][$path] ?? null)
            : $this->attempt(fn () => $this->storage->stat(self::storagePath($path)), null);

        return $item instanceof StorageItem ? $this->statOf($item) : [];
    }

    /**
     * Tells whether a folder has sub-folders.
     *
     * @param mixed $path
     */
    protected function _subdirs($path)
    {
        foreach ($this->listing($path) as $item) {
            if ($item->isFolder()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Images on a drive are not measured.
     *
     * @param mixed $path
     * @param mixed $mime
     */
    protected function _dimensions($path, $mime)
    {
        return '';
    }

    /**
     * Returns the child paths of a folder.
     *
     * @param mixed $path
     */
    protected function _scandir($path)
    {
        return array_keys($this->listing($path));
    }

    /**
     * Downloads a file to a private temp file and returns a read handle to it.
     *
     * @param mixed $path
     * @param mixed $mode
     */
    protected function _fopen($path, $mode = 'rb')
    {
        if (strpbrk((string) $mode, 'waxc+') !== false) {
            return false;
        }

        $file = $this->downloadToTemp($path);
        if ($file === false) {
            return false;
        }

        $handle                              = fopen($file, 'rb');
        $this->openFiles[(int) $handle]      = $file;

        return $handle;
    }

    /**
     * Closes a handle from _fopen and deletes its temp file.
     *
     * @param mixed $fp
     * @param mixed $path
     */
    protected function _fclose($fp, $path = '')
    {
        $file = $this->openFiles[(int) $fp] ?? null;
        if (\is_resource($fp)) {
            fclose($fp);
        }

        if ($file !== null) {
            unset($this->openFiles[(int) $fp]);
            @unlink($file);
        }

        return true;
    }

    /**
     * Creates a folder.
     *
     * @param mixed $path
     * @param mixed $name
     */
    protected function _mkdir($path, $name)
    {
        $target = $this->_joinPath($path, $name);

        return $this->changed($path, fn () => $this->storage->makeFolder(self::storagePath($target))) ? $target : false;
    }

    /**
     * Creates an empty file.
     *
     * @param mixed $path
     * @param mixed $name
     */
    protected function _mkfile($path, $name)
    {
        $target = $this->_joinPath($path, $name);

        return $this->_filePutContents($target, '') ? $target : false;
    }

    /**
     * Links are not supported on drives.
     *
     * @param mixed $source
     * @param mixed $targetDir
     * @param mixed $name
     */
    protected function _symlink($source, $targetDir, $name)
    {
        return false;
    }

    /**
     * Copies a file or folder inside the drive.
     *
     * @param mixed $source
     * @param mixed $targetDir
     * @param mixed $name
     */
    protected function _copy($source, $targetDir, $name)
    {
        $target = $this->_joinPath($targetDir, $name);

        return $this->changed($targetDir, fn () => $this->storage->copy(self::storagePath($source), self::storagePath($target))) ? $target : false;
    }

    /**
     * Moves or renames a file or folder inside the drive.
     *
     * @param mixed $source
     * @param mixed $targetDir
     * @param mixed $name
     */
    protected function _move($source, $targetDir, $name)
    {
        $target = $this->_joinPath($targetDir, $name);
        $this->forget($this->_dirname($source));

        return $this->changed($targetDir, fn () => $this->storage->move(self::storagePath($source), self::storagePath($target))) ? $target : false;
    }

    /**
     * Moves a file to the drive's trash (a drive without a trash deletes it for good).
     *
     * @param mixed $path
     */
    protected function _unlink($path)
    {
        return $this->changed($this->_dirname($path), fn () => $this->storage->trash(self::storagePath($path)));
    }

    /**
     * Moves a folder and its content to the drive's trash (a drive without a trash deletes it for good).
     *
     * @param mixed $path
     */
    protected function _rmdir($path)
    {
        return $this->changed($this->_dirname($path), fn () => $this->storage->trash(self::storagePath($path)));
    }

    /**
     * Saves an uploaded stream: copies it to a temp file, then uploads that file.
     *
     * @param mixed $fp
     * @param mixed $dir
     * @param mixed $name
     * @param mixed $stat
     */
    protected function _save($fp, $dir, $name, $stat)
    {
        $target = $this->_joinPath($dir, $name);
        $local  = self::plainFileOf($fp);
        if ($local !== null) {
            return $this->changed($dir, fn () => $this->storage->write(self::storagePath($target), $local)) ? $target : false;
        }

        $file = $this->temp->newFile();

        try {
            $out = fopen($file, 'wb');
            stream_copy_to_stream($fp, $out);
            fclose($out);

            return $this->changed($dir, fn () => $this->storage->write(self::storagePath($target), $file)) ? $target : false;
        } finally {
            @unlink($file);
        }
    }

    /**
     * Returns the content of a file, or false.
     *
     * @param mixed $path
     */
    protected function _getContents($path)
    {
        $file = $this->downloadToTemp($path);
        if ($file === false) {
            return false;
        }

        $content = file_get_contents($file);
        @unlink($file);

        return $content;
    }

    /**
     * Replaces the content of a file.
     *
     * @param mixed $path
     * @param mixed $content
     */
    protected function _filePutContents($path, $content)
    {
        $file = $this->temp->newFile();

        try {
            file_put_contents($file, $content);

            return $this->changed($this->_dirname($path), fn () => $this->storage->write(self::storagePath($path), $file));
        } finally {
            @unlink($file);
        }
    }

    /**
     * Archives are not supported on drives.
     *
     * @param mixed $path
     * @param mixed $arc
     */
    protected function _extract($path, $arc)
    {
        return false;
    }

    /**
     * Archives are not supported on drives.
     *
     * @param mixed $dir
     * @param mixed $files
     * @param mixed $name
     * @param mixed $arc
     */
    protected function _archive($dir, $files, $name, $arc)
    {
        return false;
    }

    /**
     * Drives offer no archivers.
     */
    protected function _checkArchivers()
    {
        $this->archivers = ['create' => [], 'extract' => []];
    }

    /**
     * Permissions cannot be changed on drives.
     *
     * @param mixed $path
     * @param mixed $mode
     */
    protected function _chmod($path, $mode)
    {
        return false;
    }

    /**
     * Tells whether this request reloads this drive; other drives keep their listings.
     */
    private function isReloaded(): bool
    {
        $target = (string) ($this->ARGS['target'] ?? '');

        return !empty($this->ARGS['reload']) && ($target === '' || str_starts_with($target, $this->id));
    }

    /**
     * Returns the local file behind a stream when it is a plain readable file (an upload's temp file), so it needs no copy.
     *
     * @param resource $fp
     */
    private static function plainFileOf($fp): ?string
    {
        $meta = stream_get_meta_data($fp);
        $uri  = (string) ($meta['uri'] ?? '');

        return ($meta['wrapper_type'] ?? '') === 'plainfile' && $uri !== '' && is_file($uri) && is_readable($uri) ? $uri : null;
    }

    /**
     * Returns the children of a folder, read once per request and kept until something changes in it.
     *
     * @return array<string, StorageItem>
     */
    private function listing(string $folder): array
    {
        if (!isset($this->listings[$folder])) {
            $items = $this->attempt(fn () => $this->storage->list(self::storagePath($folder)), null);
            if ($items === null) {
                $this->listFailed = true;

                return [];
            }

            $this->listings[$folder] = [];
            foreach ($items as $item) {
                $this->listings[$folder][self::SEPARATOR . $item->path()] = $item;
            }
        }

        return $this->listings[$folder];
    }

    /**
     * Runs a change in a folder and forgets that folder's listing; returns whether it worked.
     */
    private function changed(string $folder, callable $change): bool
    {
        $this->forget($folder);

        return $this->attempt(static function () use ($change): bool {
            $change();

            return true;
        }, false);
    }

    /**
     * Forgets the cached listing of a folder.
     */
    private function forget(string $folder): void
    {
        unset($this->listings[$folder]);
    }

    /**
     * Downloads a file into a new temp file and returns its path, or false.
     *
     * @return false|string
     */
    private function downloadToTemp(string $path)
    {
        $file = $this->temp->newFile();
        $done = $this->attempt(function () use ($path, $file): bool {
            $this->storage->download(self::storagePath($path), $file);

            return true;
        }, false);
        if (!$done) {
            @unlink($file);

            return false;
        }

        return $file;
    }

    /**
     * Runs a storage call and turns its safe error message into an elFinder error and the fallback value.
     *
     * @param mixed $fallback
     */
    private function attempt(callable $call, $fallback)
    {
        try {
            return $call();
        } catch (StorageException|InvalidArgumentException $e) {
            $this->setError($e->getMessage());

            return $fallback;
        }
    }

    /**
     * Turns a storage item into an elFinder stat array.
     */
    private function statOf(StorageItem $item): array
    {
        if ($item->isFolder()) {
            return ['mime' => self::DIRECTORY_MIME, 'ts' => $item->modified(), 'size' => 0];
        }

        $stat = [
            'mime' => $item->mime() !== '' ? $item->mime() : $this->mimetype($item->name(), true),
            'ts'   => $item->modified(),
            'size' => $item->size(),
        ];

        return $item->locked() ? $stat + ['read' => false, 'write' => false] : $stat;
    }

    /**
     * Returns the storage path (no leading separator) of an elFinder path.
     */
    private static function storagePath(string $path): string
    {
        return ltrim($path, self::SEPARATOR);
    }
}
