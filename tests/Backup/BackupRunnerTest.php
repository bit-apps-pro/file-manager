<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup;

use BitApps\FM\Backup\BackupOptions;
use BitApps\FM\Backup\Encryption\BackupEncryption;
use BitApps\FM\Backup\Encryption\BackupKey;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Encryption\PartFormat;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Backup\Job\BackupJobRecord;
use BitApps\FM\Backup\Job\BackupJobStore;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Job\BackupRunner;
use BitApps\FM\Backup\Job\SitePause;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Tests\Drive\FakeOAuthService;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/BackupJobFixture.php';
require_once __DIR__ . '/../Drive/FakeOAuthService.php';

/**
 * The backup runner: scan, database parts, file parts and the manifest, in short resumable steps.
 *
 * @internal
 *
 * @coversNothing
 */
final class BackupRunnerTest extends TestCase
{
    use BackupJobFixture;

    private const PASSPHRASE = 'the test passphrase 1';

    protected function setUp(): void
    {
        $this->setUpBackupFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testFullBackupUploadsPartsThenManifest(): void
    {
        $id     = $this->runner()->begin($this->backupOptions())->id();
        $record = $this->runToEnd();

        $files = $this->backupFiles($id);
        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame(100, $record->toPublicArray()['percent']);
        $this->assertSame('database-001.zip', $files[0]);
        $this->assertSame('manifest.json', end($files));
        $this->assertContains('wp-content-002.zip', $files);

        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'));
        $this->assertSame(\array_slice($files, 0, -1), array_column($manifest->parts(), 'file'));
        foreach ($manifest->parts() as $part) {
            $bytes = $this->backupFile($id, $part['file']);
            $this->assertSame(\strlen($bytes), $part['size']);
            $this->assertSame(hash('sha256', $bytes), $part['sha256']);
        }

        $this->assertSame(['database' => true, 'files' => true], $manifest->contents());
        $this->assertSame(4, $manifest->toArray()['fileCount']);
        $this->assertSame([['name' => 'wp_posts', 'type' => 'table', 'rows' => 2]], $manifest->toArray()['tables']);
        $this->assertSame([], $this->jobFolder()->ids());
    }

    public function testEncryptedBackupManifestHasFormat2AndEncParts(): void
    {
        $this->sitePassphrase()->set(self::PASSPHRASE);
        $id = $this->runner()->begin($this->backupOptions(true, true, true))->id();
        $this->runToEnd();

        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'));
        $this->assertSame(Manifest::FORMAT_ENCRYPTED, $manifest->format());
        $this->assertTrue(BackupKey::fits(self::PASSPHRASE, $manifest->keyParams()));
        $this->assertTrue($this->manifestSignature()->verify($manifest));
        $names = [];
        foreach ($manifest->parts() as $part) {
            $this->assertStringEndsWith('.zip.enc', $part['file']);
            $this->assertStringStartsWith(PartFormat::MAGIC, $this->backupFile($id, $part['file']));
            $names = array_merge($names, array_keys($this->unzip($this->decryptedPart($id, $part['file'], self::PASSPHRASE))));
        }

        $this->assertContains('database/000001.sql', $names);
        $this->assertContains('plugins/a/a.php', $names);
        $this->assertSame([], $this->jobFolder()->ids());
    }

    public function testBackupRefusedWhenEncryptionIsOnWithoutPassphrase(): void
    {
        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage(BackupEncryption::NOT_SET);

        try {
            $this->runner()->begin($this->backupOptions(true, true, true));
        } finally {
            $this->assertSame([], $this->jobFolder()->ids());
        }
    }

    public function testBackupRefusedWhenPassphraseIsUnreadable(): void
    {
        (new BackupPassphrase(new SecretBox('another-salt')))->set(self::PASSPHRASE);

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage(BackupEncryption::UNREADABLE);

        $this->runner()->begin($this->backupOptions(true, true, true));
    }

    public function testPassphraseChangeDuringABackupKeepsTheStartPassphrase(): void
    {
        $this->sitePassphrase()->set(self::PASSPHRASE);
        $id = $this->runner()->begin($this->backupOptions(true, true, true))->id();
        $this->runner()->run(0.0);
        $this->sitePassphrase()->set('another passphrase 2');
        $this->runToEnd();

        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'));
        $this->assertTrue(BackupKey::fits(self::PASSPHRASE, $manifest->keyParams()));
        foreach ($manifest->parts() as $part) {
            $this->assertNotSame([], $this->unzip($this->decryptedPart($id, $part['file'], self::PASSPHRASE)));
        }
    }

    public function testPlainBackupWhenEncryptionIsOff(): void
    {
        $this->sitePassphrase()->set(self::PASSPHRASE);
        $id = $this->runner()->begin($this->backupOptions())->id();
        $this->assertFileDoesNotExist($this->jobFolder()->jobDir($id) . '/' . PartKey::JOB_FILE);
        $this->runToEnd();

        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'));
        $this->assertSame(1, $manifest->format());
        $this->assertFalse($manifest->isEncrypted());
        $this->assertStringEndsWith('.zip', $manifest->parts()[0]['file']);
    }

    public function testUploadedManifestIsSignedAndHasRawBytes(): void
    {
        $id = $this->runner()->begin($this->backupOptions())->id();
        $this->runToEnd();

        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'));

        $this->assertTrue($this->manifestSignature()->verify($manifest));
        $fileParts = array_filter($manifest->parts(), static fn (array $part): bool => $part['source'] === 'wp-content');
        $this->assertSame(2100, array_sum(array_column($fileParts, 'rawBytes')));
        $this->assertNotNull($manifest->rawBytes());
    }

    public function testEveryPartIsAValidZip(): void
    {
        $id = $this->runner()->begin($this->backupOptions())->id();
        $this->runToEnd();

        $names = [];
        foreach (Manifest::fromJson($this->backupFile($id, 'manifest.json'))->parts() as $part) {
            $names = array_merge($names, array_keys($this->unzip($this->backupFile($id, $part['file']))));
        }

        $this->assertContains('database/000001.sql', $names);
        $this->assertContains('plugins/a/a.php', $names);
        $this->assertContains('uploads/2026/photo.jpg', $names);
    }

    public function testLocalDiskHoldsAtMostOnePartAtATime(): void
    {
        $this->runner()->begin($this->backupOptions());

        $this->runToEnd(0.0, function (): void {
            $this->assertLessThanOrEqual(1, \count(glob($this->dir . '/jobs/*/*/*.zip') ?: []));
        });
    }

    public function testKilledStepResumesWithoutDuplicates(): void
    {
        $id = $this->runner()->begin($this->backupOptions())->id();
        $this->runToEnd();
        $expected = $this->partContents($id);

        $this->storage                 = new InMemoryStorage();
        $this->storage->uploadPartSize = 512;
        $this->options                 = [];
        $id                            = $this->runner()->begin($this->backupOptions())->id();
        $record                        = $this->runToEnd(0.0);

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame($expected, $this->partContents($id));
        $this->assertSame(\count($expected) + 1, $this->storage->callCount('startUpload') + $this->storage->callCount('write'));
        $this->assertSame(\count($expected), $this->storage->callCount('finishUpload'));
    }

    public function testCappedDriveKeepsEveryPartUnderTheCapAndLeavesOutTooBigFiles(): void
    {
        $this->writeFiles(['site/wp-content/uploads/big.bin' => random_bytes(1900)]);
        $service               = new FakeOAuthService();
        $service->maxPartBytes = 2000;
        $this->services        = new ServiceRegistry([$service]);
        $driveId               = (int) $this->drives->save(new DriveRecord(null, 'Zoho', FakeOAuthService::KEY, DriveStatus::CONNECTED, [], '', [], 1))->id();

        $id     = $this->runner()->begin(new BackupOptions($driveId, true, true, false, [], 4096))->id();
        $record = $this->runToEnd();

        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'));
        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame(['Left out (too big for one backup part on this drive): wp-content/uploads/big.bin'], $manifest->toArray()['warnings']);
        foreach ($manifest->parts() as $part) {
            $this->assertLessThanOrEqual(2000, $part['size']);
        }
    }

    public function testOtherDrivesKeepThePartSizeSetting(): void
    {
        $this->writeFiles(['site/wp-content/uploads/big.bin' => random_bytes(1900)]);

        $this->runner()->begin(new BackupOptions($this->driveId, true, true, false, [], 4096));
        $record = $this->runToEnd();

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame(0, $record->warningCount());
    }

    public function testVanishedFileIsAWarningNotAFailure(): void
    {
        $id = $this->runner()->begin($this->backupOptions())->id();
        $this->runUntilScanned();
        unlink($this->dir . '/site/wp-content/plugins/a/b.php');

        $record = $this->runToEnd();

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame(1, $record->warningCount());
        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'))->toArray();
        $this->assertSame(['Skipped (changed while reading): wp-content/plugins/a/b.php'], $manifest['warnings']);
    }

    public function testFailureCleansUpAndHidesDetails(): void
    {
        $id                             = $this->runner()->begin($this->backupOptions())->id();
        $this->storage->uploadPartError = new RuntimeException('/var/www/secret');

        $record = $this->runToEnd();

        $this->assertSame(BackupJobRecord::FAILED, $record->status());
        $this->assertSame('The backup stopped because of an error. Try again.', $record->message());
        $this->assertSame([], $this->backupFiles($id));
        $this->assertArrayNotHasKey('bit-file-manager-backups/example.com/' . $id, $this->storage->items);
        $this->assertSame([], $this->jobFolder()->ids());
        $this->assertSame(1, $this->storage->callCount('abortUpload'));
    }

    public function testDriveErrorIsRetriedAfterAWait(): void
    {
        $id = $this->runner()->begin($this->backupOptions())->id();
        $this->runToEnd();
        $expected = $this->partContents($id);

        $this->storage                  = new InMemoryStorage();
        $this->options                  = [];
        $id                             = $this->runner()->begin($this->backupOptions())->id();
        $this->storage->uploadPartError = new StorageException('The drive is busy.');
        $record                         = $this->runner()->run(30.0);
        $calls                          = $this->storage->callCount('uploadPart');

        $this->assertSame(BackupJobRecord::RUNNING, $record->status());
        $this->assertSame(BackupJobRecord::RUNNING, $this->runner()->run(30.0)->status());
        $this->assertSame($calls, $this->storage->callCount('uploadPart'));

        $this->storage->uploadPartError = null;
        $this->now += BackupRunner::RETRY_SECONDS;
        $record = $this->runToEnd();

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame($expected, $this->partContents($id));
    }

    public function testDriveErrorFailsAfterTheLastRetry(): void
    {
        $id                             = $this->runner()->begin($this->backupOptions())->id();
        $this->storage->uploadPartError = new StorageException('The drive is busy.');

        $record = $this->runToEnd(30.0, function (): void {
            $this->now += BackupRunner::RETRY_SECONDS;
        });

        $this->assertSame(BackupJobRecord::FAILED, $record->status());
        $this->assertSame(BackupRunner::STORAGE_RETRIES + 1, $this->storage->callCount('uploadPart'));
        $this->assertSame([], $this->backupFiles($id));
        $this->assertSame([], $this->jobFolder()->ids());
    }

    public function testFinishedBackupSurvivesALostCompleteSave(): void
    {
        $running = $this->runner()->begin($this->backupOptions());
        $this->runToEnd();
        $files = $this->backupFiles($running->id());
        $this->store()->save($running);

        $record = $this->runner()->run(30.0);

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame($files, $this->backupFiles($running->id()));
    }

    public function testJobWithoutWorkFolderOrDriveFails(): void
    {
        $record = $this->runner()->begin($this->backupOptions());
        $this->jobFolder()->delete($record->id());
        $this->drives->delete($this->driveId);

        $this->assertSame(BackupJobRecord::FAILED, $this->runner()->run(30.0)->status());
    }

    public function testCancelAbortsAndDeletesTheRemoteFolder(): void
    {
        $id = $this->runner()->begin($this->backupOptions())->id();
        while ($this->storage->callCount('uploadPart') <= $this->storage->callCount('finishUpload')) {
            $this->runner()->run(0.0);
        }

        $record = $this->runner()->cancel();

        $this->assertSame(BackupJobRecord::CANCELLED, $record->status());
        $this->assertSame(1, $this->storage->callCount('abortUpload'));
        $this->assertArrayNotHasKey('bit-file-manager-backups/example.com/' . $id, $this->storage->items);
        $this->assertSame([], $this->jobFolder()->ids());
        $this->assertSame(BackupJobRecord::CANCELLED, $this->runner()->run(1.0)->status());
    }

    public function testPacksOnlyFromInsideTheSource(): void
    {
        $id = $this->runner()->begin($this->backupOptions(false))->id();
        $this->runUntilScanned();
        $list  = $this->dir . '/jobs/' . $id . '/files.jsonl';
        $lines = file($list, FILE_IGNORE_NEW_LINES);
        foreach ($lines as $i => $line) {
            $item = json_decode($line, true);
            if (base64_decode($item['name']) === 'plugins/a/a.php') {
                $item['path'] = base64_encode($this->dir . '/outside.txt');
                $lines[$i]    = json_encode($item);
            }
        }

        file_put_contents($list, implode("\n", $lines) . "\n");
        file_put_contents($this->dir . '/outside.txt', str_repeat('x', 600));

        $record = $this->runToEnd();

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $part = $this->unzip($this->backupFile($id, 'wp-content-001.zip'));
        $this->assertArrayNotHasKey('plugins/a/a.php', $part);
        $this->assertStringNotContainsString(str_repeat('x', 600), implode('', $part));
        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'))->toArray();
        $this->assertSame(['Skipped (changed while reading): wp-content/plugins/a/a.php'], $manifest['warnings']);
    }

    public function testPauseLastsOnlyForTheDatabasePhase(): void
    {
        $this->runner()->begin($this->pausingOptions());
        $seen = [];

        $this->runToEnd(0.0, function (BackupJobRecord $record) use (&$seen): void {
            $seen[$record->phase()][] = file_exists($this->dir . '/site/.maintenance');
        });

        $this->assertContains(true, $seen[BackupJobRecord::DATABASE]);
        $this->assertNotContains(true, array_merge($seen[BackupJobRecord::SCAN], $seen[BackupJobRecord::FILES], $seen[BackupJobRecord::DONE]));
    }

    public function testFailureEndsThePause(): void
    {
        $this->runner()->begin($this->pausingOptions());
        $this->storage->uploadPartError = new RuntimeException('down');

        $record = $this->runToEnd(0.0);

        $this->assertSame(BackupJobRecord::FAILED, $record->status());
        $this->assertFileDoesNotExist($this->dir . '/site/.maintenance');
    }

    public function testForeignMaintenanceIsAWarning(): void
    {
        file_put_contents($this->dir . '/site/.maintenance', '<?php $upgrading = 1;');
        $id = $this->runner()->begin($this->pausingOptions())->id();

        $this->runToEnd();

        $this->assertFileExists($this->dir . '/site/.maintenance');
        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'))->toArray();
        $this->assertSame(['The site was not paused: another maintenance is running.'], $manifest['warnings']);
    }

    public function testUnwritableSiteFolderIsAWarning(): void
    {
        $id = $this->runner()->begin($this->pausingOptions())->id();
        chmod($this->dir . '/site', 0555);

        try {
            $record = $this->runToEnd();
        } finally {
            chmod($this->dir . '/site', 0700);
        }

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $manifest = Manifest::fromJson($this->backupFile($id, 'manifest.json'))->toArray();
        $this->assertSame(['The site was not paused: WordPress cannot write the .maintenance file in the site folder.'], $manifest['warnings']);
    }

    public function testThePauseKeyIsKnownFromTheStart(): void
    {
        $record = $this->runner()->begin($this->pausingOptions());
        $key    = $this->runner()->pauseKey($record);

        do {
            $this->runner()->run(0.0);
        } while (!file_exists($this->dir . '/site/.maintenance'));

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $key);
        $this->assertSame($key, (new SitePause($this->dir . '/site', fn (): int => $this->now))->key());
    }

