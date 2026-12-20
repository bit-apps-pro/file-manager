<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Live;

use BitApps\FM\Backup\BackupCatalog;
use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Backup\BackupJobFixture;
use BitApps\FM\Tests\Drive\CurlHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Drive/CurlHttpTransport.php';
require_once __DIR__ . '/../Backup/BackupJobFixture.php';

/**
 * A full backup to a real S3-compatible server, then list, relay and delete; skipped unless BITFM_S3_LIVE_* is set (see llm-tools minio-test-up.sh).
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupLiveTest extends TestCase
{
    use BackupJobFixture;

    private const BIG_FILE_BYTES = 12 * 1024 * 1024;

    private const PART_BYTES = 20 * 1024 * 1024;

    private const BACKUP_ROOT = 'bit-file-manager-backups/';

    private string $siteFolder = '';

    private ?Storage $live = null;

    protected function setUp(): void
    {
        if (getenv('BITFM_S3_LIVE_ENDPOINT') === false) {
            $this->markTestSkipped('Set BITFM_S3_LIVE_* (start one with minio-test-up.sh) to run the live backup test.');
        }

        $this->setUpBackupFixture();
        $this->siteFolder = 'live-' . bin2hex(random_bytes(4));
        $this->writeFiles(['site/wp-content/uploads/2026/big.bin' => random_bytes(self::BIG_FILE_BYTES)]);
    }

    protected function tearDown(): void
    {
        if ($this->siteFolder === '') {
            return;
        }

        $this->driveStorage()->deleteFolder(self::BACKUP_ROOT . $this->siteFolder);
        $this->tearDownBackupFixture();
    }

    public function testBackupListRelayAndDelete(): void
    {
        $this->jobs()->start(new BackupOptions($this->driveId, true, true, false, false, false, [], self::PART_BYTES));
        $record = $this->runToEnd();

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status(), $record->message());

        $catalog = $this->catalog();
        $backups = $catalog->list();
        $this->assertCount(1, $backups);
        $summary = $backups[0]->toPublicArray();
        $this->assertSame('complete', $summary['status']);
        $this->assertGreaterThan(self::BIG_FILE_BYTES, $summary['size']);

        $manifest = json_decode($this->relay($catalog, $summary['id'], 'manifest.json'), true);
        foreach ($manifest['parts'] as $part) {
            $this->assertSame($part['sha256'], hash('sha256', $this->relay($catalog, $summary['id'], $part['file'])), $part['file']);
        }

        $catalog->delete($summary['id']);
        $this->assertSame([], $catalog->list());
    }

    /**
     * Returns the real S3 storage of the live server.
     */
    private function driveStorage(): Storage
    {
        return $this->live ??= (new StorageFactory(new SecretBox('live'), static fn (bool $insecure): CurlHttpTransport => new CurlHttpTransport()))
            ->forSettings('s3', [
                'endpoint'      => getenv('BITFM_S3_LIVE_ENDPOINT'),
                'region'        => getenv('BITFM_S3_LIVE_REGION') ?: 'us-east-1',
                'bucket'        => getenv('BITFM_S3_LIVE_BUCKET'),
                'pathStyle'     => true,
                'allowInsecure' => true,
            ], ['accessKey' => getenv('BITFM_S3_LIVE_ACCESS_KEY'), 'secretKey' => getenv('BITFM_S3_LIVE_SECRET_KEY')]);
    }

    /**
     * Returns the unique site folder of this run.
     */
    private function siteFolderName(): string
    {
        return $this->siteFolder;
    }

    /**
     * Returns the backup catalog of this run's site folder.
     */
    private function catalog(): BackupCatalog
    {
        return new BackupCatalog($this->driveStorage(), $this->siteFolder, new DriveTempFolder($this->dir . '/temp'));
    }

    /**
     * Returns the bytes of one backup file, sent through the relay.
     */
    private function relay(BackupCatalog $catalog, string $backupId, string $file): string
    {
        $bytes = '';
        $catalog->relay($backupId, $file, static function (string $chunk) use (&$bytes): void {
            $bytes .= $chunk;
        });

        return $bytes;
    }
}
