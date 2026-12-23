<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveRoots;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Elfinder\RemoteVolumeDriver;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Http\Controllers\FileManagerController;
use BitApps\FM\Http\Services\LogService;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\AccessControlProvider;
use BitApps\FM\Providers\FileEditValidator;
use BitApps\FM\Providers\FileManager\FileRoot;
use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceScanner;
use BitApps\FM\Providers\Logger;
use BitApps\FM\Providers\MediaSynchronizer;
use BitApps\FM\Providers\MimeProvider;
use BitApps\FM\Providers\PermissionsProvider;
use BitApps\FM\Providers\PreferenceProvider;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use BitApps\FM\Tests\Drive\InMemoryDriveRecords;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use elFinder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use WP_Mock;

require_once __DIR__ . '/Drive/FakeHttpTransport.php';
require_once __DIR__ . '/Drive/InMemoryDriveRecords.php';
require_once __DIR__ . '/Drive/InMemoryStorage.php';

/**
 * Drives inside the file manager: mounting next to local volumes, no trash, hooks, media sync, logs, zip jobs and upload scans.
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
class DriveMountTest extends TestCase
{
    private const ALL = ['download', 'upload', 'rm', 'paste'];

    private const DRIVE_ID = 7;

    private const DRIVE_ROOT_HASH = 'r7_Lw';

    private string $uploads;

    private string $local;

    private ReflectionProperty $pluginInstance;

    private stdClass $user;

    private SecretBox $box;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        require_once __DIR__ . '/../backend/functions/global.php';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        WP_Mock::setUp();
        WP_Mock::userFunction('__', ['return_arg' => 0]);
        WP_Mock::userFunction('wp_sprintf', ['return' => static fn (string $f, ...$a) => vsprintf($f, $a)]);
        WP_Mock::userFunction('is_ssl', ['return' => false]);

        $this->uploads = sys_get_temp_dir() . '/bfm-mount-' . bin2hex(random_bytes(6));
        $this->local   = $this->uploads . '/file-manager/local';
        mkdir($this->local, 0777, true);
        mkdir($this->uploads . '/file-manager/.tmp', 0777, true);
        mkdir($this->uploads . '/.bitapps-fm-trash/1', 0777, true);
        touch($this->local . '/l.txt');
        WP_Mock::userFunction('wp_upload_dir', ['return' => ['basedir' => $this->uploads]]);

        $this->pluginInstance = new ReflectionProperty(Plugin::class, '_instance');
        $this->user           = new stdClass();
        $this->user->ID       = 3;
        $this->user->roles    = ['editor'];
        $this->box            = new SecretBox('salt');
        $GLOBALS['wp_filesystem'] = new class () {
            /** Tells whether a path is readable. */
            public function is_readable($path): bool
            {
                return is_readable($path);
            }

            /** Tells whether a path is writable. */
            public function is_writable($path): bool
            {
                return is_writable($path);
            }
        };
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploads, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->uploads);
        unset($GLOBALS['wp_filesystem']);
        $this->pluginInstance->setValue(null, null);
        WP_Mock::tearDown();
    }

    public function testLocalVolumesStillLoadWhenADriveFailsToMount(): void
    {
        $storage            = new InMemoryStorage(['a.txt' => 'A']);
        $storage->listError = new StorageException('The service is not reachable.');
        $finder             = $this->finder($storage);

        $start = $finder->exec('open', ['target' => '', 'init' => 1, 'tree' => 1]);
        $drive = $finder->exec('open', ['target' => self::DRIVE_ROOT_HASH]);

        $this->assertArrayNotHasKey('error', $start);
        $this->assertContains('l.txt', array_column($start['files'], 'name'));
        $this->assertContains(self::DRIVE_ROOT_HASH, array_column($start['files'], 'hash'));
        $this->assertArrayHasKey('error', $drive);
    }

    public function testNoTrashVolumeForDrives(): void
    {
        if (!\defined('BITAPPS_FM_MAIN_FILE')) {
            \define('BITAPPS_FM_MAIN_FILE', \dirname(__DIR__) . '/file-manager.php');
        }

        WP_Mock::userFunction('plugin_dir_path', ['return' => $this->uploads . '/']);
        $this->seedController(DriveStatus::CONNECTED);

        $roots = (new FileManagerController())->getFinderOptions()->getRoots();
        $drive = array_values(array_filter($roots, static fn ($root) => $root['driver'] === RemoteVolumeDriver::DRIVER));
        $trash = array_values(array_filter($roots, static fn ($root) => $root['driver'] === 'Trash'));

        $this->assertCount(1, $drive);
        $this->assertNull($drive[0]['trashHash']);
        $this->assertCount(1, $trash);
    }

    public function testFileRootsFilterSeesDriveRoots(): void
    {
        WP_Mock::userFunction('is_user_logged_in', ['return' => false]);
        WP_Mock::userFunction('current_user_can', ['return' => false]);
        WP_Mock::userFunction('trailingslashit', ['return_arg' => 0]);
        WP_Mock::userFunction('home_url', ['return_arg' => 0]);
        WP_Mock::userFunction('set_url_scheme', ['return_arg' => 0]);
        $this->user->ID    = 0;
        $this->user->roles = [];
        $seen              = [];
        $permissions       = $this->seedController(DriveStatus::CONNECTED, ['guest' => ['enabled' => true, 'commands' => ['download']]], false);
        $permissions->method('applyListFilter')->willReturnCallback(static function ($name, array $roots) use (&$seen) {
            $seen = $roots;

            return $roots;
        });

        $roots = (new FileManagerController())->getFileRoots();

        $this->assertCount(2, $seen);
        $this->assertTrue($seen[1]->isRemote());
        $this->assertSame([Plugin::instance()->accessControl(), 'control'], $roots[1]->getOption('_accessControl'));
    }

    public function testMediaSyncSkipsDriveUploads(): void
    {
        $preferences = $this->getMockBuilder(PreferenceProvider::class)->disableOriginalConstructor()->onlyMethods(['isWpMediaSyncEnabled'])->getMock();
        $preferences->expects($this->never())->method('isWpMediaSyncEnabled');
        $this->seedPlugin(['preferences' => $preferences]);
        $sync   = (new ReflectionClass(MediaSynchronizer::class))->newInstanceWithoutConstructor();
        $result = ['added' => [['hash' => 'r7_YS50eHQ', 'mime' => 'text/plain']]];

        $sync->onFileUpload('upload', $result, [], null, $this->driveVolume($this->finder(new InMemoryStorage())));
    }

    public function testLogKeepsServiceForDriveCommands(): void
    {
        $saved   = [];
        $service = $this->getMockBuilder(LogService::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $service->method('save')->willReturnCallback(static function ($command, $details) use (&$saved) {
            $saved = $details;
        });
        $logger = (new ReflectionClass(Logger::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Logger::class, '_logger'))->setValue($logger, $service);
        $finder = $this->finder(new InMemoryStorage(['a.txt' => 'A']));
        $volume = $this->driveVolume($finder);

        $logger->log('file', ['target' => $volume->getHash('/', 'a.txt')], $finder, $volume);

        $this->assertSame('s3', $saved['service'] ?? null);
        $this->assertSame('/a.txt', $saved['files'][0]['path']);
    }

    public function testZipJobRefusesDriveVolume(): void
    {
        $finder = $this->finder(new InMemoryStorage(['a.txt' => 'A']));
        $access = $this->getMockBuilder(AccessControlProvider::class)->disableOriginalConstructor()->onlyMethods([])->getMock();

        $this->expectExceptionObject(new ZipSourceException(ZipSourceException::NOT_SUPPORTED));
        (new ZipSourceScanner($finder, $access))->scan([$this->driveVolume($finder)->getHash('/', 'a.txt')]);
    }

    public function testDisabledDriveHashIsNotFound(): void
    {
        $http    = new FakeHttpTransport();
        $records = new InMemoryDriveRecords();
        $records->save($this->drive(DriveStatus::DISABLED, ['roles' => ['editor' => ['download']]]));
        $roots   = (new DriveRoots($records, $this->factory($http), new DriveAccess(self::ALL, false)))->forUser(3, ['editor']);
        LocalFileSystemDriver::register();
        RemoteVolumeDriver::register();
        $finder = new elFinder(['roots' => array_merge(
            [['driver' => LocalFileSystemDriver::DRIVER, 'path' => $this->local, 'tmbPath' => '']],
            array_map(static fn (FileRoot $root) => $root->getOptions(), $roots)
        )]);

        $result = $finder->exec('open', ['target' => self::DRIVE_ROOT_HASH]);

        $this->assertSame([], $roots);
        $this->assertContains(elFinder::ERROR_DIR_NOT_FOUND, $result['error']);
        $this->assertSame([], $http->sent());
    }

    public function testUploadScanRunsForDriveTarget(): void
    {
        WP_Mock::userFunction('wp_check_filetype_and_ext', ['return' => ['type' => 'text/plain', 'ext' => 'txt']]);
        $file = $this->uploads . '/x.txt';
        file_put_contents($file, '<script>alert(1)</script>');
        $access = $this->seedGate();
        $finder = $this->finder(new InMemoryStorage(), ['upload']);
        $args   = ['target' => self::DRIVE_ROOT_HASH, 'FILES' => ['upload' => ['tmp_name' => [$file], 'name' => ['x.txt']]]];

        $result = $access->checkPermission('upload', $args, $finder);

        $this->assertTrue($result['preventexec'] ?? false);
    }

    private function finder(InMemoryStorage $storage, array $granted = ['download']): elFinder
    {
        LocalFileSystemDriver::register();
        RemoteVolumeDriver::register();
        $drive                 = FileRoot::forDrive($this->drive(DriveStatus::CONNECTED, []), $storage, $granted, [])->getOptions();
        $drive['bitfmTemp']    = new DriveTempFolder($this->uploads . '/tmp');

        return new elFinder(['roots' => [
            ['driver' => LocalFileSystemDriver::DRIVER, 'path' => $this->local, 'tmbPath' => ''],
            $drive,
        ]]);
    }

    private function driveVolume(elFinder $finder): RemoteVolumeDriver
    {
        return $finder->getVolume(self::DRIVE_ROOT_HASH);
    }

    private function drive(string $status, array $access): DriveRecord
    {
        $settings = ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'bucket1'];

        return new DriveRecord(self::DRIVE_ID, 'Cloud', 's3', $status, $settings, $this->box->seal(['accessKey' => 'A', 'secretKey' => 'S']), $access, 1);
    }

    private function factory(?FakeHttpTransport $http = null): StorageFactory
    {
        $http ??= new FakeHttpTransport();

        return new StorageFactory($this->box, static fn (bool $insecure) => $http);
    }

    /**
     * Seeds every service getFinderOptions() and getFileRoots() use; returns the permissions mock.
     */
    private function seedController(string $status, array $access = [], bool $dashboard = true): PermissionsProvider
    {
        WP_Mock::userFunction('current_user_can', ['return' => true]);
        $permissions = $this->getMockBuilder(PermissionsProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['currentUser', 'allCommands', 'getEnabledFileType', 'getMaximumUploadSize', 'isRequestForAdminArea', 'isDisabledForAdmin', 'currentUserRole', 'getGuestPermissions', 'applyListFilter'])
            ->getMock();
        $permissions->method('currentUser')->willReturn($this->user);
        $permissions->method('allCommands')->willReturn(self::ALL);
        $permissions->method('getEnabledFileType')->willReturn(['image']);
        $permissions->method('getMaximumUploadSize')->willReturn(5);
        $permissions->method('isRequestForAdminArea')->willReturn($dashboard);
        $permissions->method('isDisabledForAdmin')->willReturn($dashboard);
        $permissions->method('currentUserRole')->willReturn('administrator');
        $permissions->method('getGuestPermissions')->willReturn(['path' => $this->local, 'commands' => ['download']]);

        $preferences = $this->getMockBuilder(PreferenceProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRootPath', 'getRootUrl', 'getRootVolumeName', 'isTrashAllowed', 'zipSizeLimitBytes'])
            ->getMock();
        $preferences->method('getRootPath')->willReturn($this->local);
        $preferences->method('getRootUrl')->willReturn('');
        $preferences->method('getRootVolumeName')->willReturn('Home');
        $preferences->method('isTrashAllowed')->willReturn(true);
        $preferences->method('zipSizeLimitBytes')->willReturn(0);

        $mimes = $this->getMockBuilder(MimeProvider::class)->disableOriginalConstructor()->onlyMethods(['getTypes'])->getMock();
        $mimes->method('getTypes')->willReturn(['image', 'text']);

        $records = new InMemoryDriveRecords();
        $records->save($this->drive($status, $access));

        $this->seedPlugin([
            'permissions'         => $permissions,
            'preferences'         => $preferences,
            'mimes'               => $mimes,
            'access_control'      => $this->getMockBuilder(AccessControlProvider::class)->disableOriginalConstructor()->onlyMethods([])->getMock(),
            'file_edit_validator' => $this->getMockBuilder(FileEditValidator::class)->disableOriginalConstructor()->getMock(),
            'media_sync'          => (new ReflectionClass(MediaSynchronizer::class))->newInstanceWithoutConstructor(),
            'logger'              => (new ReflectionClass(Logger::class))->newInstanceWithoutConstructor(),
            'drives'              => new DriveRoots($records, $this->factory(), new DriveAccess(self::ALL, $dashboard)),
        ]);

        return $permissions;
    }

    /**
     * Seeds the command gate for an editor whose local rules grant nothing and whose uploads are scanned.
     */
    private function seedGate(): AccessControlProvider
    {
        $permissions = $this->getMockBuilder(PermissionsProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['currentUser', 'currentUserCanRun', 'allCommands', 'commandLabel', 'isCurrentRoleHasPermission', 'isCurrentUserHasPermission', 'getEnabledCommandsForPath', 'requestContext', 'getEnabledFileType'])
            ->getMock();
        $permissions->method('currentUser')->willReturn($this->user);
        $permissions->method('allCommands')->willReturn(self::ALL);
        $permissions->method('commandLabel')->willReturn('');
        $permissions->method('getEnabledCommandsForPath')->willReturn([]);
        $permissions->method('requestContext')->willReturn(PermissionsProvider::CONTEXT_FRONTEND);
        $permissions->method('getEnabledFileType')->willReturn(['text']);
        $access = $this->getMockBuilder(AccessControlProvider::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $this->seedPlugin(['permissions' => $permissions, 'access_control' => $access]);

        return $access;
    }

    private function seedPlugin(array $container): void
    {
        $plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Plugin::class, '_container'))->setValue($plugin, $container);
        $this->pluginInstance->setValue(null, $plugin);
    }
}
