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
     * Pauses the site (or renews our own pause after a lost request); returns false, and changes nothing, when another .maintenance file exists (WordPress is updating).
     */
    public function begin(): bool
    {
        if ($this->isOurs()) {
            $this->refresh();

            return true;
        }

        if (file_exists($this->path)) {
            return false;
        }

        $handle = FileOps::createPrivateFile($this->path, 'xb');

        try {
            FileOps::write($handle, $this->contents());
        } finally {
            FileOps::close($handle);
        }

        return true;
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
