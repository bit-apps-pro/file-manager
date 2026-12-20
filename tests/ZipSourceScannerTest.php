<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Plugin;
use BitApps\FM\Providers\AccessControlProvider;
use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;
use BitApps\FM\Providers\FileManager\Zip\ZipSource;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceException;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceScanner;
use BitApps\FM\Providers\PermissionsProvider;
use BitApps\FM\Providers\PreferenceProvider;
use elFinder;
use elFinderVolumeDriver;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;
use WP_Mock;

/**
 * B3c / S5: the zip source lists only what the user may see and read, through the user's own elFinder volume.
 *
 * @internal
 *
 * @coversNothing
 */
#[AllowMockObjectsWithoutExpectations]
final class ZipSourceScannerTest extends TestCase
{
    private const MAIN_VOLUME = 0;

    private const OTHER_VOLUME = 1;

    private const STOCK_VOLUME = 2;

    private const MTIME = 1700000000;

    private ReflectionProperty $pluginInstance;

    private string $uploads;

    private string $root;

    private string $otherRoot;

    private string $stockRoot;

    /** @var AccessControlProvider&MockObject */
    private AccessControlProvider $access;

    private elFinder $finder;

    /** Builds the upload tree, a plugin with pass-through permissions, and three mounted volumes. */
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        $this->uploads   = realpath(sys_get_temp_dir()) . '/bfm-scan-' . bin2hex(random_bytes(6));
        $this->root      = $this->uploads . '/file-manager';
        $this->otherRoot = $this->uploads . '/other';
        $this->stockRoot = $this->uploads . '/stock';
        $this->makeFixture();
        WP_Mock::userFunction('wp_upload_dir', ['return' => ['basedir' => $this->uploads]]);

