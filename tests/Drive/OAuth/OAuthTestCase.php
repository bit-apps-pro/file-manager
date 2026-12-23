<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\OAuth;

use BitApps\FM\Drive\DriveLock;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\DriveTokenStore;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Service\S3Service;
use BitApps\FM\Drive\Service\ServiceRegistry;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Tests\Backup\BackupTempDir;
use BitApps\FM\Tests\Drive\CollectsActivity;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use BitApps\FM\Tests\Drive\FakeOAuthService;
use BitApps\FM\Tests\Drive\InMemoryDriveRecords;
use PHPUnit\Framework\TestCase;
use WP_Mock;

require_once __DIR__ . '/../CollectsActivity.php';
require_once __DIR__ . '/../FakeHttpTransport.php';
require_once __DIR__ . '/../InMemoryDriveRecords.php';
require_once __DIR__ . '/../FakeOAuthService.php';
require_once __DIR__ . '/../../Backup/BackupTempDir.php';
require_once __DIR__ . '/../../../backend/functions/global.php';

/**
 * Shared set-up for sign-in tests: a fake sign-in service, drives in memory, transients in an array and a fixed clock.
 *
 * @internal
 *
 * @coversNothing
 */
abstract class OAuthTestCase extends TestCase
{
    use BackupTempDir;
    use CollectsActivity;

    protected const NOW = 1000;

    protected const ACCESS = ['roles' => [], 'users' => [], 'guest' => ['enabled' => false, 'commands' => []]];

    protected InMemoryDriveRecords $records;

    protected SecretBox $box;

    protected FakeOAuthService $service;

    protected FakeHttpTransport $http;

    protected DriveTokenStore $store;

    protected int $now = self::NOW;

    /**
     * @var array<string, mixed>
     */
    protected array $transients = [];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        WP_Mock::userFunction('set_transient', ['return' => function (string $key, $value): bool {
            $this->transients[$key] = $value;

            return true;
        }]);
        WP_Mock::userFunction('get_transient', ['return' => fn (string $key) => $this->transients[$key] ?? false]);
        WP_Mock::userFunction('delete_transient', ['return' => function (string $key): bool {
            unset($this->transients[$key]);

            return true;
        }]);

        $this->makeTempDir();
        $this->records = new InMemoryDriveRecords();
        $this->box     = new SecretBox('salt');
        $this->service = new FakeOAuthService();
        $this->http    = new FakeHttpTransport();
        $this->store   = new DriveTokenStore($this->records, $this->box, new DriveLock(new DriveTempFolder($this->dir), 0));
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
        WP_Mock::tearDown();
    }

    protected function clock(): callable
    {
        return fn (): int => $this->now;
    }

    protected function factory(): StorageFactory
    {
        $http = $this->http;

        return new StorageFactory($this->box, static fn (bool $insecure) => $http, new ServiceRegistry([new S3Service(), $this->service]), $this->store, $this->clock());
    }

    protected function drive(array $secrets = []): DriveRecord
    {
        return $this->records->save(new DriveRecord(
            null,
            'Cloud',
            FakeOAuthService::KEY,
            DriveStatus::NEEDS_RECONNECT,
            ['clientId' => 'CID', 'tenant' => 'common'],
            $this->box->seal(['clientSecret' => 'CS'] + $secrets),
            self::ACCESS,
            9
        ));
    }

    protected function answer(int $status, array $body): void
    {
        $this->http->queue(new HttpResponse($status, ['content-type' => 'application/json'], (string) json_encode($body)));
    }

    protected function lastRequest(): HttpRequest
    {
        $sent = $this->http->sent();

        return end($sent);
    }

    protected function formOf(HttpRequest $request): array
    {
        parse_str($request->body(), $form);

        return $form;
    }
}
