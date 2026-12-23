<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Restore\RestorePath;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zip entry names from a backup part are untrusted: only plain relative names inside the part's own layout pass.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestorePathTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public static function unsafeNames(): array
    {
        return [
            'parent'              => ['wp-content', '../x'],
            'parent inside'       => ['wp-content', 'plugins/../../x'],
            'absolute'            => ['wp-content', '/etc/passwd'],
            'backslash'           => ['uploads', 'a\\..\\x'],
            'drive letter'        => ['wp-content', 'C:/x'],
            'nul'                 => ['wp-content', "a\0b"],
            'control character'   => ['wp-content', "a\nb"],
            'empty segment'       => ['wp-content', 'a//b'],
            'dot segment'         => ['wp-content', './a'],
            'dot inside'          => ['wp-content', 'a/./b'],
            'empty'               => ['wp-content', ''],
            'only a slash'        => ['wp-content', '/'],
            'too long'            => ['wp-content', str_repeat('a', 4097)],
            'broken utf-8'        => ['wp-content', "a\xC3("],
            'sql outside folder'  => ['database', '000001.sql'],
            'php in database'     => ['database', 'database/x.php'],
            'database traversal'  => ['database', 'database/../000001.sql'],
            'unknown source'      => ['core', 'wp-admin/index.php'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function testRefuses(string $sourceId, string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        RestorePath::check($sourceId, $name);
    }

    public function testAcceptsPlainNamesAndKeepsThem(): void
    {
        $this->assertSame('themes/a b/ü.php', RestorePath::check('wp-content', 'themes/a b/ü.php'));
        $this->assertSame('2026/photo.jpg', RestorePath::check('uploads', '2026/photo.jpg'));
        $this->assertSame('database/000001.sql', RestorePath::check('database', 'database/000001.sql'));
    }

    public function testFolderNamesLoseTheirTrailingSlash(): void
    {
        $this->assertSame('plugins/a', RestorePath::check('wp-content', 'plugins/a/'));
        $this->assertSame('database', RestorePath::check('database', 'database/'));
    }

    public function testLongestAllowedNamePasses(): void
    {
        $this->assertSame(str_repeat('a', 4096), RestorePath::check('wp-content', str_repeat('a', 4096)));
    }
}