        $this->pluginInstance = new ReflectionProperty(Plugin::class, '_instance');
        $this->access         = $this->accessControl();
        $this->finder         = $this->mountFinder();
    }

    /** Restores permissions, removes the fixture without following links and resets the plugin. */
    protected function tearDown(): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->uploads, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $path = $item->getPathname();
            is_link($path) || !is_dir($path) ? unlink($path) : rmdir($path);
        }

        rmdir($this->uploads);
        $this->pluginInstance->setValue(null, null);
        WP_Mock::tearDown();
    }

    public function testNestedFoldersGetNamesRelativeToTheTargetsParent(): void
    {
        $entries = $this->scanNames(['docs']);

        $this->assertSame(
            ['docs/', 'docs/a.txt', 'docs/empty/', 'docs/sub/', 'docs/sub/b.txt', 'docs/sub/deep/', 'docs/sub/deep/c.txt'],
            array_keys($entries)
        );
        $this->assertSame($this->root . '/docs/sub/deep/c.txt', $entries['docs/sub/deep/c.txt']->path());
        $this->assertSame(3, $entries['docs/sub/deep/c.txt']->size());
        $this->assertSame(self::MTIME, $entries['docs/sub/deep/c.txt']->mtime());
        $this->assertTrue($entries['docs/sub/']->isFolder());
        $this->assertSame(0, $entries['docs/sub/']->size());
    }

    public function testFileTargetsAreNamedWithoutTheirFolder(): void
    {
        $this->assertSame(['a.txt', 'b.txt'], array_keys($this->scanNames(['docs/a.txt', 'docs/sub/b.txt'])));
    }

    public function testTargetsThatShareANameAreNumbered(): void
    {
        $entries = $this->scanNames(['docs/a.txt', 'mixed/a.txt']);

        $this->assertSame(['a (2).txt', 'a.txt'], array_keys($entries));
        $this->assertSame($this->root . '/mixed/a.txt', $entries['a (2).txt']->path());
    }

    public function testHiddenAndUnreadableItemsAreSkipped(): void
    {
        $this->assertSame(
            ['mixed/', 'mixed/a.txt', 'mixed/ok/', 'mixed/ok/keep.txt'],
            array_keys($this->scanNames(['mixed']))
        );
    }

    public function testFolderTheDiskRefusesIsSkippedWithItsContent(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root can read any folder.');
        }

        mkdir($this->root . '/docs/closed');
        touch($this->root . '/docs/closed/inside.txt');
        chmod($this->root . '/docs/closed', 0);

        try {
            $names = array_keys($this->scanNames(['docs']));
        } finally {
            chmod($this->root . '/docs/closed', 0700);
        }

        $this->assertNotContains('docs/closed/', $names);
        $this->assertNotContains('docs/closed/inside.txt', $names);
    }

    public function testPluginTempFoldersInsideTheRootAreSkipped(): void
    {
        $names = array_keys($this->scanNames(['']));

        $this->assertContains('Home/docs/a.txt', $names);
        $this->assertSame([], preg_grep('~/\.(tmp|tmb)/~', $names));
    }

    public function testSymlinksAreSkipped(): void
    {
        $names = array_keys($this->scanNames(['links']));

        $this->assertSame(['links/', 'links/real.txt'], $names);
    }

    public function testSymlinkTargetLeavingTheRootIsRefused(): void
    {
        $hash = $this->volume(self::MAIN_VOLUME)->getHash($this->root . '/links/to-folder');

        $this->assertScanFails(ZipSourceException::NOT_FOUND, [$hash]);
    }

    public function testSymlinkTargetInsideTheRootIsReadAsItsRealFile(): void
    {
        $hash    = $this->volume(self::MAIN_VOLUME)->getHash($this->root . '/links/to-file.txt');
        $entries = iterator_to_array($this->scanner()->scan([$hash]), false);

        $this->assertCount(1, $entries);
        $this->assertSame('real.txt', $entries[0]->name());
        $this->assertSame($this->root . '/links/real.txt', $entries[0]->path());
    }

    public function testNonPluginDriverVolumeIsNotSupported(): void
    {
        $this->assertScanFails(ZipSourceException::NOT_SUPPORTED, [$this->volume(self::STOCK_VOLUME)->root()]);
    }

    public function testTargetsInTwoVolumesAreRefused(): void
    {
        $this->assertScanFails(ZipSourceException::MIXED_VOLUMES, [$this->hash('docs'), $this->volume(self::OTHER_VOLUME)->root()]);
    }

    public function testEmptyUnknownOrHiddenTargetsAreNotFound(): void
    {
        $this->assertScanFails(ZipSourceException::NOT_FOUND, []);
        $this->assertScanFails(ZipSourceException::NOT_FOUND, ['x9_unknown']);
        $this->assertScanFails(ZipSourceException::NOT_FOUND, [['nested']]);
        $this->assertScanFails(ZipSourceException::NOT_FOUND, [$this->hash('mixed/.env')]);
        $this->assertScanFails(ZipSourceException::NOT_FOUND, [$this->hash('mixed/secret.txt')]);
    }

    public function testPermissionUsesTheConnectorsZipdlCheck(): void
    {
        $hashes = [$this->hash('docs')];
        $this->access->expects($this->once())
            ->method('checkPermission')
            ->with('zipdl', ['targets' => $hashes], $this->finder)
            ->willReturn(['preventexec' => true, 'results' => ['error' => 'No download here.']]);

        $this->assertScanFails(ZipSourceException::NO_PERMISSION, $hashes, 'No download here.');
    }

    public function testDownloadDisabledOnTheVolumeIsRefused(): void
    {
        $this->finder = $this->mountFinder(['disabled' => ['download']]);

        $this->assertScanFails(ZipSourceException::NO_PERMISSION, [$this->hash('docs')]);
    }

    public function testTotalsCountEveryEntryAndByteOfTheLastPass(): void
    {
        $source = $this->scanner()->scan([$this->hash('docs')]);

        iterator_to_array($source, false);
        iterator_to_array($source, false);

        $this->assertSame(7, $source->entryCount());
        $this->assertSame(1 + 2 + 3, $source->totalBytes());
        $this->assertSame($this->root, $source->rootPath());
    }

    public function testSizeLimitStopsTheWalk(): void
    {
        $source = $this->scanner()->scan([$this->hash('docs')], 5);

        try {
            iterator_to_array($source, false);
            $this->fail('The walk must stop above the size limit.');
        } catch (ZipSourceException $e) {
            $this->assertSame(ZipSourceException::TOO_LARGE, $e->reason());
            $this->assertSame(5, $e->limitBytes());
        }
    }

    public function testWalkLeavesNoStatCacheAndRestoresMimeDetection(): void
    {
        $volume     = $this->volume(self::MAIN_VOLUME);
        $mimeDetect = $this->volumeProperty($volume, 'mimeDetect');

        iterator_to_array($this->scanner()->scan([$this->hash('docs')]), false);

        $cached = array_keys($this->volumeProperty($volume, 'cache') + $this->volumeProperty($volume, 'dirsCache'));
        $this->assertSame([], preg_grep('~^' . preg_quote($this->root, '~') . '/docs/~', $cached));
        $this->assertSame($mimeDetect, $this->volumeProperty($volume, 'mimeDetect'));
    }

    /** Scans root-relative targets in the main volume and returns the entries by zip name, sorted (disk order varies). */
    private function scanNames(array $relativeTargets): array
    {
        $source  = $this->scanner()->scan(array_map([$this, 'hash'], $relativeTargets));
        $entries = [];
        foreach ($source as $entry) {
            $this->assertInstanceOf(ZipSourceEntry::class, $entry);
            $entries[$entry->name()] = $entry;
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }

    /** Asserts that scanning the hashes fails with the given reason (and message). */
    private function assertScanFails(string $reason, array $hashes, string $message = ''): void
    {
        try {
            $this->scanner()->scan($hashes);
            $this->fail('Expected the scan to fail with ' . $reason);
        } catch (ZipSourceException $e) {
            $this->assertSame($reason, $e->reason());
            $message === '' || $this->assertSame($message, $e->getMessage());
        }
    }

    /** Returns the scanner under test. */
    private function scanner(): ZipSourceScanner
    {
        return new ZipSourceScanner($this->finder, $this->access);
    }

    /** Returns the main volume hash of a root-relative path ('' is the root). */
    private function hash(string $relative): string
    {
        $volume = $this->volume(self::MAIN_VOLUME);

        return $relative === '' ? $volume->root() : $volume->getHash($this->root, $relative);
    }

    /** Returns a mounted volume by its mount order. */
    private function volume(int $index): elFinderVolumeDriver
    {
        return array_values((new ReflectionProperty(elFinder::class, 'volumes'))->getValue($this->finder))[$index];
    }

    /** Reads a protected property of a volume driver. */
    private function volumeProperty(elFinderVolumeDriver $volume, string $name)
    {
        return (new ReflectionProperty(elFinderVolumeDriver::class, $name))->getValue($volume);
    }

    /** Mounts the main and other volumes with the plugin driver and one with elFinder's stock driver. */
    private function mountFinder(array $mainOptions = []): elFinder
    {
        LocalFileSystemDriver::register();
        $control = [$this->access, 'control'];

        return new elFinder(['roots' => [
            array_merge([
                'driver'        => LocalFileSystemDriver::DRIVER,
                'path'          => $this->root,
                'alias'         => 'Home',
                'tmbPath'       => '',
                'accessControl' => $control,
                'attributes'    => [
                    ['pattern' => '~/secret\.txt$~', 'read' => false],
                    ['pattern' => '~/no-read$~', 'read' => false],
                    ['pattern' => '~/hidden-dir$~', 'hidden' => true],
                ],
            ], $mainOptions),
            ['driver' => LocalFileSystemDriver::DRIVER, 'path' => $this->otherRoot, 'tmbPath' => '', 'accessControl' => $control],
            ['driver' => 'LocalFileSystem', 'path' => $this->stockRoot, 'tmbPath' => '', 'accessControl' => $control],
        ]]);
    }

    /** AccessControlProvider with the real control(), hidden dot files, and a stubbed permission check. */
    private function accessControl(): AccessControlProvider
    {
        $permissions = $this->getMockBuilder(PermissionsProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['applyContextFilter'])
            ->getMock();
        $permissions->method('applyContextFilter')->willReturnArgument(1);

        $plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Plugin::class, '_container'))->setValue($plugin, ['permissions' => $permissions]);
        $this->pluginInstance->setValue(null, $plugin);

        $settings = $this->getMockBuilder(PreferenceProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getVisibilityOfHiddenFile', 'isHiddenFolderAllowed'])
            ->getMock();
        $settings->method('getVisibilityOfHiddenFile')->willReturn(false);
        $settings->method('isHiddenFolderAllowed')->willReturn(false);

        $access = $this->getMockBuilder(AccessControlProvider::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['checkPermission'])
            ->getMock();
        $access->settings = $settings;

        return $access;
    }

    /** Writes the test tree: nested docs, mixed visibility, links, plugin temp folders and two more roots. */
    private function makeFixture(): void
    {
        $files = [
            'docs/a.txt'             => '1',
            'docs/sub/b.txt'         => '22',
            'docs/sub/deep/c.txt'    => '333',
            'mixed/a.txt'            => 'a',
            'mixed/.env'             => 'dot file',
            'mixed/secret.txt'       => 'no read',
            'mixed/no-read/x.txt'    => 'inside unreadable folder',
            'mixed/hidden-dir/y.txt' => 'inside hidden folder',
            'mixed/.git/config'      => 'inside dot folder',
            'mixed/ok/keep.txt'      => 'keep',
            'links/real.txt'         => 'real',
            '.tmp/other-job.zip'     => 'temp',
            '.tmb/thumb.png'         => 'thumb',
        ];
        foreach ($files as $relative => $content) {
            $this->writeFile($this->root . '/' . $relative, $content);
        }

        mkdir($this->root . '/docs/empty');
        $this->writeFile($this->uploads . '/outside/secret.txt', 'outside the root');
        symlink($this->root . '/links/real.txt', $this->root . '/links/to-file.txt');
        symlink($this->uploads . '/outside', $this->root . '/links/to-folder');
        mkdir($this->otherRoot);
        mkdir($this->stockRoot);
    }

    /** Writes one file with a fixed mtime, creating its folders. */
    private function writeFile(string $path, string $content): void
    {
        is_dir(\dirname($path)) || mkdir(\dirname($path), 0700, true);
        file_put_contents($path, $content);
        touch($path, self::MTIME);
    }
}
