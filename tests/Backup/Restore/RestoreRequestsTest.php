<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Backup\Restore;

use BitApps\FM\Backup\Encryption\BackupEncryption;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Restore\RestoreJobRecord;
use BitApps\FM\Backup\Restore\RestoreRequests;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RestoreJobFixture.php';

/**
 * A restore request from MCP never restores: it waits, one at a time, until an admin approves or rejects it.
 *
 * @internal
 *
 * @coversNothing
 */
final class RestoreRequestsTest extends TestCase
{
    use RestoreJobFixture;

    private const PASSPHRASE = 'the test passphrase 1';

    private const UNSIGNED = 'This backup was changed or was made with other site keys. Type the backup ID to restore it anyway.';

    protected function setUp(): void
    {
        $this->setUpRestoreFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownBackupFixture();
    }

    public function testRequestIsStoredAndReplacesTheOldOne(): void
    {
        $first = $this->requests()->create($this->driveId, $this->backupId, 7);
        $this->now += 30;
        $second = $this->requests()->create($this->driveId, $this->backupId, 8);

        $this->assertSame(['driveId', 'backupId', 'createdAt', 'size', 'siteUrl', 'requestedBy', 'requestedAt'], array_keys($first));
        $this->assertSame([$this->driveId, $this->backupId, 7], [$first['driveId'], $first['backupId'], $first['requestedBy']]);
        $this->assertGreaterThan(0, $first['size']);
        $this->assertSame($second, $this->requests()->pending());
        $this->assertSame(8, $this->requests()->pending()['requestedBy']);
        $this->assertNull($this->restoreJobs()->status());
    }

    public function testExpiredRequestReadsAsNone(): void
    {
        $this->requests()->create($this->driveId, $this->backupId, 7);

        $this->now += RestoreRequests::EXPIRES_SECONDS;
        $this->assertNotNull($this->requests()->pending());
        ++$this->now;
        $this->assertNull($this->requests()->pending());
    }

    public function testDamagedRequestReadsAsNone(): void
    {
        $this->options[RestoreRequests::OPTION] = ['driveId' => $this->driveId, 'backupId' => '../x', 'requestedAt' => 'now'];

        $this->assertNull($this->requests()->pending());
    }

    public function testApproveStartsARestoreWithDefaults(): void
    {
        $this->requests()->create($this->driveId, $this->backupId, 7);

        $record = $this->requests()->approve($this->driveId, $this->backupId);

        $this->assertSame([RestoreJobRecord::RUNNING, $this->backupId], [$record->status(), $record->backupId()]);
        $this->assertNull($this->requests()->pending());
        $done = $this->runRestore();
        $this->assertSame(RestoreJobRecord::WAITING, $done->status());
        $this->assertNotSame('', $done->safetyBackupId());
        $this->assertSame(str_repeat('a', 600), $this->siteTree()['wp-content/plugins/a/a.php']);
        $this->assertStringStartsWith('CREATE TABLE `bfmn', $this->tables()['wp_posts']);
    }

    public function testRequestRefusesAnUnsignedBackup(): void
    {
        $this->breakSignature();

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage(self::UNSIGNED);
        $this->requests()->create($this->driveId, $this->backupId, 7);
    }

    public function testApproveRefusesAnUnsignedBackup(): void
    {
        $this->requests()->create($this->driveId, $this->backupId, 7);
        $this->breakSignature();

        try {
            $this->requests()->approve($this->driveId, $this->backupId);
            self::fail('The unsigned backup was approved.');
        } catch (BackupRefused $e) {
            $this->assertSame(self::UNSIGNED, $e->getMessage());
        }

        $this->assertNull($this->restoreJobs()->status());
        $this->assertNotNull($this->requests()->pending());
    }

    public function testApproveRefusesARequestThatChangedAfterReview(): void
    {
        $this->requests()->create($this->driveId, $this->backupId, 7);

        try {
            $this->requests()->approve($this->driveId, '20261220-000000-aaaaaa');
            self::fail('A changed request was approved.');
        } catch (BackupRefused $e) {
            $this->assertSame('The restore request changed. Review it again.', $e->getMessage());
        }

        $this->assertNull($this->restoreJobs()->status());
        $this->assertSame($this->backupId, $this->requests()->pending()['backupId']);
    }

    public function testApproveWithoutARequestIsRefused(): void
    {
        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage('There is no restore request to approve. It may have expired.');

        $this->requests()->approve($this->driveId, $this->backupId);
    }

    public function testAiRequestForEncryptedBackupIsRefusedWithoutAFittingPassphrase(): void
    {
        $id = $this->encryptedBackup(self::PASSPHRASE);
        $this->sitePassphrase()->remove();

        try {
            $this->requests()->create($this->driveId, $id, 7);
            self::fail('The request was saved.');
        } catch (BackupRefused $refused) {
            $this->assertSame(BackupEncryption::AI_NEEDS_SCREEN, $refused->getMessage());
        }

        $this->assertArrayNotHasKey(RestoreRequests::OPTION, $this->options);
    }

    public function testApproveRechecksThePassphrase(): void
    {
        $id = $this->encryptedBackup(self::PASSPHRASE);
        $this->requests()->create($this->driveId, $id, 7);
        $this->sitePassphrase()->set('another passphrase 22');

        $this->expectException(BackupRefused::class);
        $this->expectExceptionMessage(BackupEncryption::AI_NEEDS_SCREEN);

        $this->requests()->approve($this->driveId, $id);
    }

    public function testRejectRemovesTheRequest(): void
    {
        $this->requests()->create($this->driveId, $this->backupId, 7);

        $this->requests()->reject();

        $this->assertNull($this->requests()->pending());
        $this->assertArrayNotHasKey(RestoreRequests::OPTION, $this->options);
        $this->assertNull($this->restoreJobs()->status());
    }

    /**
     * Returns the restore requests over the test restore jobs and clock.
     */
    private function requests(): RestoreRequests
    {
        return new RestoreRequests($this->restoreJobs(), fn (): int => $this->now);
    }
}
