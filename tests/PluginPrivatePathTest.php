<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Plugin;
use BitApps\FM\Providers\AccessControlProvider;
use BitApps\FM\Providers\PermissionsProvider;
use BitApps\FM\Providers\PreferenceProvider;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use WP_Mock;

/**
 * S4: the plugin temp (`.tmp`), thumbnail (`.tmb`) and zip job (`.zipjobs`) folders are always unreadable,
 * unwritable, hidden and locked, whatever the hidden-file settings or the file_access filter say. Only items
 * in a sub-folder of `.tmp` (elFinder's extract quarantine) keep the normal `write` answer, which extract relies on.
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
final class PluginPrivatePathTest extends TestCase
{
    private const ATTRIBUTES = ['read' => false, 'write' => false, 'hidden' => true, 'locked' => true];

    private const JOB_ID = '0123456789abcdef0123456789abcdef';

    private ReflectionProperty $pluginInstance;

    private string $uploads;

    private string $base;

    protected function setUp(): void
    {
        WP_Mock::setUp();

        $this->uploads = sys_get_temp_dir() . '/fm-private-' . uniqid('', true);
        $this->base    = $this->uploads . '/file-manager';
        foreach (['.tmp/job', '.tmb/sub', '.zipjobs/' . self::JOB_ID, '.zipjobsx', '.tmpx', '.tmp2', 'docs', '.drivetmp', '.backupjobs/20261220-153000-a1b2c3'] as $dir) {
            mkdir($this->base . '/' . $dir, 0777, true);
        }
        touch($this->base . '/.tmp/other-user.zip');
        touch($this->base . '/.tmp/job/entry.txt');
        touch($this->base . '/.tmpfoo');
        touch($this->base . '/.zipjobs/' . self::JOB_ID . '/archive.zip');
        touch($this->base . '/.drivetmp/drv-abc');
        touch($this->base . '/.backupjobs/20261220-153000-a1b2c3/database-001.zip');
        symlink($this->base . '/.tmp', $this->base . '/docs/link');

        WP_Mock::userFunction('wp_upload_dir', ['return' => ['basedir' => $this->uploads]]);

        $this->pluginInstance = new ReflectionProperty(Plugin::class, '_instance');
    }

    protected function tearDown(): void
    {
        $this->pluginInstance->setValue(null, null);
        $this->removeTree($this->uploads);
        WP_Mock::tearDown();
    }

    /**
     * Paths that must stay locked, relative to the plugin upload base.
     */
    public static function privatePaths(): array
    {
        return [
            'temp folder'               => ['/.tmp'],
            'temp folder, trailing sep' => ['/.tmp/'],
            'file in temp'              => ['/.tmp/other-user.zip'],
            'subfolder in temp'         => ['/.tmp/job'],
            'new name in temp'          => ['/.tmp/new-upload.php'],
            'dot-dot into temp'         => ['/docs/../.tmp/other-user.zip'],
            'symlink to temp'           => ['/docs/link'],
            'file via symlink'          => ['/docs/link/other-user.zip'],
            'thumbnail folder'          => ['/.tmb'],
            'zip jobs folder'           => ['/.zipjobs'],
            'drive temp folder'         => ['/.drivetmp'],
            'drive temp file'           => ['/.drivetmp/drv-abc'],
            'backup jobs folder'        => ['/.backupjobs'],
            'backup part in a job'      => ['/.backupjobs/20261220-153000-a1b2c3/database-001.zip'],
            'zip job folder'            => ['/.zipjobs/' . self::JOB_ID],
            'zip in a job folder'       => ['/.zipjobs/' . self::JOB_ID . '/archive.zip'],
            'new file in a job folder'  => ['/.zipjobs/' . self::JOB_ID . '/state.json'],
        ];
    }

    /**
     * Paths that must keep the normal settings-driven policy.
     */
    public static function publicPaths(): array
    {
        return [
            'sibling .tmpx folder' => ['/.tmpx'],
            'sibling .tmp2 folder' => ['/.tmp2'],
            'sibling .tmpfoo file' => ['/.tmpfoo'],
            'sibling .zipjobsx'    => ['/.zipjobsx'],
            'normal folder'        => ['/docs'],
            'plugin base itself'   => [''],
        ];
    }

    /**
     * Every hidden-file setting combination: [show hidden, create hidden].
     */
    public static function settingCombinations(): array
    {
        return [
            'both off' => [false, false],
            'show on'  => [true, false],
            'both on'  => [true, true],
        ];
    }

    #[DataProvider('privatePaths')]
    public function testPrivatePathIsDeniedAndLockedWithBothHiddenSettingsOn(string $relative): void
    {
        $access = $this->accessControl(true, true);

        $this->assertSame(self::ATTRIBUTES, $this->attributes($access, $this->base . $relative));
    }

    #[DataProvider('publicPaths')]
    public function testSiblingsAndNormalFoldersAreNotPrivate(string $relative): void
    {
        $access = $this->accessControl(true, true);

        $attributes = $this->attributes($access, $this->base . $relative);

        $this->assertNotFalse($attributes['read']);
        $this->assertNotFalse($attributes['write']);
        $this->assertNotTrue($attributes['hidden']);
        $this->assertNotTrue($attributes['locked']);
    }

    #[DataProvider('settingCombinations')]
    public function testLockDoesNotDependOnSettings(bool $showHidden, bool $createHidden): void
    {
        $access = $this->accessControl($showHidden, $createHidden);

        $this->assertSame(self::ATTRIBUTES, $this->attributes($access, $this->base . '/.tmp/other-user.zip'));
    }

    #[DataProvider('settingCombinations')]
    public function testExtractWorkItemStaysHiddenButKeepsNormalWritePolicy(bool $showHidden, bool $createHidden): void
    {
        $access = $this->accessControl($showHidden, $createHidden);

        $entry = $this->attributes($access, $this->base . '/.tmp/job/entry.txt');
        $this->assertSame(['read' => false, 'write' => null, 'hidden' => true, 'locked' => true], $entry);

        $dotEntry = $access->control('write', $this->base . '/.tmp/job/.htaccess', '', null, false, '/.tmp/job/.htaccess');
        $this->assertSame($createHidden, $dotEntry);
    }

    /**
     * Items in sub-folders of the other private folders.
     */
    public static function lockedSubFolderItems(): array
    {
        return [
            'zip job file'     => ['/.zipjobs/' . self::JOB_ID . '/archive.zip'],
            'zip job new file' => ['/.zipjobs/' . self::JOB_ID . '/.htaccess'],
            'thumbnail file'   => ['/.tmb/sub/thumb.png'],
        ];
    }

    #[DataProvider('lockedSubFolderItems')]
    public function testOnlyTempSubFoldersKeepTheWriteAnswer(string $relative): void
    {
        foreach (self::settingCombinations() as [$showHidden, $createHidden]) {
            $access = $this->accessControl($showHidden, $createHidden, true);

            $this->assertSame(self::ATTRIBUTES, $this->attributes($access, $this->base . $relative));
        }
    }

    public function testFileAccessFilterCannotReopenPrivatePath(): void
    {
        $access = $this->accessControl(true, true, true);

        $this->assertSame(self::ATTRIBUTES, $this->attributes($access, $this->base . '/.tmp'));
        $this->assertTrue($access->control('read', $this->base . '/docs', '', null, true, '/docs'));
    }

    /**
     * Deletes the fixture tree without following its symlink.
     */
    private function removeTree(string $dir): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    /**
     * read/write/hidden/locked verdicts of control() for one absolute path.
     */
    private function attributes(AccessControlProvider $access, string $path): array
    {
        $relPath = '/' . ltrim(substr($path, \strlen($this->base)), '/');
        $result  = [];
        foreach (array_keys(self::ATTRIBUTES) as $attr) {
            $result[$attr] = $access->control($attr, $path, '', null, null, $relPath);
        }

        return $result;
    }

    /**
     * AccessControlProvider with the given hidden-file settings and a file_access filter that passes through or forces true.
     */
    private function accessControl(bool $showHidden, bool $createHidden, bool $filterForcesTrue = false): AccessControlProvider
    {
        $permissions = $this->getMockBuilder(PermissionsProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['applyContextFilter'])
            ->getMock();
        $permissions->method('applyContextFilter')->willReturnCallback(
            static function (string $name, $value) use ($filterForcesTrue) {
                return $filterForcesTrue ? true : $value;
            }
        );

        $plugin    = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        $container = new ReflectionProperty(Plugin::class, '_container');
        $container->setValue($plugin, ['permissions' => $permissions]);
        $this->pluginInstance->setValue(null, $plugin);

        $settings = $this->getMockBuilder(PreferenceProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getVisibilityOfHiddenFile', 'isHiddenFolderAllowed'])
            ->getMock();
        $settings->method('getVisibilityOfHiddenFile')->willReturn($showHidden);
        $settings->method('isHiddenFolderAllowed')->willReturn($createHidden);

        $access = $this->getMockBuilder(AccessControlProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $access->settings = $settings;

        return $access;
    }
}
