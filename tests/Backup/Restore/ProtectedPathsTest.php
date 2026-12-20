<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\ProtectedPaths;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../BackupTempDir.php';

/**
 * A restore never writes this plugin's folder, private job folders, or the uploads root guard files.
 *
 * @internal
 *
 * @coversNothing
 */
final class ProtectedPathsTest extends TestCase
{
    use BackupTempDir;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->writeFiles([
            'site/wp-content/plugins/file-manager/file-manager.php' => '<?php',
            'site/wp-content/uploads/2026/a.jpg'                    => 'a',
            'site/uploads-outside/2026/b.jpg'                       => 'b',
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testPrivateFolderNamesAreProtectedAtAnyDepth(): void
    {
        $paths = $this->insideContent();

        $this->assertTrue($paths->isProtected('wp-content', 'uploads/file-manager/.backupjobs'));
        $this->assertTrue($paths->isProtected('wp-content', 'uploads/file-manager/.backupjobs/restore.json'));
        $this->assertTrue($paths->isProtected('wp-content', 'a/.tmb/b.png'));
        $this->assertFalse($paths->isProtected('wp-content', 'uploads/file-manager/x.backupjobs'));
    }

    public function testPluginFolderAndBelowIsProtected(): void
    {
        $paths = $this->insideContent();

        $this->assertTrue($paths->isProtected('wp-content', 'plugins/file-manager'));
        $this->assertTrue($paths->isProtected('wp-content', 'plugins/file-manager/file-manager.php'));
        $this->assertFalse($paths->isProtected('wp-content', 'plugins/file-manager-pro/a.php'));
        $this->assertFalse($paths->isProtected('wp-content', 'plugins'));
    }

    public function testUploadsRootFilesAreProtectedOnlyAtTheRoot(): void
    {
        $paths = $this->insideContent();

        $this->assertTrue($paths->isProtected('wp-content', 'uploads/.htaccess'));
        $this->assertTrue($paths->isProtected('wp-content', 'uploads/index.php'));
        $this->assertFalse($paths->isProtected('wp-content', 'uploads/2026/.htaccess'));
        $this->assertFalse($paths->isProtected('wp-content', '.htaccess'));
    }

    public function testUploadsOutsideContentUseTheirOwnSource(): void
    {
        $paths = ProtectedPaths::forFolders($this->dir . '/site/wp-content', $this->dir . '/site/uploads-outside', $this->dir . '/site/wp-content/plugins/file-manager/');

        $this->assertTrue($paths->isProtected('uploads', '.htaccess'));
        $this->assertFalse($paths->isProtected('wp-content', 'uploads/.htaccess'));
        $this->assertTrue($paths->isProtected('uploads', '2026/.tmb'));
    }

    /**
     * Returns the protected paths of a site whose uploads sit inside wp-content.
     */
    private function insideContent(): ProtectedPaths
    {
        return ProtectedPaths::forFolders($this->dir . '/site/wp-content', $this->dir . '/site/wp-content/uploads', $this->dir . '/site/wp-content/plugins/file-manager/');
    }
}
