<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Job\SitePause;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BackupTempDir.php';

/**
 * The maintenance file that pauses the site during the database export: only ours is written, refreshed or removed.
 *
 * @internal
 *
 * @coversNothing
 */
final class SitePauseTest extends TestCase
{
    use BackupTempDir;

    private int $now = 1797760800;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testBeginWritesMarkedFile(): void
    {
        $this->assertSame(SitePause::PAUSED, $this->pause()->begin());

        $this->assertSame('<?php $upgrading = 1797760800; ' . SitePause::MARKER . "\n", file_get_contents($this->dir . '/.maintenance'));
    }

    public function testBeginLeavesForeignFileAlone(): void
    {
        file_put_contents($this->dir . '/.maintenance', '<?php $upgrading = 1;');

        $this->assertSame(SitePause::BUSY, $this->pause()->begin());
        $this->assertSame('<?php $upgrading = 1;', file_get_contents($this->dir . '/.maintenance'));
    }

    public function testBeginInAFolderItCannotWriteIsNotWritable(): void
    {
        chmod($this->dir, 0555);

        try {
            $this->assertSame(SitePause::NOT_WRITABLE, $this->pause()->begin());
            $this->assertFileDoesNotExist($this->dir . '/.maintenance');
        } finally {
            chmod($this->dir, 0700);
        }
    }

    public function testEndOnlyRemovesOurFile(): void
    {
        file_put_contents($this->dir . '/.maintenance', '<?php $upgrading = 1;');
        $this->pause()->end();
        $this->assertFileExists($this->dir . '/.maintenance');

        unlink($this->dir . '/.maintenance');
        $this->pause()->begin();
        $this->pause()->end();
        $this->assertFileDoesNotExist($this->dir . '/.maintenance');
    }

    public function testRefreshUpdatesTime(): void
    {
        $this->pause()->begin();
        $this->now += 300;

        $this->pause()->refresh();

        $this->assertStringContainsString('$upgrading = 1797761100;', (string) file_get_contents($this->dir . '/.maintenance'));
    }

    public function testRefreshLeavesForeignFileAlone(): void
    {
        file_put_contents($this->dir . '/.maintenance', '<?php $upgrading = 1;');

        $this->pause()->refresh();

        $this->assertSame('<?php $upgrading = 1;', file_get_contents($this->dir . '/.maintenance'));
    }

    /**
     * Returns a pause over the temp folder as ABSPATH.
     */
    private function pause(): SitePause
    {
        return new SitePause($this->dir . '/', fn (): int => $this->now);
    }
}
