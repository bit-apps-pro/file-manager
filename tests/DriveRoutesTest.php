<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\DriveManager;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Http\Controllers\DriveController;
use BitApps\FM\Http\Requests\Drives\DriveConnectRequest;
use BitApps\FM\Http\Requests\Drives\DriveDeleteRequest;
use BitApps\FM\Http\Requests\Drives\DriveFoldersRequest;
use BitApps\FM\Http\Requests\Drives\DriveListRequest;
use BitApps\FM\Http\Requests\Drives\DriveSaveRequest;
use BitApps\FM\Http\Requests\Drives\DriveTestRequest;
use BitApps\FM\Http\Requests\Drives\DriveToggleRequest;
use BitApps\FM\Http\Requests\Drives\DriveUsersRequest;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\PermissionsProvider;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use BitApps\FM\Tests\Drive\InMemoryDriveRecords;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Request\Request;
use BitApps\FM\Vendor\BitApps\WPKit\Http\Response;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use WP_Mock;

require_once __DIR__ . '/Drive/FakeHttpTransport.php';
require_once __DIR__ . '/Drive/InMemoryDriveRecords.php';

/**
 * The drives REST routes: who may call them, how bad input and failed tests answer, and that no secret ever goes back.
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
class DriveRoutesTest extends TestCase
{
    private const SETTINGS = ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'bucket1'];

    private const SECRET = 'SK-123';

    private InMemoryDriveRecords $records;

    private FakeHttpTransport $http;

    private ReflectionProperty $pluginInstance;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        WP_Mock::userFunction('apply_filters', ['return' => static fn ($tag, $value) => $value]);
        WP_Mock::userFunction('admin_url', ['return' => static fn (string $path): string => 'https://example.com/wp-admin/' . $path]);
        $this->records        = new InMemoryDriveRecords();
        $this->http           = new FakeHttpTransport();
        $this->pluginInstance = new ReflectionProperty(Plugin::class, '_instance');
        $this->seedPlugin();
    }

    protected function tearDown(): void
    {
        Response::reset();
        $this->pluginInstance->setValue(null, null);
        WP_Mock::tearDown();
    }

    /**
     * Every drives route request class.
     */
    public static function requests(): array
    {
        return [
            'get'     => [DriveListRequest::class],
            'test'    => [DriveTestRequest::class],
            'save'    => [DriveSaveRequest::class],
            'toggle'  => [DriveToggleRequest::class],
            'delete'  => [DriveDeleteRequest::class],
            'users'   => [DriveUsersRequest::class],
            'connect' => [DriveConnectRequest::class],
            'folders' => [DriveFoldersRequest::class],
        ];
    }

    #[DataProvider('requests')]
    public function testAllRoutesRefuseUsersWithoutCapability(string $class): void
    {
        WP_Mock::userFunction('current_user_can', ['return' => false]);

        $this->assertFalse(self::request($class, [])->authorize());
    }

    #[DataProvider('requests')]
    public function testDriveManagersMayUseEveryRoute(string $class): void
    {
        WP_Mock::userFunction('current_user_can', ['return' => static fn (string $cap): bool => $cap === 'manage_options']);

        $this->assertTrue(self::request($class, [])->authorize());
    }

    public function testInvalidBucketRejected(): void
    {
        $this->controller()->save($this->saveRequest(['bucket' => 'Bad_Bucket']));

        $this->assertSame(422, Response::getHttpStatusCode());
        $this->assertSame('The bucket name is not valid.', Response::getMessage());
        $this->assertSame([], $this->records->all());
    }

    public function testRegionAutoAccepted(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<ListBucketResult/>'));

        $this->controller()->test(self::request(DriveTestRequest::class, [
            'service'  => 's3',
            'settings' => ['region' => 'auto'] + self::SETTINGS,
            'secrets'  => ['accessKey' => 'AK', 'secretKey' => self::SECRET],
        ]));

        $this->assertSame(200, Response::getHttpStatusCode());
        $this->assertSame(['ok' => true], Response::getData());
    }

    public function testFailedTestIsABadRequest(): void
    {
        $this->http->queue(new HttpResponse(403, [], '<Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>'));

        $this->controller()->save($this->saveRequest());

        $this->assertSame(400, Response::getHttpStatusCode());
        $this->assertSame([], $this->records->all());
    }

    public function testStartFolderChangeWithBackupsAsksForAConfirm(): void
    {
        $box      = new SecretBox('salt');
        $settings = ['clientId' => 'c', 'startFolder' => ['id' => 'F-old', 'name' => 'Old']];
        $id       = $this->records->save(new DriveRecord(null, 'G', 'google', DriveStatus::NEEDS_RECONNECT, $settings, $box->seal(['clientSecret' => 'CS']), [], 1))->id();

        $this->controller(static fn (DriveRecord $drive): bool => true)->save(self::request(DriveSaveRequest::class, [
            'id'       => $id,
            'name'     => 'G',
            'service'  => 'google',
            'settings' => ['clientId' => 'c', 'startFolder' => ['id' => 'F-new', 'name' => 'New']],
            'secrets'  => ['clientSecret' => ''],
            'access'   => [],
        ]));

        $this->assertSame(409, Response::getHttpStatusCode());
        $this->assertSame('Backups saved under the old folder will not show in the list. They stay in the cloud.', Response::getMessage());
        $this->assertSame(['confirm' => 'startFolder'], Response::getData());
        $this->assertSame($settings, $this->records->find($id)->settings());
    }

    public function testUnknownDriveIsNotFound(): void
    {
        $this->controller()->toggle(self::request(DriveToggleRequest::class, ['id' => 99, 'enabled' => 'false']));

        $this->assertSame(404, Response::getHttpStatusCode());
    }

    public function testSaveKeepsOnlyKnownRolesAndUsers(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<ListBucketResult/>'));

        $this->controller()->save($this->saveRequest([], ['roles' => ['editor' => ['download'], 'hacker' => ['rm']], 'users' => ['abc' => ['rm'], '4' => ['upload']]]));

        $access = $this->records->all()[0]->access();
        $this->assertSame(['editor' => ['download']], $access['roles']);
        $this->assertSame(['4' => ['upload']], $access['users']);
    }

    public function testResponsesNeverContainSecretValues(): void
    {
        $this->http->queue(new HttpResponse(200, [], '<ListBucketResult/>'));
        $controller = $this->controller();

        $controller->save($this->saveRequest());
        $saved = $this->responseJson();
        $id    = $this->records->all()[0]->id();
        Response::reset();
        $controller->get(self::request(DriveListRequest::class, []));
        $listed = $this->responseJson();
        Response::reset();
        $controller->delete(self::request(DriveDeleteRequest::class, ['id' => $id]));

        $this->assertStringNotContainsString(self::SECRET, $saved);
        $this->assertStringNotContainsString(self::SECRET, $listed);
        $this->assertStringContainsString('"secretsSaved":true', $listed);
        $this->assertSame(['id' => $id], Response::getData());
        $this->assertSame([], $this->records->all());
    }

    public function testGetNamesTheUsersInAccessRules(): void
    {
        $this->records->save(new DriveRecord(null, 'D', 's3', 'connected', self::SETTINGS, '', ['users' => ['4' => ['download']]], 1));
        WP_Mock::userFunction('get_users', [
            'args'   => [['include' => [4], 'fields' => ['ID', 'display_name', 'user_login']]],
            'return' => [(object) ['ID' => '4', 'display_name' => 'Ann', 'user_login' => 'ann']],
        ]);

        $this->controller()->get(self::request(DriveListRequest::class, []));

        $this->assertSame([['ID' => 4, 'display_name' => 'Ann', 'user_login' => 'ann']], Response::getData()['users']);
    }

    public function testGetLooksUpNoUsersWithoutUserRules(): void
    {
        $this->records->save(new DriveRecord(null, 'D', 's3', 'connected', self::SETTINGS, '', ['roles' => ['editor' => ['download']]], 1));
        WP_Mock::userFunction('get_users', ['times' => 0]);

        $this->controller()->get(self::request(DriveListRequest::class, []));

        $this->assertSame([], Response::getData()['users']);
        $this->assertSame('https://example.com/wp-admin/admin-post.php', Response::getData()['redirectUrl']);
    }

    public function testUsersRouteFindsUsersByText(): void
    {
        WP_Mock::userFunction('get_users', [
            'args'   => [['search' => '*an*', 'search_columns' => ['user_login', 'display_name', 'user_email'], 'number' => 20, 'fields' => ['ID', 'display_name', 'user_login']]],
            'return' => [(object) ['ID' => '4', 'display_name' => 'Ann', 'user_login' => 'ann']],
        ]);

        $this->controller()->users(self::request(DriveUsersRequest::class, ['search' => 'an']));

        $this->assertSame(['users' => [['ID' => 4, 'display_name' => 'Ann', 'user_login' => 'ann']]], Response::getData());
    }

    private function saveRequest(array $settings = [], array $access = []): DriveSaveRequest
    {
        return self::request(DriveSaveRequest::class, [
            'name'     => 'Backups',
            'service'  => 's3',
            'settings' => $settings + self::SETTINGS,
            'secrets'  => ['accessKey' => 'AK', 'secretKey' => self::SECRET],
            'access'   => $access,
        ]);
    }

    private function responseJson(): string
    {
        return (string) json_encode(['data' => Response::getData(), 'message' => Response::getMessage()]);
    }

    private function controller(?callable $hasBackups = null): DriveController
    {
        $box     = new SecretBox('salt');
        $factory = new StorageFactory($box, fn (bool $insecure): FakeHttpTransport => $this->http);

        return new DriveController(new DriveManager($this->records, $box, $factory, static fn (): int => 1, null, $hasBackups));
    }

    private function seedPlugin(): void
    {
        $permissions = $this->getMockBuilder(PermissionsProvider::class)->disableOriginalConstructor()->onlyMethods(['allRoles', 'allCommands'])->getMock();
        $permissions->method('allRoles')->willReturn(['administrator', 'editor']);
        $permissions->method('allCommands')->willReturn(['download', 'upload', 'rm']);
        $plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Plugin::class, '_container'))->setValue($plugin, ['permissions' => $permissions]);
        $this->pluginInstance->setValue(null, $plugin);
    }

    /**
     * @template T of Request
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function request(string $class, array $fields)
    {
        $request = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        foreach ($fields as $name => $value) {
            $request->{$name} = $value;
        }

        return $request;
    }
}
