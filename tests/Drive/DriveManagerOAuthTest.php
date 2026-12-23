<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Drive\DriveLock;
use BitApps\FM\Drive\DriveManager;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\DriveTokenStore;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\OAuth\OAuthTokens;
use BitApps\FM\Drive\OAuth\SignInRequired;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Service\DriveContext;
use BitApps\FM\Drive\Service\S3Service;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Backup\BackupTempDir;
use BitApps\FM\Tests\Drive\Cloud\FakeCloudStorage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CollectsActivity.php';
require_once __DIR__ . '/FakeHttpTransport.php';
require_once __DIR__ . '/InMemoryDriveRecords.php';
require_once __DIR__ . '/FakeOAuthService.php';
require_once __DIR__ . '/Cloud/FakeCloudStorage.php';
require_once __DIR__ . '/../Backup/BackupTempDir.php';
require_once __DIR__ . '/../../backend/functions/global.php';

/**
 * Saving sign-in drives: no test before the first sign-in, tokens kept across edits and refreshes.
 *
 * @internal
 *
 * @coversNothing
 */
final class DriveManagerOAuthTest extends TestCase
{
    use BackupTempDir;
    use CollectsActivity;

    private const ACCESS = ['roles' => [], 'users' => [], 'guest' => ['enabled' => false, 'commands' => []]];

    private const SIGN_IN = ['clientId' => 'CID', 'tenant' => 'common'];

    private InMemoryDriveRecords $records;

    private SecretBox $box;

    private FakeOAuthService $service;

    private DriveTokenStore $tokens;

    private FakeHttpTransport $http;

