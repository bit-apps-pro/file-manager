<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\DriveManager;
use BitApps\FM\Drive\DriveNotFound;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Drive\CollectsActivity;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use BitApps\FM\Tests\Drive\InMemoryDriveRecords;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Drive/CollectsActivity.php';
require_once __DIR__ . '/Drive/FakeHttpTransport.php';
require_once __DIR__ . '/Drive/InMemoryDriveRecords.php';

/**
 * Creating, changing, turning on and off, and removing drives.
 *
 * @internal
 *
 * @coversNothing
 */
class DriveManagerTest extends TestCase
{
    use CollectsActivity;

    private const SETTINGS = ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'bucket1'];

    private const SECRETS = ['accessKey' => 'AK-1', 'secretKey' => 'SK-123'];

    private const ACCESS = ['roles' => ['editor' => ['download']], 'users' => [], 'guest' => ['enabled' => false, 'commands' => []]];

    private const DENIED = '<Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>';

    private InMemoryDriveRecords $records;

    private FakeHttpTransport $http;

    private SecretBox $box;

    private int $storagesBuilt = 0;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->records = new InMemoryDriveRecords();
        $this->http    = new FakeHttpTransport();
        $this->box     = new SecretBox('salt');
    }

    public function testSaveTestsFirstAndStoresSealedSecrets(): void
    {
        $this->willAnswer(200);

        $drive = $this->manager()->save(null, 'Backups', 's3', self::SETTINGS, self::SECRETS, self::ACCESS);

        $this->assertCount(1, $this->http->sent());
        $this->assertSame(self::SECRETS, $this->box->open($this->records->find($drive->id())->secrets()));
        $this->assertSame(DriveStatus::CONNECTED, $drive->status());
        $this->assertSame(9, $drive->createdBy());
        $this->assertSame(self::ACCESS, $drive->access());
        $this->assertStringNotContainsString('SK-123', (string) json_encode($drive->toPublicArray()));
    }

    public function testFailedTestSavesNothing(): void
    {
        $this->willAnswer(403, self::DENIED);

        try {
            $this->manager()->save(null, 'Backups', 's3', self::SETTINGS, self::SECRETS, self::ACCESS);
            $this->fail('A failed test must stop the save.');
        } catch (StorageException $e) {
            $this->assertSame([], $this->records->all());
        }
    }

    public function testSettingsAreStoredInTheirCleanForm(): void
    {
        $this->willAnswer(200);

        $drive = $this->manager()->save(null, 'D', 's3', self::SETTINGS + ['prefix' => '/site//a', 'extra' => 'x'], self::SECRETS, self::ACCESS);

        $this->assertSame(
            ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'bucket1', 'pathStyle' => false, 'prefix' => 'site/a/', 'allowInsecure' => false],
            $drive->settings()
        );
    }

    public function testEmptySecretsKeepOldOnes(): void
    {
        $saved = $this->saveConnected();
        $this->willAnswer(200);

        $drive = $this->manager()->save($saved->id(), 'Renamed', 's3', self::SETTINGS, ['accessKey' => '', 'secretKey' => ''], self::ACCESS);

        $this->assertSame(self::SECRETS, $this->box->open($drive->secrets()));
        $this->assertSame('Renamed', $drive->name());
        $this->assertStringContainsString('Credential=AK-1/', $this->http->sent()[1]->headers()['authorization']);
    }

    public function testTestOfASavedDriveUsesItsSecretsWhenFieldsAreEmpty(): void
    {
        $saved = $this->saveConnected();
        $this->willAnswer(200);

        $this->manager()->test($saved->id(), 's3', self::SETTINGS, []);

        $this->assertStringContainsString('Credential=AK-1/', $this->http->sent()[1]->headers()['authorization']);
    }

    public function testServiceOfASavedDriveCannotChange(): void
    {
        $saved = $this->saveConnected();

        $this->expectException(InvalidArgumentException::class);
        $this->manager()->save($saved->id(), 'D', 'gdrive', self::SETTINGS, [], self::ACCESS);
    }

    public function testSavingATurnedOffDriveKeepsItOff(): void
    {
        $saved = $this->saveConnected();
        $this->manager()->toggle($saved->id(), false);
        $this->willAnswer(200);

        $drive = $this->manager()->save($saved->id(), 'Renamed', 's3', self::SETTINGS, [], self::ACCESS);

        $this->assertSame(DriveStatus::DISABLED, $drive->status());
    }

    public function testToggleOffThenOnRetests(): void
    {
        $saved = $this->saveConnected();

        $off = $this->manager()->toggle($saved->id(), false);
        $this->willAnswer(403, self::DENIED);
        $failed = $this->manager()->toggle($saved->id(), true);
        $this->willAnswer(200);
        $on = $this->manager()->toggle($saved->id(), true);

        $this->assertSame(DriveStatus::DISABLED, $off->status());
        $this->assertSame(DriveStatus::ERROR, $failed->status());
        $this->assertSame(DriveStatus::CONNECTED, $on->status());
        $this->assertCount(3, $this->http->sent());
    }

    public function testToggleOnWithUnreadableSecretsNeedsReconnect(): void
    {
        $drive = $this->records->save(new DriveRecord(null, 'D', 's3', DriveStatus::DISABLED, self::SETTINGS, (new SecretBox('old'))->seal(self::SECRETS), [], 1));

        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $this->manager()->toggle($drive->id(), true)->status());
    }

    public function testRemoveNeverCallsStorage(): void
    {
        $saved               = $this->saveConnected();
        $this->storagesBuilt = 0;

        $this->manager()->remove($saved->id());

        $this->assertSame(0, $this->storagesBuilt);
        $this->assertNull($this->records->find($saved->id()));
    }

    public function testUnknownDriveIsNotFound(): void
    {
        $this->expectException(DriveNotFound::class);
        $this->manager()->toggle(404, false);
    }

    public function testNewAndChangedDrivesAreLogged(): void
    {
        $saved = $this->saveConnected();
        $this->willAnswer(200);

        $this->manager()->save($saved->id(), 'Renamed', 's3', self::SETTINGS, [], self::ACCESS);

        $this->assertSame([self::driveRow('drive.add', 's3', 'Backups'), self::driveRow('drive.edit', 's3', 'Renamed')], $this->activity);
    }

    public function testFailedSaveLogsNothing(): void
    {
        $this->willAnswer(403, self::DENIED);

        try {
            $this->manager()->save(null, 'Backups', 's3', self::SETTINGS, self::SECRETS, self::ACCESS);
            $this->fail('A failed test must stop the save.');
        } catch (StorageException $e) {
            $this->assertSame([], $this->activity);
        }
    }

    public function testToggleAndRemoveAreLogged(): void
    {
        $saved          = $this->saveConnected();
        $this->activity = [];

        $this->manager()->toggle($saved->id(), false);
        $this->willAnswer(403, self::DENIED);
        $this->manager()->toggle($saved->id(), true);
        $this->willAnswer(200);
        $this->manager()->toggle($saved->id(), true);
        $this->manager()->remove($saved->id());

        $this->assertSame([
            self::driveRow('drive.off', 's3', 'Backups'),
            self::driveRow('drive.on', 's3', 'Backups', ['The drive could not connect.']),
            self::driveRow('drive.on', 's3', 'Backups'),
            self::driveRow('drive.remove', 's3', 'Backups'),
        ], $this->activity);
    }

    private function saveConnected(): DriveRecord
    {
        $this->willAnswer(200);

        return $this->manager()->save(null, 'Backups', 's3', self::SETTINGS, self::SECRETS, self::ACCESS);
    }

    private function willAnswer(int $status, string $body = '<ListBucketResult/>'): void
    {
        $this->http->queue(new HttpResponse($status, [], $body));
    }

    private function manager(): DriveManager
    {
        $factory = new StorageFactory($this->box, function (bool $insecure): FakeHttpTransport {
            $this->storagesBuilt++;

            return $this->http;
        });

        return new DriveManager($this->records, $this->box, $factory, static fn (): int => 9, null, null, $this->activityLog());
    }
}
