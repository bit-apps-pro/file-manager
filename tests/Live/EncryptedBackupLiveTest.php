<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Live;

use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\Encryption\BackupEncryption;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\Storage\StorageItem;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Backup\Restore\RestoreJobFixture;
use BitApps\FM\Tests\Drive\CurlHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Drive/CurlHttpTransport.php';
require_once __DIR__ . '/../Backup/Restore/RestoreJobFixture.php';

/**
 * An encrypted backup to a real S3-compatible server, then a restore that is kept, and a wrong passphrase refused; skipped unless BITFM_S3_LIVE_* is set (see llm-tools minio-test-up.sh).
 *
 * @internal
 *
 * @coversNothing
 */
final class EncryptedBackupLiveTest extends TestCase
{
    use RestoreJobFixture;

    private const BIG_FILE_BYTES = 12 * 1024 * 1024;

    private const PART_BYTES = 10 * 1024 * 1024;

    private const BACKUP_ROOT = 'bit-file-manager-backups/';

    private const BIG_FILE = 'site/wp-content/uploads/2026/big.bin';

    private const PASSPHRASE = 'the live test passphrase';

    private string $siteFolder = '';

    private ?Storage $live = null;

    protected function setUp(): void
    {
        if (getenv('BITFM_S3_LIVE_ENDPOINT') === false) {
            $this->markTestSkipped('Set BITFM_S3_LIVE_* (start one with minio-test-up.sh) to run the live encrypted backup test.');
        }

        $this->siteFolder = 'live-encrypted-' . bin2hex(random_bytes(4));
        $this->setUpRestoreFixture(self::PASSPHRASE);
        $this->writeFiles([self::BIG_FILE => random_bytes(self::BIG_FILE_BYTES)]);
        $this->backupId = $this->jobs()->start(new BackupOptions($this->driveId, true, true, false, [], self::PART_BYTES, true))->id();
        $this->assertSame(BackupJobRecord::COMPLETE, $this->runToEnd()->status());
    }

    protected function tearDown(): void
    {
        if ($this->siteFolder === '') {
            return;
        }

        $this->driveStorage()->deleteFolder(self::BACKUP_ROOT . $this->siteFolder);
        $this->tearDownBackupFixture();
    }

    public function testEncryptedRestoreRoundTripOnMinio(): void
    {
        $before = $this->siteTree();
        unlink($this->dir . '/' . self::BIG_FILE);
        $this->writeFiles(['site/wp-content/plugins/a/a.php' => 'changed after the encrypted backup']);

        $this->restoreJobs()->start($this->driveId, $this->backupId, ['safetyBackup' => false], '');
        $waiting = $this->runRestore();
        $this->assertSame(RestoreJobRecord::WAITING, $waiting->status(), $waiting->message());
        $this->restoreJobs()->keep();
        $kept = $this->runRestore();

        $this->assertSame(RestoreJobRecord::COMPLETE, $kept->status(), $kept->message());
        $this->assertTrue($before === $this->siteTree(), 'A restored file differs from the backup.');
        $this->assertNotSame([], $this->partNames());
        $this->assertSame([], array_filter($this->partNames(), static fn (string $name): bool => substr($name, -8) !== '.zip.enc'));
    }

    public function testWrongPassphraseIsRefusedOnMinio(): void
    {
        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage(BackupEncryption::WRONG);

        $this->restoreJobs()->start($this->driveId, $this->backupId, ['safetyBackup' => false], '', 'not the live passphrase');
    }

    /**
     * Returns the names of the backup's part files on the live drive.
     *
     * @return string[]
     */
    private function partNames(): array
    {
        $names = array_map(static fn (StorageItem $item): string => $item->name(), $this->driveStorage()->list(self::BACKUP_ROOT . $this->siteFolder . '/' . $this->backupId));

        return array_values(array_filter($names, static fn (string $name): bool => $name !== 'manifest.json'));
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
}
