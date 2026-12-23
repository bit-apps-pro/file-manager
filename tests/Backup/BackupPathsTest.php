<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\BackupPaths;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Backup IDs and paths on the drive: strict allow-lists, so no input can point outside a backup folder.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupPathsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testIsoTimeReadsTheId(): void
    {
        $this->assertSame('2026-12-20T15:30:00Z', BackupId::isoTime('20261220-153000-a1b2c3'));
        $this->assertSame(gmdate('Y-m-d\\TH:i:s\\Z', 1797762600), BackupId::isoTime(BackupId::create(1797762600)));
        $this->expectException(InvalidArgumentException::class);
        BackupId::isoTime('../20261220-153000-a1b2c3');
    }

    public function testCreateHasTheFormAndUtcTime(): void
    {
        $id = BackupId::create(1797762600);

        $this->assertMatchesRegularExpression('/^20261220-\d{6}-[a-f0-9]{6}$/', $id);
        $this->assertStringStartsWith(gmdate('Ymd-His', 1797762600), $id);
        $this->assertTrue(BackupId::isValid($id));
        $this->assertNotSame($id, BackupId::create(1797762600));
    }

    public static function badIds(): array
    {
        return [
            'traversal'        => ['../x'],
            'upper hex'        => ['20261220-153000-ABCDEF'],
            'trailing slash'   => ['20261220-153000-a1b2c3/'],
            'trailing newline' => ["20261220-153000-a1b2c3\n"],
            'nul byte'         => ["20261220-153000-a1b2c3\0"],
            'empty'            => [''],
            'dot dot'          => ['..'],
            'leading parent'   => ['../20261220-153000-a1b2c3'],
        ];
    }

    #[DataProvider('badIds')]
    public function testInvalidIdsRefused(string $id): void
    {
        $this->assertFalse(BackupId::isValid($id));
        $this->expectException(InvalidArgumentException::class);
        BackupId::assertValid($id);
    }

    public static function siteUrls(): array
    {
        return [
            'plain'           => ['https://Example.com', 'example.com'],
            'sub folder'      => ['https://example.com/blog/', 'example.com_blog'],
            'deep folder'     => ['https://example.com/a/b', 'example.com_a_b'],
            'port'            => ['http://localhost:8080', 'localhost-8080'],
            'punycode'        => ['https://xn--bcher-kva.example', 'xn--bcher-kva.example'],
            'odd path'        => ['https://example.com/my site!', 'example.com_my-site'],
            'dots in path'    => ['https://example.com/..', 'example.com_..'],
            'nothing usable'  => ['https:///', 'site'],
        ];
    }

    #[DataProvider('siteUrls')]
    public function testSiteFolder(string $url, string $folder): void
    {
        $this->assertSame($folder, BackupPaths::siteFolder($url));
    }

    public function testPartNames(): void
    {
        $this->assertSame('wp-content-001.zip', BackupPaths::partName('wp-content', 1));
        $this->assertSame('database-012.zip', BackupPaths::partName('database', 12));
        $this->assertTrue(BackupPaths::isPartName('uploads-12345.zip'));
        $this->assertTrue(BackupPaths::isBackupFile('manifest.json'));
        $this->assertFalse(BackupPaths::isPartName('plugins-001.zip'));
    }

    public function testUnknownSourceHasNoPartName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupPaths::partName('../x', 1);
    }

    public function testRemotePathIsBuiltFromCheckedParts(): void
    {
        $this->assertSame('bit-file-manager-backups/example.com/20261220-153000-a1b2c3/database-001.zip', BackupPaths::remotePath('example.com', '20261220-153000-a1b2c3', 'database-001.zip'));
        $this->assertSame('bit-file-manager-backups/example.com/20261220-153000-a1b2c3', BackupPaths::remotePath('example.com', '20261220-153000-a1b2c3'));
        $this->assertSame('bit-file-manager-backups/example.com', BackupPaths::siteRoot('example.com'));
    }

    public static function badFiles(): array
    {
        return [
            'parent manifest'  => ['../manifest.json'],
            'backslash'        => ['..\\x.zip'],
            'absolute'         => ['/etc/passwd'],
            'part then parent' => ['database-001.zip/../../x'],
            'nul byte'         => ["database-001.zip\0"],
            'encoded parent'   => ['%2e%2e%2fdatabase-001.zip'],
            'upper case'       => ['Database-001.zip'],
            'trailing newline' => ["manifest.json\n"],
            'folder'           => ['database-001.zip/'],
        ];
    }

    #[DataProvider('badFiles')]
    public function testRemotePathRefusesTraversalInTheFile(string $file): void
    {
        $this->assertFalse(BackupPaths::isBackupFile($file));
        $this->expectException(InvalidArgumentException::class);
        BackupPaths::remotePath('example.com', '20261220-153000-a1b2c3', $file);
    }

    public function testRemotePathRefusesTraversalInTheId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupPaths::remotePath('example.com', '../20261220-153000-a1b2c3', 'manifest.json');
    }

    public static function badSiteFolders(): array
    {
        return [['..'], ['.'], ['a/b'], [''], ['A'], ["x\n"]];
    }

    #[DataProvider('badSiteFolders')]
    public function testRemotePathRefusesBadSiteFolder(string $site): void
    {
        $this->expectException(InvalidArgumentException::class);
        BackupPaths::remotePath($site, '20261220-153000-a1b2c3');
    }

    public function testEncryptedPartName(): void
    {
        $this->assertSame('database-001.zip.enc', BackupPaths::partName('database', 1, true));
        $this->assertTrue(BackupPaths::isBackupFile('database-001.zip.enc'));
        $this->assertTrue(BackupPaths::isEncryptedPart('wp-content-002.zip.enc'));
        $this->assertFalse(BackupPaths::isEncryptedPart('wp-content-002.zip'));
        $this->assertFalse(BackupPaths::isBackupFile('database-001.enc'));
        $this->assertFalse(BackupPaths::isBackupFile('database-001.zip.enc.zip'));
    }
}
