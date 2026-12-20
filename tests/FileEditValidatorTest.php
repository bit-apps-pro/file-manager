<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Elfinder\RemoteVolumeDriver;
use BitApps\FM\Plugin;
use BitApps\FM\Providers\AccessControlProvider;
use BitApps\FM\Providers\FileEditValidator;
use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;
use BitApps\FM\Providers\PermissionsProvider;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use WP_Mock;

/**
 * The put.pre edit check: local files need the local edit permission; drive files rely on the drive gate.
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
class FileEditValidatorTest extends TestCase
{
    private ReflectionProperty $pluginInstance;

    protected function setUp(): void
    {
        WP_Mock::setUp();
        WP_Mock::userFunction('__', ['return_arg' => 0]);
        WP_Mock::userFunction('esc_html', ['return_arg' => 0]);
        $this->pluginInstance = new ReflectionProperty(Plugin::class, '_instance');
        $this->seedPlugin();
    }

    protected function tearDown(): void
    {
        $this->pluginInstance->setValue(null, null);
        WP_Mock::tearDown();
    }

    public function testDriveFileEditSkipsTheLocalEditPermission(): void
    {
        $volume = $this->getMockBuilder(RemoteVolumeDriver::class)->disableOriginalConstructor()->getMock();
        $args   = ['target' => 'r7_YS50eHQ', 'content' => 'hello'];

        $this->assertNull((new FileEditValidator())->validate('put', $args, null, $volume));
    }

    public function testLocalFileEditNeedsTheLocalEditPermission(): void
    {
        $volume = $this->getMockBuilder(LocalFileSystemDriver::class)->disableOriginalConstructor()->getMock();
        $args   = ['target' => 'l1_YS50eHQ', 'content' => 'hello'];

        $result = (new FileEditValidator())->validate('put', $args, null, $volume);

        $this->assertStringContainsString('Not Authorized to edit file', json_encode($result));
    }

    private function seedPlugin(): void
    {
        $permissions = $this->getMockBuilder(PermissionsProvider::class)->disableOriginalConstructor()->onlyMethods(['currentUserCanRun'])->getMock();
        $permissions->method('currentUserCanRun')->willReturn(false);
        $access = $this->getMockBuilder(AccessControlProvider::class)->disableOriginalConstructor()->onlyMethods(['scanFile'])->getMock();

        $plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Plugin::class, '_container'))->setValue($plugin, ['permissions' => $permissions, 'access_control' => $access]);
        $this->pluginInstance->setValue(null, $plugin);
    }
}
