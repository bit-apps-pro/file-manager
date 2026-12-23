<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\Files\SkipRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a backup always leaves out (caches, other backups, this plugin's private folders) and the admin's patterns, per item.
 *
 * @internal
 *
 * @coversNothing
 */
final class SkipRulesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public static function alwaysCases(): array
    {
        return [
            'cache folder'          => ['wp-content/cache', true],
            'similar name kept'     => ['wp-content/cached.txt', false],
            'updraft'               => ['wp-content/updraft', true],
            'backwpup in uploads'   => ['wp-content/uploads/backwpup-12ab-backups', true],
            'glob stays in a part'  => ['wp-content/uploads/backwpup-1/x', false],
            'normal upload kept'    => ['wp-content/uploads/2026/12/a.jpg', false],
            'plugin kept'           => ['wp-content/plugins/file-manager/x.php', false],
        ];
    }

    #[DataProvider('alwaysCases')]
    public function testAlwaysSkippedFolders(string $path, bool $skipped): void
    {
        $this->assertSame($skipped, (new SkipRules([], [], 'wp-content/uploads'))->skips($path));
    }

    public function testUploadsRulesFollowTheUploadsFolder(): void
    {
        $rules = new SkipRules([], [], 'uploads');

        $this->assertTrue($rules->skips('uploads/backupbuddy_backups'));
        $this->assertFalse($rules->skips('wp-content/uploads/backupbuddy_backups'));
    }

    public function testPluginPrivateFoldersSkipped(): void
    {
        $rules = new SkipRules([], ['wp-content/uploads/file-manager/.backupjobs', 'wp-content/uploads/file-manager/.zipjobs'], 'wp-content/uploads');

        $this->assertTrue($rules->skips('wp-content/uploads/file-manager/.backupjobs'));
        $this->assertTrue($rules->skips('wp-content/uploads/file-manager/.zipjobs'));
        $this->assertFalse($rules->skips('wp-content/uploads/file-manager/notes.txt'));
    }

    public function testAdminGlobCrossesFolders(): void
    {
        $rules = new SkipRules(['*.log', 'wp-content/uploads/videos'], [], 'wp-content/uploads');

        $this->assertTrue($rules->skips('wp-content/a/b/debug.log'));
        $this->assertTrue($rules->skips('wp-content/uploads/videos'));
        $this->assertFalse($rules->skips('wp-content/uploads/videos-old/a.mp4'));
    }

    public function testExtraPathsFromTheFilter(): void
    {
        $rules = new SkipRules([], [], 'wp-content/uploads', ['wp-content/my-cache']);

        $this->assertTrue($rules->skips('wp-content/my-cache'));
    }
}
