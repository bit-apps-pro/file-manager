<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\Encryption\KeyParams;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../Drive/InMemoryStorage.php';
require_once __DIR__ . '/BackupTempDir.php';
require_once __DIR__ . '/../../backend/functions/global.php';

/**
 * The backups of a site on a drive: list, delete, link and relay; only files of a backup ever leave the drive.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupCatalogTest extends TestCase
{
    use BackupTempDir;

    private const ROOT = 'bit-file-manager-backups/example.com/';

    private const OLD = '20261219-090000-aaaaaa';

    private const NEW = '20261220-153000-a1b2c3';

    private InMemoryStorage $storage;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->storage = new InMemoryStorage();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testListsNewestFirstWithSummary(): void
    {
        $this->addBackup(self::OLD, ['database-001.zip' => 'old-db']);
        $this->addBackup(self::NEW, ['database-001.zip' => 'dbdata', 'wp-content-001.zip' => 'files!!']);

        $backups = array_map(static fn ($summary): array => $summary->toPublicArray(), $this->catalog()->list());

        $this->assertSame([self::NEW, self::OLD], array_column($backups, 'id'));
        $this->assertSame('2026-12-20T15:30:00Z', $backups[0]['createdAt']);
        $this->assertSame('complete', $backups[0]['status']);
        $this->assertSame(13, $backups[0]['size']);
        $this->assertSame(['database' => true, 'files' => true], $backups[0]['contents']);
        $this->assertSame(2, $backups[0]['warningCount']);
        $this->assertSame(1, $backups[0]['format']);
        $this->assertFalse($backups[0]['encrypted']);
        $this->assertSame(['manifest.json', 'database-001.zip', 'wp-content-001.zip'], array_column($backups[0]['files'], 'name'));
        $this->assertSame([], glob($this->dir . '/temp/drv-*'));
    }

    public function testDriveWithoutBackupFolderListsNoBackups(): void
    {
        $this->storage->listError = new StorageException('The file or folder was not found.', 404);

        $this->assertSame([], $this->catalog()->list());
    }

    public function testListErrorOnExistingBackupFolderStillShows(): void
    {
        $this->addBackup(self::OLD, ['database-001.zip' => 'old-db']);
        $this->storage->listError = new StorageException('Access denied by the service.', 403);

        $this->expectExceptionMessage('Access denied by the service.');
        $this->catalog()->list();
    }

    public function testSummaryShowsEncrypted(): void
    {
        $this->addBackup(self::NEW, ['database-001.zip.enc' => 'sealed'], ['encryption' => KeyParams::create()->withKeyCheck(str_repeat('k', 32))->toArray()]);

        $backup = $this->catalog()->list()[0]->toPublicArray();

        $this->assertTrue($backup['encrypted']);
        $this->assertSame(Manifest::FORMAT_ENCRYPTED, $backup['format']);
    }

    public function testFolderWithoutManifestIsIncomplete(): void
    {
        $this->storage->add(self::ROOT . self::NEW . '/database-001.zip', 'abc');
        $this->storage->add(self::ROOT . self::NEW . '/notes.txt', 'zz');

        $backup = $this->catalog()->list()[0]->toPublicArray();

        $this->assertSame('incomplete', $backup['status']);
        $this->assertSame('2026-12-20T15:30:00Z', $backup['createdAt']);
        $this->assertSame([['name' => 'database-001.zip', 'size' => 3]], $backup['files']);
        $this->assertSame(3, $backup['size']);
        $this->assertNull($backup['format']);
    }

    public function testForeignFoldersIgnored(): void
    {
        $this->addBackup(self::NEW, ['database-001.zip' => 'db']);
        $this->storage->add('bit-file-manager-backups/other.com/' . self::OLD . '/manifest.json', '{}');
        $this->storage->add(self::ROOT . 'readme.txt', 'hi');

        $this->assertSame([self::NEW], array_map(static fn ($s) => $s->toPublicArray()['id'], $this->catalog()->list()));
    }

    public function testListIgnoresFolderNamesThatAreNotIds(): void
    {
        foreach (['..', 'x', self::NEW . 'x'] as $name) {
            $this->storage->add(self::ROOT . $name . '/database-001.zip', 'db');
        }

        $this->assertSame([], $this->catalog()->list());
    }

    public function testDeleteRemovesOnlyThatBackup(): void
    {
        $this->addBackup(self::OLD, ['database-001.zip' => 'a']);
        $this->addBackup(self::NEW, ['database-001.zip' => 'b']);

        $this->catalog()->delete(self::OLD);

        $this->assertSame([self::NEW], array_map(static fn ($s) => $s->toPublicArray()['id'], $this->catalog()->list()));
    }

    public static function badIds(): array
    {
        return ['parent' => ['../x'], 'nested parent' => ['x/../../y'], 'backslash' => ['..\\x'], 'empty' => [''], 'id then parent' => [self::NEW . '/..'], 'trailing newline' => [self::NEW . "\n"]];
    }

    #[DataProvider('badIds')]
    public function testDeleteRefusesBadIds(string $id): void
    {
        try {
            $this->catalog()->delete($id);
            $this->fail('A bad backup ID must be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame([], $this->storage->calls);
        }
    }

    #[DataProvider('badIds')]
    public function testLinkAndRelayRefuseBadIds(string $id): void
    {
        foreach ([fn () => $this->catalog()->link($id, 'manifest.json'), fn () => $this->catalog()->relay($id, 'manifest.json', static function (): void {
        })] as $call) {
            try {
                $call();
                $this->fail('A bad backup ID must be refused.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame([], $this->storage->calls);
            }
        }
    }

    public function testOnlyManifestPartsCanBeDownloaded(): void
    {
        $this->addBackup(self::NEW, ['database-001.zip' => 'db']);
        $this->storage->add(self::ROOT . self::NEW . '/uploads-001.zip', 'not in the manifest');
        $this->storage->linkBase                                           = 'https://drive.example/';

        $this->assertSame('https://drive.example/' . self::ROOT . self::NEW . '/database-001.zip', $this->catalog()->link(self::NEW, 'database-001.zip'));
        $this->assertSame('https://drive.example/' . self::ROOT . self::NEW . '/manifest.json', $this->catalog()->link(self::NEW, 'manifest.json'));
        foreach (['uploads-001.zip', '../' . self::OLD . '/database-001.zip', 'state.json'] as $file) {
            try {
                $this->catalog()->link(self::NEW, $file);
                $this->fail('A file outside the manifest must be refused: ' . $file);
            } catch (InvalidArgumentException $e) {
                $this->assertSame(0, $this->storage->callCount('temporaryLink') - 2);
            }
        }
    }

    public function testChangedManifestCannotPointOutside(): void
    {
        $evil = '../../other-site/' . self::OLD . '/database-001.zip';
        $this->storage->add(self::ROOT . self::NEW . '/manifest.json', (string) json_encode([
            'format' => 1, 'id' => self::NEW, 'parts' => [['file' => $evil, 'source' => 'database', 'size' => 2, 'sha256' => str_repeat('a', 64)]],
        ]));
        $this->storage->add('bit-file-manager-backups/other-site/' . self::OLD . '/database-001.zip', 'secret');

        $this->assertSame('incomplete', $this->catalog()->list()[0]->toPublicArray()['status']);
        $this->expectException(InvalidArgumentException::class);
        $this->catalog()->relay(self::NEW, $evil, static function (): void {
        });
    }

    public function testManifestOfAnotherBackupMakesItIncomplete(): void
    {
        $this->addBackup(self::OLD, ['database-001.zip' => 'db']);
        $this->storage->add(self::ROOT . self::NEW . '/manifest.json', $this->storage->items[self::ROOT . self::OLD . '/manifest.json']);

        $this->assertSame('incomplete', $this->catalog()->list()[0]->toPublicArray()['status']);
    }

    public function testRelayStreamsInChunksAndCleansTemp(): void
    {
        $content = str_repeat('0123456789', 25);
        $this->addBackup(self::NEW, ['database-001.zip' => $content]);
        $chunks = [];
        $sizes  = [];

        $this->catalog(100)->relay(self::NEW, 'database-001.zip', function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
            $this->assertSame([], glob($this->dir . '/temp/drv-*'));
        }, function (int $size) use (&$sizes): void {
            $sizes[] = $size;
        });

        $this->assertSame([100, 100, 50], array_map('strlen', $chunks));
        $this->assertSame($content, implode('', $chunks));
        $this->assertSame([250], $sizes);
        $this->assertSame([], glob($this->dir . '/temp/drv-*'));
        $this->assertSame(3, $this->storage->callCount('downloadRange'));
    }

    public function testRelayCleansTempWhenOutputFails(): void
    {
        $this->addBackup(self::NEW, ['database-001.zip' => str_repeat('x', 250)]);

        try {
            $this->catalog(100)->relay(self::NEW, 'database-001.zip', static function (): void {
                throw new RuntimeException('client gone');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('client gone', $e->getMessage());
        }

        $this->assertSame([], glob($this->dir . '/temp/drv-*'));
    }

    /**
     * Returns a catalog of the test site with a small relay chunk.
     */
    private function catalog(int $relayChunk = BackupCatalog::RELAY_CHUNK): BackupCatalog
    {
        return new BackupCatalog($this->storage, 'example.com', new DriveTempFolder($this->dir . '/temp'), $relayChunk);
    }

    /**
     * Stores a complete backup: its parts and a manifest that lists them.
     *
     * @param array<string, string> $parts
     */
    private function addBackup(string $id, array $parts, array $extra = []): void
    {
        $listed = [];
        foreach ($parts as $file => $content) {
            $this->storage->add(self::ROOT . $id . '/' . $file, $content);
            $listed[]                                             = ['file' => $file, 'source' => explode('-', $file)[0] === 'wp' ? 'wp-content' : 'database', 'size' => \strlen($content), 'sha256' => hash('sha256', $content)];
        }

        $manifest = Manifest::build([
            'id'           => $id,
            'createdAt'    => substr($id, 0, 4) . '-' . substr($id, 4, 2) . '-' . substr($id, 6, 2) . 'T' . substr($id, 9, 2) . ':' . substr($id, 11, 2) . ':' . substr($id, 13, 2) . 'Z',
            'contents'     => ['database' => true, 'files' => true],
            'parts'        => $listed,
            'warnings'     => ['a', 'b'],
            'warningCount' => 2,
        ] + $extra);
        $this->storage->add(self::ROOT . $id . '/manifest.json', $manifest->toJson());
    }
}
