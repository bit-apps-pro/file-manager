<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Providers\FileManager\Zip\FileOps;

\defined('ABSPATH') || exit();

/**
 * Pauses the site with WordPress's own .maintenance file while the database is exported; it only ever touches a file it wrote itself.
 */
final class SitePause
{
    public const MARKER = '// bit-file-manager-backup';

    public const PAUSED = 'paused';

    public const BUSY = 'busy';

    public const NOT_WRITABLE = 'not_writable';

    private const FILE_NAME = '.maintenance';

    private string $path;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * Keeps the site folder (ABSPATH) and the clock.
     */
    public function __construct(string $abspath, callable $clock)
    {
        $this->path  = rtrim($abspath, '/') . '/' . self::FILE_NAME;
        $this->clock = $clock;
    }

    /**
     * Pauses the site (or renews our own pause after a lost request); BUSY when another .maintenance file exists (WordPress is updating), NOT_WRITABLE when the site folder is read-only. Only PAUSED changes anything.
     */
    public function begin(): string
    {
        if ($this->isOurs()) {
            $this->refresh();

            return self::PAUSED;
        }

        if (file_exists($this->path)) {
            return self::BUSY;
        }

        if (!is_writable(\dirname($this->path))) {
            return self::NOT_WRITABLE;
        }

        $handle = FileOps::createPrivateFile($this->path, 'xb');

        try {
            FileOps::write($handle, $this->contents());
        } finally {
            FileOps::close($handle);
        }

        return self::PAUSED;
    }

    /**
     * Renews the pause time of our file, as WordPress ignores a .maintenance file older than 10 minutes.
     */
    public function refresh(): void
    {
        if ($this->isOurs()) {
            FileOps::putPrivateFile($this->path, $this->contents());
        }
    }

    /**
     * Ends the pause: deletes the .maintenance file only when it is ours.
     */
    public function end(): void
    {
        if ($this->isOurs()) {
            unlink($this->path);
        }
    }

    /**
     * Tells whether the .maintenance file exists and holds our marker.
     */
    private function isOurs(): bool
    {
        return is_file($this->path) && strpos((string) file_get_contents($this->path), self::MARKER) !== false;
    }

    /**
     * Returns the file content: the pause start time WordPress reads, and our marker.
     */
    private function contents(): string
    {
        return '<?php $upgrading = ' . ($this->clock)() . '; ' . self::MARKER . "\n";
    }
}
