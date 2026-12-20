<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Encryption\BackupEncryption;
use BitApps\FM\Backup\Encryption\BackupPassphrase;
use BitApps\FM\Backup\Encryption\PartKey;
use BitApps\FM\Backup\Job\BackupBusy;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Drive\Secret\SecretBox;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestoreJobFixture.php';

/**
 * Starting a restore is refused while another job holds the site; keep and undo only answer a waiting restore.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreJobsTest extends TestCase
{
    use RestoreJobFixture;

    private const PASSPHRASE = 'the test passphrase 1';

    private const OTHER_PASSPHRASE = 'another passphrase 22';

    protected function setUp(): void
    {
        $this->setUpRestoreFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testStartCreatesARunningRestore(): void
    {
        $record = $this->startRestore();

        $this->assertSame([RestoreJobRecord::RUNNING, RestoreJobRecord::SAFETY], [$record->status(), $record->phase()]);
        $this->assertSame($this->backupId, $record->backupId());
        $this->assertSame([$record->id()], $this->restoreStore()->workFolder()->ids());
    }

    public function testSecondStartIsBusy(): void
    {
        $this->startRestore();

        $this->expectException(BackupBusy::class);
        $this->expectExceptionMessage('A restore is in progress. Wait until it ends, or keep or undo it first.');
        $this->startRestore();
    }

    public function testStartIsBusyWhileABackupRuns(): void
    {
        $this->jobs()->start($this->backupOptions());

        $this->expectException(BackupBusy::class);
        $this->expectExceptionMessage('A backup is running. Wait until it ends.');
        $this->startRestore();
    }

    public function testBadBackupIdIsRefusedBeforeTheDrive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->restoreJobs()->start($this->driveId, '../x', [], '');
    }

    public function testMissingBackupIsRefused(): void
    {
        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('This backup is not complete or its manifest cannot be read.');

        $this->restoreJobs()->start($this->driveId, '20261220-153000-ffffff', [], '');
    }

    public function testEncryptedRestoreUsesTheSavedPassphrase(): void
    {
        $id = $this->encryptedBackup(self::PASSPHRASE);

        $record = $this->restoreJobs()->start($this->driveId, $id, ['safetyBackup' => false], '');

        $this->assertSame(RestoreJobRecord::RUNNING, $record->status());
        $keyCheck = Manifest::fromJson($this->backupFile($id, 'manifest.json'))->keyParams()->keyCheck();
        $this->assertSame($keyCheck, PartKey::forJob($this->restoreStore()->workFolder()->jobDir($record->id()), $this->secretBox())->check());
    }

    public function testEncryptedRestoreAsksForThePassphraseWhenNoneIsSaved(): void
    {
        $id = $this->encryptedBackup(self::PASSPHRASE);
        $this->sitePassphrase()->remove();

        $this->assertRefusedWithoutAFolder(BackupEncryption::NEEDED, fn () => $this->restoreJobs()->start($this->driveId, $id, ['safetyBackup' => false], ''));
    }

    public function testWrongTypedPassphraseIsRefusedBeforeAnyDownload(): void
    {
        $id        = $this->encryptedBackup(self::PASSPHRASE);
        $downloads = $this->storage->callCount('downloadRange');

        $this->assertRefusedWithoutAFolder(BackupEncryption::WRONG, fn () => $this->restoreJobs()->start($this->driveId, $id, ['safetyBackup' => false], '', self::OTHER_PASSPHRASE));
        $this->assertSame($downloads, $this->storage->callCount('downloadRange'));
    }

    public function testSavedPassphraseThatDoesNotFitAsksForThePassphrase(): void
    {
        $id = $this->encryptedBackup(self::PASSPHRASE);
        $this->sitePassphrase()->set(self::OTHER_PASSPHRASE);

        $this->assertRefusedWithoutAFolder(BackupEncryption::NEEDED, fn () => $this->restoreJobs()->start($this->driveId, $id, ['safetyBackup' => false], ''));
    }

    public function testTypedPassphraseIsNotSavedForTheSite(): void
    {
        $id = $this->encryptedBackup(self::PASSPHRASE);
        $this->sitePassphrase()->set(self::OTHER_PASSPHRASE);

        $record = $this->restoreJobs()->start($this->driveId, $id, ['safetyBackup' => false], '', self::PASSPHRASE);

        $this->assertSame(RestoreJobRecord::RUNNING, $record->status());
        $this->assertSame(self::OTHER_PASSPHRASE, $this->sitePassphrase()->read());
    }

    public function testPreviewTellsWhetherTheSavedPassphraseFits(): void
    {
        $id = $this->encryptedBackup(self::PASSPHRASE);
        $this->assertSame([true, true], $this->encryptionPreview($id));

        $this->sitePassphrase()->set(self::OTHER_PASSPHRASE);
        $this->assertSame([true, false], $this->encryptionPreview($id));

        $this->sitePassphrase()->remove();
        $this->assertSame([true, false], $this->encryptionPreview($id));
        $this->assertSame([false, null], $this->encryptionPreview($this->backupId));
    }

    public function testPlainBackupNeedsNoPassphraseWhileEncryptionIsOn(): void
    {
        $this->turnEncryptionOn();

        $record = $this->restoreJobs()->start($this->driveId, $this->backupId, ['safetyBackup' => false], '');

        $this->assertSame(RestoreJobRecord::RUNNING, $record->status());
    }

    public function testSafetyBackupStopsTheRestoreWhenThePassphraseIsUnreadable(): void
    {
        $this->turnEncryptionOn();
        (new BackupPassphrase(new SecretBox('another-salt')))->set(self::PASSPHRASE);

        $this->assertRefusedWithoutAFolder(BackupEncryption::UNREADABLE, fn () => $this->startRestore());
    }

    public function testKeepIsRefusedWhileTheRestoreRuns(): void
    {
        $this->startRestore();

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('Keep or undo is possible only while the restore waits for your choice.');
        $this->restoreJobs()->keep();
    }

    public function testUndoWaitsWhenTheSiteCannotBePaused(): void
    {
        $this->startRestore(['safetyBackup' => false]);
        $this->runRestore();
        file_put_contents($this->dir . '/site/.maintenance', '<?php $upgrading = 1;');

        try {
            $this->restoreJobs()->undo();
            $this->fail('Undo ran without a pause.');
        } catch (BackupRefused $e) {
            $this->assertSame('The site could not be paused: another maintenance is running. Nothing was changed.', $e->getMessage());
        }

        $this->assertSame(RestoreJobRecord::WAITING, $this->restoreJobs()->status()->status());
    }

    /**
     * Asserts that the start is refused with the message and leaves no work folder.
     */
    private function assertRefusedWithoutAFolder(string $message, callable $start): void
    {
        try {
            $start();
            self::fail('The restore started.');
        } catch (BackupRefused $refused) {
            $this->assertSame($message, $refused->getMessage());
        }

        $this->assertSame([], $this->restoreStore()->workFolder()->ids());
        $this->assertNull($this->restoreJobs()->status());
    }

    /**
     * Returns the preview's encrypted flag and whether the saved passphrase fits.
     */
    private function encryptionPreview(string $backupId): array
    {
        $preview = $this->restoreJobs()->preview($this->driveId, $backupId);

        return [$preview['encrypted'], $preview['passphraseFits']];
    }
}