    public function testRunDuringACancelLeavesTheJobToTheCancel(): void
    {
        $id   = $this->runner()->begin($this->backupOptions())->id();
        $lock = fopen($this->dir . '/jobs/backup.lock', 'cb');
        flock($lock, LOCK_EX);
        $this->jobFolder()->delete($id);

        try {
            $record = $this->runner()->run(1.0);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertSame(BackupJobRecord::RUNNING, $record->status());
        $this->assertSame(BackupJobRecord::RUNNING, $this->store()->current()->status());
    }

    public function testCancelThatWaitedKeepsABackupThatFinishedMeanwhile(): void
    {
        $id      = $this->runner()->begin($this->backupOptions())->id();
        $running = $this->options[BackupJobStore::OPTION];
        $this->runToEnd();
        $files                                       = $this->backupFiles($id);
        $this->cachedOptions[BackupJobStore::OPTION] = $running;

        $record = $this->runner()->cancel();

        $this->assertSame(BackupJobRecord::COMPLETE, $record->status());
        $this->assertSame($files, $this->backupFiles($id));
        $this->assertSame(['backup.start', 'backup.complete'], array_column($this->logged, 'command'));
    }

    public function testRunSeesACancelSavedByAnotherRequest(): void
    {
        $this->runner()->begin($this->backupOptions());
        $running = $this->options[BackupJobStore::OPTION];
        $this->runner()->cancel();
        $this->cachedOptions[BackupJobStore::OPTION] = $running;

        $this->assertSame(BackupJobRecord::CANCELLED, $this->runner()->run(30.0)->status());
        $this->assertSame(['backup.start', 'backup.cancelled'], array_column($this->logged, 'command'));
    }

    public function testRunStopsEarlyForAWaitingCancel(): void
    {
        $id                           = $this->runner()->begin($this->backupOptions())->id();
        $this->storage->onStartUpload = fn () => touch($this->jobFolder()->jobDir($id) . '/cancel-requested');

        $this->assertSame(BackupJobRecord::RUNNING, $this->runner()->run(30.0)->status());
        $uploads = $this->storage->callCount('uploadPart');
        $this->assertSame(BackupJobRecord::RUNNING, $this->runner()->run(30.0)->status());
        $this->assertSame($uploads, $this->storage->callCount('uploadPart'));
        $this->assertSame(BackupJobRecord::CANCELLED, $this->runner()->cancel()->status());
        $this->assertSame([], $this->backupFiles($id));
    }

    public function testRunWithoutAJobReturnsNull(): void
    {
        $this->assertNull($this->runner()->run(1.0));
    }

    /**
     * Returns options for a full backup that pauses the site.
     */
    private function pausingOptions(): BackupOptions
    {
        return new BackupOptions($this->driveId, true, true, true, [], 1024);
    }

    /**
     * Runs the current job until the file list is complete.
     */
    private function runUntilScanned(): void
    {
        do {
            $record = $this->runner()->run(0.0);
        } while ($record->phase() === BackupJobRecord::SCAN);
    }

    /**
     * Returns the part contents of a finished backup by file name.
     *
     * @return array<string, string>
     */
    private function partContents(string $id): array
    {
        $parts = [];
        foreach (Manifest::fromJson($this->backupFile($id, 'manifest.json'))->parts() as $part) {
            $parts[$part['file']] = $this->backupFile($id, $part['file']);
        }

        return $parts;
    }
}
