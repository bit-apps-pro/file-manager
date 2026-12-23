<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Encryption\PartFormat;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestoreJobFixture.php';

/**
 * A restore of an encrypted backup decrypts its parts while it downloads them; a damaged part fails before anything live changes.
 *
 * @internal
 *
 * @coversNothing
 */
final class EncryptedRestoreTest extends TestCase
{
    use RestoreJobFixture;

    private const PASSPHRASE = 'the test passphrase 1';

    protected function setUp(): void
    {
        $this->setUpRestoreFixture(self::PASSPHRASE);
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testEncryptedBackupRestoresFilesAndTables(): void
    {
        $this->startRestore(['safetyBackup' => false]);

        $record = $this->runRestore();

        $this->assertSame([RestoreJobRecord::WAITING, RestoreJobRecord::DECIDE], [$record->status(), $record->phase()]);
        $this->assertSame(str_repeat('a', 600), file_get_contents($this->dir . '/site/wp-content/plugins/a/a.php'));
        $this->assertSame('added after the backup', file_get_contents($this->dir . '/site/wp-content/plugins/new.php'));
        $this->assertStringStartsWith('CREATE TABLE `bfmn', $this->tables()['wp_posts']);
    }

    public function testFlippedByteInEncryptedPartFailsBeforeAnyLiveChange(): void
    {
        $tree                        = $this->siteTree();
        $tables                      = $this->tables();
        $part                        = 'bit-file-manager-backups/example.com/' . $this->backupId . '/wp-content-001.zip.enc';
        $flipAt                      = PartFormat::HEAD_BYTES + 10;
        $this->storage->items[$part] = substr_replace($this->storage->items[$part], \chr(\ord($this->storage->items[$part][$flipAt]) ^ 1), $flipAt, 1);
        $this->startRestore(['safetyBackup' => false]);

        $record = $this->runRestore();

        $this->assertSame(RestoreJobRecord::FAILED, $record->status());
        $this->assertSame('The backup could not be downloaded: The backup part wp-content-001.zip.enc is damaged: a piece does not decrypt.', $record->message());
        $this->assertSame($tree, $this->siteTree());
        $this->assertSame($tables, $this->tables());
        $this->assertSame([], $this->tables('bfm'));
    }
}
