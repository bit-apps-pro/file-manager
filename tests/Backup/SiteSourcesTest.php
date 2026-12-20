<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\Files\SiteSources;
use BitApps\FM\Backup\Files\SourceRoot;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Where backup files come from: wp-content and uploads outside it, never one file twice.
 *
 * @internal
 *
 * @coversNothing
 */
final class SiteSourcesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->dir = sys_get_temp_dir() . '/bfm-src-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->dir);
    }

    public function testOnlyWpContentAndOutsideUploadsAreSources(): void
    {
        $this->files(['site/wp-settings.php', 'site/wp-config.php', 'site/index.php', 'site/wp-content/a.php', 'media/x.jpg']);
        $sites = new SiteSources($this->dir . '/site/wp-content', $this->dir . '/media');

        $this->assertSame(
            [['wp-content', $this->dir . '/site/wp-content', 'wp-content'], ['uploads', $this->dir . '/media', 'uploads']],
            self::summary($sites->for(self::options(true)))
        );
    }

    public function testUploadsInsideContentIsPartOfWpContent(): void
    {
        $sources = $this->standardSite()->for(self::options(true));

        $this->assertSame([['wp-content', $this->dir . '/site/wp-content', 'wp-content']], self::summary($sources));
    }

    public function testNoFilesMeansNoSources(): void
    {
        $this->assertSame([], $this->standardSite()->for(self::options(false)));
    }

    public function testSitePathsUseTheLogicalNames(): void
    {
        $this->files(['site/wp-config.php', 'site/wp-content/p.php', 'media/x.jpg']);
        $sites = new SiteSources($this->dir . '/site/wp-content', $this->dir . '/media');

        $this->assertSame('wp-content/p.php', $sites->sitePath($this->dir . '/site/wp-content/p.php'));
        $this->assertSame('uploads/x.jpg', $sites->sitePath($this->dir . '/media/x.jpg'));
        $this->assertNull($sites->sitePath($this->dir . '/site/wp-config.php'));
        $this->assertNull($sites->sitePath('/etc/passwd'));
        $this->assertSame('uploads', $sites->uploadsPrefix());
        $this->assertSame('wp-content/uploads', $this->standardSite()->uploadsPrefix());
    }

    public function testSourcesNeverOverlap(): void
    {
        $this->files(['site/wp-content/p/x.php', 'site/wp-content/uploads/y.jpg', 'media/z.jpg']);
        $sources = (new SiteSources($this->dir . '/site/wp-content', $this->dir . '/media'))->for(self::options(true));
        $files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $owners = array_filter($sources, static fn (SourceRoot $s): bool => $s->owns($file->getPathname()));
            $this->assertCount(1, $owners, $file->getPathname());
        }
    }

    private function standardSite(): SiteSources
    {
        $this->files(['site/wp-settings.php', 'site/wp-config.php', 'site/index.php', 'site/wp-admin/index.php', 'site/wp-content/plugins/p.php', 'site/wp-content/uploads/a.jpg']);

        return new SiteSources($this->dir . '/site/wp-content', $this->dir . '/site/wp-content/uploads');
    }

    private function files(array $paths): void
    {
        foreach ($paths as $path) {
            $full = $this->dir . '/' . $path;
            if (!is_dir(\dirname($full))) {
                mkdir(\dirname($full), 0700, true);
            }

            file_put_contents($full, 'x');
        }
    }

    private static function options(bool $files): BackupOptions
    {
        return new BackupOptions(1, true, $files, false, [], 1048576);
    }

    private static function summary(array $sources): array
    {
        return array_map(static fn (SourceRoot $s): array => [$s->id(), $s->root(), $s->prefix()], $sources);
    }
}
