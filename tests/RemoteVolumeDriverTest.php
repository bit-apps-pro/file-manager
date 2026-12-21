<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Elfinder\RemoteVolumeDriver;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use BitApps\FM\Providers\FileManager\Zip\ZipJobCleanupSchedule;
use BitApps\FM\Tests\Drive\Cloud\FakeCloudStorage;
use BitApps\FM\Tests\Drive\InMemoryStorage;
use elFinder;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_Mock;

require_once __DIR__ . '/Drive/InMemoryStorage.php';
require_once __DIR__ . '/Drive/Cloud/FakeCloudStorage.php';

/**
 * The generic elFinder driver on top of a Storage: listing, file commands, temp files and errors.
 *
 * @internal
 *
 * @coversNothing
 */
class RemoteVolumeDriverTest extends TestCase
{
    private string $tempDir;

    private InMemoryStorage $storage;

    private elFinder $finder;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        require_once __DIR__ . '/../backend/functions/global.php';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->tempDir             = sys_get_temp_dir() . '/bfm-drv-' . bin2hex(random_bytes(6));
        $this->storage             = new InMemoryStorage(['a.txt' => 'hello', 'docs/b.txt' => 'bee']);
        $this->finder              = $this->mount($this->storage);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tempDir . '/{,.}[!.]*', GLOB_BRACE) ?: []);
        @rmdir($this->tempDir);
    }

    public function testOpenListsRootItems(): void
    {
        $result = $this->finder->exec('open', ['target' => '', 'init' => 1]);
        $names  = [];
        foreach ($result['files'] as $file) {
            $names[$file['name']] = $file['mime'];
        }

        $this->assertSame('text/plain', $names['a.txt']);
        $this->assertSame('directory', $names['docs']);
        $this->assertSame('My drive', $result['cwd']['name']);
    }

    public function testListingIsReadOncePerFolder(): void
    {
        $this->finder->exec('open', ['target' => '', 'init' => 1]);

        $this->assertSame(1, $this->storage->callCount('list'));
        $this->assertSame(0, $this->storage->callCount('stat'));
    }

    public function testMkdirMkfilePutGetRenameRemove(): void
    {
        $root = $this->volume()->getHash('/');
        $dir  = $this->finder->exec('mkdir', ['target' => $root, 'name' => 'new']);
        $file = $this->finder->exec('mkfile', ['target' => $dir['added'][0]['hash'], 'name' => 'n.txt']);
        $hash = $file['added'][0]['hash'];
        $this->finder->exec('put', ['target' => $hash, 'content' => 'written']);

        $this->assertSame('written', $this->storage->items['new/n.txt']);
        $this->assertSame('written', $this->finder->exec('get', ['target' => $hash])['content']);

        $renamed = $this->finder->exec('rename', ['target' => $hash, 'name' => 'm.txt']);
        $this->assertSame('written', $this->storage->items['new/m.txt']);
        $this->assertArrayNotHasKey('new/n.txt', $this->storage->items);

        $this->finder->exec('rm', ['targets' => [$renamed['added'][0]['hash'], $dir['added'][0]['hash']]]);
        $this->assertArrayNotHasKey('new', $this->storage->items);
    }

    public function testDeleteGoesToTrash(): void
    {
        $this->finder->exec('rm', ['targets' => [$this->volume()->getHash('/a.txt'), $this->volume()->getHash('/docs')]]);

        $this->assertSame(3, $this->storage->callCount('trash'));
        $this->assertSame(0, $this->storage->callCount('delete') + $this->storage->callCount('deleteFolder'));
        $this->assertSame([], array_keys($this->storage->items));
    }

    public function testLockedItemCannotBeRead(): void
    {
        $this->storage->locked = ['a.txt'];

        $files = array_column($this->finder->exec('open', ['target' => '', 'init' => 1])['files'], null, 'name');

        $this->assertSame(0, $files['a.txt']['read']);
        $this->assertSame(0, $files['a.txt']['write']);
        $this->assertSame(1, $files['docs']['read']);
    }

    public function testUploadSavesThroughStorageAndLeavesNoTempFile(): void
    {
        $source = tmpfile();
        fwrite($source, 'uploaded');
        rewind($source);

        $stat = $this->volume()->upload($source, $this->volume()->getHash('/docs'), 'up.txt', '');

        $this->assertIsArray($stat, json_encode($this->volume()->error()));
        $this->assertSame('uploaded', $this->storage->items['docs/up.txt']);
        $this->assertSame([], $this->tempFiles());
    }

    public function testUploadFromAPlainFileSkipsTheTempCopy(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'bfm-up');
        file_put_contents($file, 'plain');
        $source = fopen($file, 'rb');

        try {
            $stat = $this->volume()->upload($source, $this->volume()->getHash('/docs'), 'plain.txt', '');

            $this->assertIsArray($stat, json_encode($this->volume()->error()));
            $this->assertSame($file, $this->storage->writtenFrom['docs/plain.txt']);
            $this->assertSame([], $this->tempFiles());
        } finally {
            fclose($source);
            unlink($file);
        }
    }

    public function testUploadFromAMemoryStreamUsesATempFile(): void
    {
        $source = fopen('php://memory', 'w+b');
        fwrite($source, 'memory');
        rewind($source);

        $stat = $this->volume()->upload($source, $this->volume()->getHash('/docs'), 'mem.txt', '');

        $this->assertIsArray($stat, json_encode($this->volume()->error()));
        $this->assertSame('memory', $this->storage->items['docs/mem.txt']);
        $this->assertStringStartsWith($this->tempDir, $this->storage->writtenFrom['docs/mem.txt']);
        $this->assertSame([], $this->tempFiles());
    }

    public function testDownloadUsesAndDeletesTempFile(): void
    {
        $volume = $this->volume();
        $hash   = $volume->getHash('/a.txt');
        $handle = $volume->open($hash);

        $this->assertSame('hello', stream_get_contents($handle));
        $this->assertCount(1, $this->tempFiles());

        $volume->close($handle, $hash);
        $this->assertSame([], $this->tempFiles());
    }

    public function testStorageErrorBecomesElfinderError(): void
    {
        $this->storage->listError = new StorageException('Access denied by the service.', 403);

        $result = $this->finder->exec('open', ['target' => '', 'init' => 1]);

        $this->assertStringContainsString('Access denied by the service.', json_encode($result['error'] ?? $result));
    }

    public function testStorageObjectNeverInClientOptions(): void
    {
        $result = $this->finder->exec('open', ['target' => '', 'init' => 1]);

        $this->assertStringNotContainsString('bitfm', json_encode($result));
    }

    public function testArchiveAndExtractAreAlwaysDisabled(): void
    {
        $finder = $this->mount($this->storage, ['disabled' => ['rm']]);
        $result = $finder->exec('open', ['target' => '', 'init' => 1]);

        foreach (['archive', 'extract', 'chmod', 'resize', 'netmount', 'rm'] as $command) {
            $this->assertContains($command, $result['options']['disabled']);
        }
    }

    public function testDriveMountsAndListsWhenTempFolderCannotBeMade(): void
    {
        $finder = $this->mount($this->storage, ['bitfmTemp' => new DriveTempFolder('/dev/null/drivetmp')]);

        $result = $finder->exec('open', ['target' => '', 'init' => 1]);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertContains('a.txt', array_column($result['files'], 'name'));
    }

    public function testUnusableTempFolderErrorHidesTheServerPath(): void
    {
        $dir = '/dev/null/drivetmp';
        set_error_handler(static fn (): bool => true);

        try {
            (new DriveTempFolder($dir))->newFile();
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $this->assertStringNotContainsString($dir, $e->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function testDriveFactsAreReadable(): void
    {
        $volume = $this->volume();

        $this->assertSame(7, $volume->driveId());
        $this->assertSame('s3', $volume->service());
        $this->assertSame(['download', 'upload'], $volume->grantedCommands());
    }

    public function testTempFolderIsPrivateAndSweepsOldFiles(): void
    {
        $folder = new DriveTempFolder($this->tempDir);
        $old    = $folder->newFile();
        $new    = $folder->newFile();
        touch($old, time() - 7200);

        $folder->sweep(3600, time());

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($new);
        $this->assertFileExists($this->tempDir . '/.htaccess');
        $this->assertStringContainsString('Require all denied', (string) file_get_contents($this->tempDir . '/.htaccess'));
        $this->assertSame('0700', substr(\sprintf('%o', fileperms($this->tempDir)), -4));
    }

    public function testSweepRunsOnTheDailyCleanupHook(): void
    {
        WP_Mock::setUp();
        WP_Mock::expectActionAdded(ZipJobCleanupSchedule::CRON_HOOK, [DriveTempFolder::class, 'sweepSite']);

        DriveTempFolder::registerSweep();

        WP_Mock::tearDown();
        $this->addToAssertionCount(1);
    }

    public function testReloadAsksTheCloudServiceAgain(): void
    {
        $cloud = new FakeCloudStorage();
        $cloud->list('');
        $cloud->add('root', 'late.txt', 'x');

        $this->assertNotContains('late.txt', $this->namesInRoot($this->mount($cloud)));

        $_GET['reload'] = '1';
        $names          = $this->namesInRoot($this->mount($cloud));
        unset($_GET['reload']);

        $this->assertContains('late.txt', $names);
    }

    public function testReloadOfAnotherDriveKeepsTheListings(): void
    {
        $cloud = new FakeCloudStorage();
        $cloud->list('');
        $cloud->calls = [];

        $_GET = ['reload' => '1', 'target' => 'r99_Lw'];
        $this->namesInRoot($this->mount($cloud, ['id' => '6']));
        $_GET = [];

        $this->assertSame([], $cloud->calls);
    }

    public function testReloadOfThisDriveReadsItAgain(): void
    {
        $cloud = new FakeCloudStorage();
        $cloud->list('');
        $cloud->calls = [];

        $_GET = ['reload' => '1', 'target' => 'r6_Lw'];
        $this->namesInRoot($this->mount($cloud, ['id' => '6']));
        $_GET = [];

        $this->assertSame(['list:root'], $cloud->calls);
    }

    /**
     * Returns the names elFinder shows in the root folder.
     *
     * @return string[]
     */
    private function namesInRoot(elFinder $finder): array
    {
        $root = $finder->exec('open', ['target' => '', 'init' => true, 'tree' => false]);

        return array_column($root['files'], 'name');
    }

    private function mount(Storage $storage, array $options = []): elFinder
    {
        RemoteVolumeDriver::register();

        return new elFinder(['roots' => [array_merge([
            'driver'         => RemoteVolumeDriver::DRIVER,
            'path'           => '/',
            'alias'          => 'My drive',
            'bitfmDriveId'   => 7,
            'bitfmService'   => 's3',
            'bitfmCommands'  => ['download', 'upload'],
            'bitfmStorage'   => $storage,
            'bitfmTemp'      => new DriveTempFolder($this->tempDir),
        ], $options)]]);
    }

    private function volume(): RemoteVolumeDriver
    {
        $volumes = (new ReflectionProperty(elFinder::class, 'volumes'))->getValue($this->finder);

        return current($volumes);
    }

    private function tempFiles(): array
    {
        return array_values(array_filter(is_dir($this->tempDir) ? (scandir($this->tempDir) ?: []) : [], static fn (string $n): bool => strpos($n, 'drv-') === 0));
    }
}
