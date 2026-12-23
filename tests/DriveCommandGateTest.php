<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveRoots;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Drive\Elfinder\RemoteVolumeDriver;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\AccessControlProvider;
use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;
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
 * The command gate and the per-item callback on drive volumes: drive rules, never local path checks, netmount refused.
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
class DriveCommandGateTest extends TestCase
{
    private const ALL = ['download', 'upload', 'rm', 'paste', 'edit'];

    private string $uploads;

    private string $local;

    private ReflectionProperty $pluginInstance;

    private stdClass $user;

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

        $this->uploads = sys_get_temp_dir() . '/bfm-gate-' . bin2hex(random_bytes(6));
        $this->local   = $this->uploads . '/file-manager/local';
        mkdir($this->local, 0777, true);
        mkdir($this->uploads . '/file-manager/.zipjobs/job1', 0777, true);
        touch($this->local . '/l.txt');
        WP_Mock::userFunction('wp_upload_dir', ['return' => ['basedir' => $this->uploads]]);

        $this->pluginInstance = new ReflectionProperty(Plugin::class, '_instance');
        $this->user           = new stdClass();
        $this->user->ID       = 5;
        $this->user->roles    = ['editor'];
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploads, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($this->uploads);
        $this->pluginInstance->setValue(null, null);
        WP_Mock::tearDown();
    }

    public function testNetmountAlwaysRefused(): void
    {
        $access = $this->seed(['canRun' => true]);

        $this->assertTrue($access->checkPermission('netmount')['preventexec'] ?? false);
    }

    public function testDriveCommandAllowedByRule(): void
    {
        $access = $this->seed();
        $finder = $this->finder(['download']);

        $this->assertNull($access->checkPermission('file', ['target' => $this->driveHash($finder, '/a.txt')], $finder));
    }

    public function testDriveCommandRefusedWithoutRule(): void
    {
        $access = $this->seed(['canRun' => true]);
        $finder = $this->finder(['download']);

        $this->assertTrue($access->checkPermission('rm', ['targets' => [$this->driveHash($finder, '/a.txt')]], $finder)['preventexec'] ?? false);
    }

    public function testPasteFromLocalToDriveNeedsBoth(): void
    {
        $access = $this->seed(['canRun' => true]);
        $finder = $this->finder(['download']);
        $args   = ['targets' => [$this->localHash($finder, '/l.txt')], 'dst' => $this->driveHash($finder, '/')];

        $this->assertTrue($access->checkPermission('paste', $args, $finder)['preventexec'] ?? false);
        $this->assertNull($this->seed(['canRun' => true])->checkPermission('paste', $args, $this->finder(['paste'])));
    }

    public function testDrivePathLikeLocalPrivatePathIsNotTreatedAsLocal(): void
    {
        $access = $this->seed();
        $volume = $this->driveVolume($this->finder(['download']));
        $path   = $this->uploads . '/file-manager/.zipjobs/job1';

        $this->assertNull($access->control('read', $path, '', $volume, true, $path));
        $this->assertNull($access->control('hidden', $path, '', $volume, true, $path));
    }

    public function testLocalPrivatePathStillLocked(): void
    {
        $access = $this->seed();
        $path   = $this->uploads . '/file-manager/.zipjobs/job1';

        $this->assertFalse($access->control('read', $path, '', new stdClass(), true, '/.zipjobs/job1'));
    }

    public function testBackupFolderHiddenAndLockedOnDrive(): void
    {
        $access = $this->seed();
        $volume = $this->driveVolume($this->finder(self::ALL));

        $this->assertTrue($access->control('hidden', '/bit-file-manager-backups', '', $volume, true, '/bit-file-manager-backups'));
        $this->assertTrue($access->control('locked', '/bit-file-manager-backups/x.zip', '', $volume, false, '/bit-file-manager-backups/x.zip'));
        $this->assertFalse($access->control('read', '/bit-file-manager-backups/x.zip', '', $volume, false, '/bit-file-manager-backups/x.zip'));
        $this->assertFalse($access->control('write', '/bit-file-manager-backups', '', $volume, true, '/bit-file-manager-backups'));
    }

    public function testFiltersSeeDrivePathFormat(): void
    {
        $access = $this->seed();
        $finder = $this->finder(['download']);
        WP_Mock::onFilter('bitapps_fm_can_run_command')
            ->with(true, 'download', ['bitfm-drive://7/docs/b.txt'], $this->user, PermissionsProvider::CONTEXT_FRONTEND)
            ->reply(false);

        $result = $access->checkPermission('file', ['target' => $this->driveHash($finder, '/docs/b.txt')], $finder);

        $this->assertTrue($result['preventexec'] ?? false);
    }

    public function testDriveOnlyUserPassesTheBackstopForGrantedCommands(): void
    {
        $access = $this->seed(['driveRules' => ['roles' => ['editor' => ['upload']]]]);

        $this->assertNull($access->checkPermission('upload'));
        $this->assertNull($access->checkPermission('ls'));
    }

    public function testBackstopRefusesCommandsNoDriveGrants(): void
    {
        $access = $this->seed(['driveRules' => ['roles' => ['editor' => ['upload']]]]);

        $this->assertTrue($access->checkPermission('rm')['preventexec'] ?? false);
    }

    public function testDriveGrantDoesNotOpenLocalTargets(): void
    {
        $access = $this->seed(['driveRules' => ['roles' => ['editor' => ['upload']]]]);
        $finder = $this->finder(['upload']);

        $this->assertTrue($access->checkPermission('upload', ['target' => $this->localHash($finder, '/')], $finder)['preventexec'] ?? false);
    }

    private function seed(array $opts = []): AccessControlProvider
    {
        $permissions = $this->getMockBuilder(PermissionsProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['currentUser', 'currentUserCanRun', 'allCommands', 'commandLabel', 'isCurrentRoleHasPermission', 'isCurrentUserHasPermission', 'getEnabledCommandsForPath', 'requestContext', 'getEnabledFileType'])
            ->getMock();
        $permissions->method('currentUser')->willReturn($this->user);
        $permissions->method('currentUserCanRun')->willReturn($opts['canRun'] ?? false);
        $permissions->method('allCommands')->willReturn(self::ALL);
        $permissions->method('commandLabel')->willReturn('');
        $permissions->method('isCurrentRoleHasPermission')->willReturn(false);
        $permissions->method('isCurrentUserHasPermission')->willReturn(false);
        $permissions->method('getEnabledCommandsForPath')->willReturn(($opts['canRun'] ?? false) ? ['*'] : []);
        $permissions->method('requestContext')->willReturn(PermissionsProvider::CONTEXT_FRONTEND);
        $permissions->method('getEnabledFileType')->willReturn(['javascript']);

        $settings = $this->getMockBuilder(PreferenceProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getVisibilityOfHiddenFile', 'isHiddenFolderAllowed'])
            ->getMock();

        $access = $this->getMockBuilder(AccessControlProvider::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $access->settings = $settings;

        $plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Plugin::class, '_container'))->setValue($plugin, ['permissions' => $permissions, 'access_control' => $access, 'preferences' => $settings, 'drives' => $this->drives($opts['driveRules'] ?? [])]);
        $this->pluginInstance->setValue(null, $plugin);

        return $access;
    }

    private function drives(array $rules): DriveRoots
    {
        $records = new InMemoryDriveRecords();
        if ($rules !== []) {
            $records->save(new DriveRecord(null, 'Drive', 's3', DriveStatus::CONNECTED, [], '', $rules, 1));
        }

        $factory = new StorageFactory(new SecretBox('salt'), static fn (bool $insecure) => new FakeHttpTransport());

        return new DriveRoots($records, $factory, new DriveAccess(self::ALL, false));
    }

    private function finder(array $granted): elFinder
    {
        LocalFileSystemDriver::register();
        RemoteVolumeDriver::register();

        return new elFinder(['roots' => [
            ['driver' => LocalFileSystemDriver::DRIVER, 'path' => $this->local, 'tmbPath' => ''],
            [
                'driver'        => RemoteVolumeDriver::DRIVER,
                'alias'         => 'Drive',
                'bitfmDriveId'  => 7,
                'bitfmService'  => 's3',
                'bitfmCommands' => $granted,
                'bitfmStorage'  => new InMemoryStorage(['a.txt' => 'A', 'docs/b.txt' => 'B']),
                'bitfmTemp'     => new DriveTempFolder($this->uploads . '/tmp'),
            ],
        ]]);
    }

    private function volumes(elFinder $finder): array
    {
        return array_values((new ReflectionProperty(elFinder::class, 'volumes'))->getValue($finder));
    }

    private function driveVolume(elFinder $finder): RemoteVolumeDriver
    {
        return $this->volumes($finder)[1];
    }

    private function driveHash(elFinder $finder, string $path): string
    {
        return $this->driveVolume($finder)->getHash($path);
    }

    private function localHash(elFinder $finder, string $relative): string
    {
        return $this->volumes($finder)[0]->getHash($this->local . $relative);
    }
}
