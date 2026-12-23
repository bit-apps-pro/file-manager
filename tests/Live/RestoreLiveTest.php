<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Live;

use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Backup\Restore\RestoreJobFixture;
use BitApps\FM\Tests\Drive\CurlHttpTransport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Drive/CurlHttpTransport.php';
require_once __DIR__ . '/../Backup/Restore/RestoreJobFixture.php';

/**
 * A backup to a real S3-compatible server, changes to the site, then a restore that is kept; skipped unless BITFM_S3_LIVE_* is set (see llm-tools minio-test-up.sh).
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreLiveTest extends TestCase
{
    use RestoreJobFixture;

    private const BIG_FILE_BYTES = 12 * 1024 * 1024;

    private const PART_BYTES = 5 * 1024 * 1024;

    private const BACKUP_ROOT = 'bit-file-manager-backups/';

    private const BIG_FILE = 'site/wp-content/uploads/2026/big.bin';

    private const ADDED_LATER = 'wp-content/plugins/later.php';

    private string $siteFolder = '';

    private ?Storage $live = null;

    protected function setUp(): void
    {
        if (getenv('BITFM_S3_LIVE_ENDPOINT') === false) {
            $this->markTestSkipped('Set BITFM_S3_LIVE_* (start one with minio-test-up.sh) to run the live restore test.');
        }

        $this->siteFolder = 'live-restore-' . bin2hex(random_bytes(4));
        $this->setUpRestoreFixture();
    }

    protected function tearDown(): void
    {
        if ($this->siteFolder === '') {
            return;
        }

        $this->driveStorage()->deleteFolder(self::BACKUP_ROOT . $this->siteFolder);
        $this->tearDownBackupFixture();
    }

    public function testRestoreRoundTripOnMinio(): void
    {
        $this->writeFiles([self::BIG_FILE => random_bytes(self::BIG_FILE_BYTES)]);
        $this->backupId = $this->jobs()->start(new BackupOptions($this->driveId, true, true, false, [], self::PART_BYTES))->id();
        $this->assertSame(BackupJobRecord::COMPLETE, $this->runToEnd()->status());
        $before = $this->siteTree();

        unlink($this->dir . '/' . self::BIG_FILE);
        $this->writeFiles(['site/wp-content/plugins/a/a.php' => 'changed after the second backup', 'site/' . self::ADDED_LATER => 'added later']);
        $this->startRestore();
        $waiting = $this->runRestore();
        $this->assertSame(RestoreJobRecord::WAITING, $waiting->status(), $waiting->message());
        $this->assertNotSame('', $waiting->safetyBackupId());

        $this->restoreJobs()->keep();
        $kept = $this->runRestore();

        $this->assertSame(RestoreJobRecord::COMPLETE, $kept->status(), $kept->message());
        $after = $this->siteTree();
        $this->assertSame('added later', $after[self::ADDED_LATER]);
        unset($after[self::ADDED_LATER]);
        $this->assertSame(array_keys($before), array_keys($after));
        $this->assertTrue($before === $after, 'A restored file differs from the backup.');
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
