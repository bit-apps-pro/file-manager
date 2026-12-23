<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Providers\FileManager\Zip\FileOps;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() lets other code change the path and hides a failure before WordPress 6.7.

/**
 * Pauses the site with WordPress's own .maintenance file while the database is exported; it only ever touches a file it wrote itself.
 */
final class SitePause
{
    public const MARKER = '// bit-file-manager-backup';

    public const PAUSED = 'paused';

    public const BUSY = 'busy';

    public const NOT_WRITABLE = 'not_writable';

    /**
     * Request header that lets the backup's own requests through the pause.
     */
    public const KEY_HEADER = 'X-Bitapps-Fm-Pause-Key';

    private const KEY_SERVER_VAR = 'HTTP_X_BITAPPS_FM_PAUSE_KEY';

    private const KEY_PATTERN = "/hash_equals\\('([a-f0-9]{32})'/";

    private const VALID_KEY = '/^[a-f0-9]{32}$/D';

    private const FILE_TEMPLATE = <<<'PHP'
        <?php $upgrading = %d; if (hash_equals('%s', (string) ($_SERVER['%s'] ?? ''))) { $upgrading = 0; } %s

        PHP;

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
     * Returns the pause of this site: the .maintenance file in ABSPATH, timed by the system clock.
     */
    public static function forSite(): self
    {
        return new self(ABSPATH, 'time');
    }

    /**
     * Pauses the site (or renews our own pause after a lost request); BUSY when another .maintenance file exists (WordPress is updating), NOT_WRITABLE when the site folder is read-only. Only PAUSED changes anything.
     *
     * @param null|string $key 32 lower-case hex characters that pass the pause; null keeps our pause's key, or makes a random one
     *
     * @throws InvalidArgumentException when the key has another form, as it is written into a PHP file
     */
    public function begin(?string $key = null): string
    {
        if ($key !== null && !preg_match(self::VALID_KEY, $key)) {
            throw new InvalidArgumentException('The pause key must be 32 hex characters.');
        }

        $current = $this->key();
        if ($current !== null) {
            FileOps::putPrivateFile($this->path, $this->contents($key ?? $current));

            return self::PAUSED;
        }

        if (file_exists($this->path)) {
            return self::BUSY;
        }

        if (!wp_is_writable(\dirname($this->path))) {
            return self::NOT_WRITABLE;
        }

        $handle = FileOps::createPrivateFile($this->path, 'xb');

        try {
            FileOps::write($handle, $this->contents($key ?? bin2hex(random_bytes(16))));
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
        $key = $this->key();
        if ($key !== null) {
            FileOps::putPrivateFile($this->path, $this->contents($key));
        }
    }

    /**
     * Ends the pause: deletes the .maintenance file only when it is ours.
     */
    public function end(): void
    {
        if ($this->key() !== null) {
            unlink($this->path);
        }
    }

    /**
     * Returns the key of our running pause, or null when the site is not paused by us.
     */
    public function key(): ?string
    {
        $contents = is_file($this->path) ? (string) file_get_contents($this->path) : '';

        return strpos($contents, self::MARKER) !== false && preg_match(self::KEY_PATTERN, $contents, $match) ? $match[1] : null;
    }

    /**
     * Returns the file content: the pause start time WordPress reads, reset to 0 for a request that sends the key, and our marker.
     */
    private function contents(string $key): string
    {
        return \sprintf(self::FILE_TEMPLATE, ($this->clock)(), $key, self::KEY_SERVER_VAR, self::MARKER);
    }
}
