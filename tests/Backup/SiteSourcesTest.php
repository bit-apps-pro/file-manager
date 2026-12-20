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
 * Where backup files come from: wp-content, uploads outside it, core and wp-config.php, never one file twice.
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

    public function testDefaultIsWpContentOnly(): void
    {
        $sources = $this->standardSite()->for(self::options(false, false));

        $this->assertSame([['wp-content', $this->dir . '/site/wp-content', 'wp-content']], self::summary($sources));
    }

    public function testUploadsOutsideContentIsItsOwnSource(): void
    {
        $this->files(['site/wp-settings.php', 'site/wp-content/a.php', 'media/x.jpg']);
        $sites = new SiteSources($this->dir . '/site', $this->dir . '/site/wp-content', $this->dir . '/media', null);

        $this->assertSame(
            [['wp-content', $this->dir . '/site/wp-content', 'wp-content'], ['uploads', $this->dir . '/media', 'uploads']],
            self::summary($sites->for(self::options(false, false)))
        );
    }

    public function testCoreExcludesContentUploadsAndConfig(): void
    {
        $sources = $this->standardSite()->for(self::options(true, false));
        $core    = $sources[1];

        $this->assertSame('core', $core->id());
        $this->assertFalse($core->owns($this->dir . '/site/wp-content/plugins/p.php'));
        $this->assertFalse($core->owns($this->dir . '/site/wp-config.php'));
        $this->assertTrue($core->owns($this->dir . '/site/wp-admin/index.php'));
        $this->assertSame('wp-admin/index.php', $core->sitePath('wp-admin/index.php'));
    }

    public function testWpConfigInsideAbspathIsFound(): void
    {
        $this->standardSite();

        $this->assertSame($this->dir . '/site/wp-config.php', SiteSources::findWpConfig($this->dir . '/site/'));
    }

    public function testWpConfigAboveAbspathIsFound(): void
    {
        $this->files(['site/wp-settings.php', 'wp-config.php']);

        $this->assertSame($this->dir . '/wp-config.php', SiteSources::findWpConfig($this->dir . '/site/'));
    }

    public function testWpConfigAboveIsIgnoredWhenParentHasWpSettings(): void
    {
        $this->files(['site/wp-settings.php', 'wp-config.php', 'wp-settings.php']);

        $this->assertNull(SiteSources::findWpConfig($this->dir . '/site/'));
    }

    public function testConfigSourceHoldsOnlyWpConfig(): void
    {
        $sources = $this->standardSite()->for(self::options(false, true));
        $config  = $sources[1];

        $this->assertSame('config', $config->id());
        $this->assertTrue($config->owns($this->dir . '/site/wp-config.php'));
        $this->assertFalse($config->owns($this->dir . '/site/index.php'));
    }

    public function testSitePathsUseTheLogicalNames(): void
    {
        $this->files(['site/wp-settings.php', 'site/wp-config.php', 'site/wp-content/p.php', 'media/x.jpg']);
        $sites = new SiteSources($this->dir . '/site', $this->dir . '/site/wp-content', $this->dir . '/media', $this->dir . '/site/wp-config.php');

        $this->assertSame('wp-content/p.php', $sites->sitePath($this->dir . '/site/wp-content/p.php'));
        $this->assertSame('uploads/x.jpg', $sites->sitePath($this->dir . '/media/x.jpg'));
        $this->assertSame('wp-config.php', $sites->sitePath($this->dir . '/site/wp-config.php'));
        $this->assertSame('index.php', $sites->sitePath($this->dir . '/site/index.php'));
        $this->assertNull($sites->sitePath('/etc/passwd'));
        $this->assertSame('uploads', $sites->uploadsPrefix());
        $this->assertSame('wp-content/uploads', $this->standardSite()->uploadsPrefix());
    }

    public function testSourcesNeverOverlap(): void
    {
        $this->files(['site/wp-settings.php', 'site/index.php', 'site/wp-config.php', 'site/wp-admin/a.php', 'site/wp-content/p/x.php', 'site/files/y.jpg']);
        $sites   = new SiteSources($this->dir . '/site', $this->dir . '/site/wp-content', $this->dir . '/site/files', $this->dir . '/site/wp-config.php');
        $sources = $sites->for(self::options(true, true));
        $files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir . '/site', FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $owners = array_filter($sources, static fn (SourceRoot $s): bool => $s->owns($file->getPathname()));
            $this->assertCount(1, $owners, $file->getPathname());
        }
    }

    private function standardSite(): SiteSources
    {
        $this->files(['site/wp-settings.php', 'site/wp-config.php', 'site/index.php', 'site/wp-admin/index.php', 'site/wp-content/plugins/p.php', 'site/wp-content/uploads/a.jpg']);

        return new SiteSources($this->dir . '/site/', $this->dir . '/site/wp-content', $this->dir . '/site/wp-content/uploads', $this->dir . '/site/wp-config.php');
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

    private static function options(bool $core, bool $wpConfig): BackupOptions
    {
        return new BackupOptions(1, true, true, $core, $wpConfig, false, [], 1048576);
    }

    private static function summary(array $sources): array
    {
        return array_map(static fn (SourceRoot $s): array => [$s->id(), $s->root(), $s->prefix()], $sources);
    }
}