    /**
     * @var callable(DriveRecord): bool
     */
    private $hasBackups;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
        $this->records    = new InMemoryDriveRecords();
        $this->box        = new SecretBox('salt');
        $this->service    = new FakeOAuthService();
        $this->http       = new FakeHttpTransport();
        $this->tokens     = new DriveTokenStore($this->records, $this->box, new DriveLock(new DriveTempFolder($this->dir), 0), $this->activityLog());
        $this->hasBackups = static fn (DriveRecord $drive): bool => false;
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testNewOAuthDriveIsSavedWithoutTestAsNeedsReconnect(): void
    {
        $drive = $this->createDrive();

        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $drive->status());
        $this->assertNull($this->service->lastContext);
        $this->assertSame(['clientSecret' => 'CS'], $this->box->open($drive->secrets()));
        $this->assertNull($this->tokens->tokens($drive->id()));
    }

    public function testEditKeepsTokensAndTests(): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT', 2000, 'RT'));

        $drive = $this->manager()->save($id, 'Renamed', FakeOAuthService::KEY, self::SIGN_IN, ['clientSecret' => ''], self::ACCESS);

        $expected = ['clientSecret' => 'CS', 'accessToken' => 'AT', 'expiresAt' => 2000, 'refreshToken' => 'RT'];
        $this->assertSame(DriveStatus::CONNECTED, $drive->status());
        $this->assertSame('Renamed', $drive->name());
        $this->assertSame($expected, $this->service->lastContext->secrets());
        $this->assertSame($expected, $this->box->open($drive->secrets()));
    }

    public function testEditWithoutTokensSkipsTheTest(): void
    {
        $id = $this->createDrive()->id();

        $drive = $this->manager()->save($id, 'Renamed', FakeOAuthService::KEY, self::SIGN_IN, ['clientSecret' => ''], self::ACCESS);

        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $drive->status());
        $this->assertNull($this->service->lastContext);
    }

    #[DataProvider('signInChanges')]
    public function testChangingASignInFieldDropsTokens(array $settings, string $clientSecret): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT', 2000, 'RT'));

        $drive = $this->manager()->save($id, 'G', FakeOAuthService::KEY, $settings, ['clientSecret' => $clientSecret], self::ACCESS);

        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $drive->status());
        $this->assertNull($this->service->lastContext);
        $this->assertSame(['clientSecret' => $clientSecret ?: 'CS'], $this->box->open($drive->secrets()));
    }

    public static function signInChanges(): array
    {
        return [
            'client id'     => [['clientId' => 'CID-2', 'tenant' => 'common'], ''],
            'client secret' => [self::SIGN_IN, 'CS-2'],
            'tenant'        => [['clientId' => 'CID', 'tenant' => 'contoso'], ''],
        ];
    }

    public function testEditKeepsSettingsSavedByTheSignIn(): void
    {
        $id = $this->signedInWithApiHost();

        $drive = $this->manager()->save($id, 'Renamed', FakeOAuthService::KEY, self::SIGN_IN + ['apiHost' => 'evil.example'], ['clientSecret' => ''], self::ACCESS);

        $this->assertSame('api.example.com', $drive->settings()['apiHost']);
        $this->assertSame('api.example.com', $this->service->lastContext->settings()['apiHost']);
    }

    public function testConnectionTestTakesSignInSettingsOnlyFromTheSavedDrive(): void
    {
        $id = $this->signedInWithApiHost();

        $this->manager()->test($id, FakeOAuthService::KEY, self::SIGN_IN + ['apiHost' => 'evil.example'], ['clientSecret' => '']);

        $this->assertSame('api.example.com', $this->service->lastContext->settings()['apiHost']);
    }

    public function testChangedSignInDropsSettingsSavedByTheSignIn(): void
    {
        $id = $this->signedInWithApiHost();

        $drive = $this->manager()->save($id, 'G', FakeOAuthService::KEY, ['clientId' => 'CID-2', 'tenant' => 'common'], ['clientSecret' => ''], self::ACCESS);

        $this->assertArrayNotHasKey('apiHost', $drive->settings());
    }

    public function testFoldersListRootChoicesThenChildFolders(): void
    {
        $cloud = new FakeCloudStorage();
        $docs  = $cloud->add('root', 'Docs', null);
        $cloud->add($docs, 'Sub', null);
        $cloud->add('root', 'a.txt', 'x');
        $this->service->storage = $cloud;
        $id                     = $this->createDrive()->id();

        $this->assertSame([['id' => 'root', 'name' => 'My files']], $this->manager()->folders($id, null));
        $this->assertSame([['id' => $docs, 'name' => 'Docs']], $this->manager()->folders($id, 'root'));
        $this->assertSame(['id' => 'root', 'name' => 'root'], $this->service->lastContext->settings()['startFolder']);
    }

    public function testFoldersRefuseABadFolderId(): void
    {
        $this->service->storage = new FakeCloudStorage();
        $id                     = $this->createDrive()->id();

        $this->expectException(InvalidArgumentException::class);

        $this->manager()->folders($id, "x' or 1=1");
    }

    public function testFoldersNeedACloudDrive(): void
    {
        $id = $this->createDrive()->id();

        $this->expectException(InvalidArgumentException::class);

        $this->manager()->folders($id, null);
    }

    public function testStartFolderChangeWithBackupsNeedsAConfirm(): void
    {
        $id               = $this->driveWithStartFolder('F-old');
        $this->hasBackups = static fn (DriveRecord $drive): bool => true;

        $this->assertTrue($this->manager()->startFolderChangeHidesBackups($id, self::SIGN_IN + ['startFolder' => ['id' => 'F-new', 'name' => 'New']]));
        $this->assertTrue($this->manager()->startFolderChangeHidesBackups($id, self::SIGN_IN));
        $this->assertFalse($this->manager()->startFolderChangeHidesBackups($id, self::SIGN_IN + ['startFolder' => ['id' => 'F-old', 'name' => 'Renamed']]));
    }

    public function testStartFolderChangeWithoutBackupsSaves(): void
    {
        $id = $this->driveWithStartFolder('F-old');

        $this->assertFalse($this->manager()->startFolderChangeHidesBackups($id, self::SIGN_IN + ['startFolder' => ['id' => 'F-new', 'name' => 'New']]));
    }

    public function testUnreadableDriveDoesNotBlockAStartFolderChange(): void
    {
        $id               = $this->driveWithStartFolder('F-old');
        $this->hasBackups = static function (DriveRecord $drive): bool {
            throw new StorageException('Sign in to finish connecting this drive.');
        };

        $this->assertFalse($this->manager()->startFolderChangeHidesBackups($id, self::SIGN_IN + ['startFolder' => ['id' => 'F-new', 'name' => 'New']]));
    }

    public function testEditKeepsTokensSavedByARefresh(): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT-1', 2000, 'RT-1'));
        $this->service->onStorage = function (DriveContext $context) use ($id): void {
            $this->tokens->saveTokens($id, new OAuthTokens('AT-2', 5000, 'RT-2'));
        };

        $this->manager()->save($id, 'Renamed', FakeOAuthService::KEY, self::SIGN_IN, ['clientSecret' => ''], self::ACCESS);

        $this->assertEquals(new OAuthTokens('AT-2', 5000, 'RT-2'), $this->tokens->tokens($id));
    }

    public function testTurningOnKeepsTokensSavedByARefresh(): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT-1', 2000, 'RT-1'));
        $this->service->onStorage = function (DriveContext $context) use ($id): void {
            $this->tokens->saveTokens($id, new OAuthTokens('AT-2', 5000, 'RT-2'));
        };

        $drive = $this->manager()->toggle($id, true);

        $this->assertSame(DriveStatus::CONNECTED, $drive->status());
        $this->assertEquals(new OAuthTokens('AT-2', 5000, 'RT-2'), $this->tokens->tokens($id));
    }

    public function testTurningOnADriveWhoseSignInEndedKeepsTheReasonAndNoTokens(): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT-1', 2000, 'RT-1'));
        $this->service->onStorage = function (DriveContext $context) use ($id): void {
            $this->tokens->markNeedsReconnect($id, 'Sign in again.');

            throw new SignInRequired('Sign in again.');
        };

        $drive = $this->manager()->toggle($id, true);

        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $drive->status());
        $this->assertSame('Sign in again.', $this->records->find($id)->settings()['statusReason']);
        $this->assertNull($this->tokens->tokens($id));
    }

    public function testSaveTokensKeepsOtherSecrets(): void
    {
        $id = $this->createDrive()->id();

        $this->tokens->saveTokens($id, new OAuthTokens('AT-1', 2000, 'RT-1'));
        $this->tokens->saveTokens($id, new OAuthTokens('AT-2', 5000, 'RT-2'));

        $expected = ['clientSecret' => 'CS', 'accessToken' => 'AT-2', 'expiresAt' => 5000, 'refreshToken' => 'RT-2'];
        $this->assertSame($expected, $this->box->open($this->records->find($id)->secrets()));
    }

    public function testMarkNeedsReconnectDropsTokensAndKeepsTheReason(): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT', 2000, 'RT'));

        $this->tokens->markNeedsReconnect($id, 'Fake Cloud ended the sign-in. Sign in again.');

        $drive = $this->records->find($id);
        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $drive->status());
        $this->assertSame('Fake Cloud ended the sign-in. Sign in again.', $drive->settings()['statusReason']);
        $this->assertSame('CID', $drive->settings()['clientId']);
        $this->assertNull($this->tokens->tokens($id));
    }

    public function testNewAndChangedSignInDrivesAreLogged(): void
    {
        $id = $this->createDrive()->id();

        $this->manager()->save($id, 'Renamed', FakeOAuthService::KEY, self::SIGN_IN, ['clientSecret' => ''], self::ACCESS);

        $this->assertSame([
            self::driveRow('drive.add', FakeOAuthService::KEY, 'G'),
            self::driveRow('drive.edit', FakeOAuthService::KEY, 'Renamed'),
        ], $this->activity);
    }

    public function testAnEndedSignInIsLoggedAsADisconnection(): void
    {
        $id             = $this->createDrive()->id();
        $this->activity = [];

        $this->tokens->markNeedsReconnect($id, 'Fake Cloud ended the sign-in. Sign in again.');

        $this->assertSame([self::driveRow('drive.disconnect', FakeOAuthService::KEY, 'G', ['Fake Cloud ended the sign-in. Sign in again.'])], $this->activity);
    }

    public function testS3SecretsNeverKeepUnknownKeys(): void
    {
        $this->assertSame(['accessKey', 'secretKey'], (new S3Service())->secretKeys());
        $this->assertSame([], (new S3Service())->signInKeys());
    }

    public function testRemoveRevokesTheRefreshToken(): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT', 2000, 'RT'));
        $this->http->queue(new HttpResponse(200, [], ''));

        $this->manager()->remove($id);

        $sent = $this->http->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('POST', $sent[0]->method());
        $this->assertSame('https://auth.example.com/revoke', $sent[0]->url());
        $this->assertSame('token=RT', $sent[0]->body());
        $this->assertNull($this->records->find($id));
    }

    public function testFailedRevokeStillRemoves(): void
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT', 2000, 'RT'));
        $this->http->queue(new HttpResponse(500, [], 'RT is bad'));

        $this->manager()->remove($id);

        $this->assertNull($this->records->find($id));
    }

    public function testRemoveWithoutTokensSendsNothing(): void
    {
        $id = $this->createDrive()->id();

        $this->manager()->remove($id);

        $this->assertSame([], $this->http->sent());
        $this->assertNull($this->records->find($id));
    }

    private function signedInWithApiHost(): int
    {
        $id = $this->createDrive()->id();
        $this->tokens->saveTokens($id, new OAuthTokens('AT', 2000, 'RT'));
        $this->tokens->update($id, static fn (DriveRecord $drive, array $secrets): array => [$drive->withSettings($drive->settings() + ['apiHost' => 'api.example.com']), $secrets]);

        return $id;
    }

    private function driveWithStartFolder(string $folderId): int
    {
        return (int) $this->manager()->save(null, 'G', FakeOAuthService::KEY, self::SIGN_IN + ['startFolder' => ['id' => $folderId, 'name' => 'Old']], ['clientSecret' => 'CS'], self::ACCESS)->id();
    }

    private function createDrive(): DriveRecord
    {
        return $this->manager()->save(null, 'G', FakeOAuthService::KEY, self::SIGN_IN, ['clientSecret' => 'CS'], self::ACCESS);
    }

    private function manager(): DriveManager
    {
        $http     = $this->http;
        $registry = new ServiceRegistry([new S3Service(), $this->service]);
        $factory  = new StorageFactory($this->box, static fn (bool $insecure) => $http, $registry);

        return new DriveManager($this->records, $this->box, $factory, static fn (): int => 9, $this->tokens, $this->hasBackups, $this->activityLog());
    }
}
