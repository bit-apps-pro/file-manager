<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveRoots;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\Elfinder\RemoteVolumeDriver;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Providers\FileManager\FileRoot;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use BitApps\FM\Tests\Drive\InMemoryDriveRecords;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Drive/FakeHttpTransport.php';
require_once __DIR__ . '/Drive/InMemoryDriveRecords.php';

/**
 * Turning saved drives into file manager roots for one user.
 *
 * @internal
 *
 * @coversNothing
 */
class DriveRootsTest extends TestCase
{
    private const ALL = ['download', 'upload', 'rm', 'archive'];

    private const SETTINGS = ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'bucket1'];

    private SecretBox $box;

    private InMemoryDriveRecords $records;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->box     = new SecretBox('salt');
        $this->records = new InMemoryDriveRecords();
    }

    public function testOnlyVisibleConnectedDrivesBecomeRoots(): void
    {
        $visible = $this->addDrive('Visible', DriveStatus::CONNECTED, ['roles' => ['editor' => ['download']]]);
        $this->addDrive('No rule', DriveStatus::CONNECTED, ['roles' => ['author' => ['download']]]);
        $this->addDrive('Off', DriveStatus::DISABLED, ['roles' => ['editor' => ['download']]]);

        $roots = $this->roots()->forUser(5, ['editor']);

        $this->assertCount(1, $roots);
        $this->assertTrue($roots[0]->isRemote());
        $this->assertSame('Visible', $roots[0]->getOption('_alias'));
        $this->assertSame(RemoteVolumeDriver::DRIVER, $roots[0]->getOption('_driver'));
        $this->assertSame($visible->id(), $roots[0]->getOptions()['bitfmDriveId']);
        $this->assertSame($visible->id(), $roots[0]->getOption('_id'));
        $this->assertSame('s3', $roots[0]->getOption('_bitfmService'));
    }

    public function testUnreadableSecretsMarkNeedsReconnectAndSkip(): void
    {
        $drive = $this->addDrive('Old salt', DriveStatus::CONNECTED, ['roles' => ['editor' => ['download']]], new SecretBox('old-salt'));

        $this->assertSame([], $this->roots()->forUser(5, ['editor']));
        $this->assertSame(DriveStatus::NEEDS_RECONNECT, $this->records->find($drive->id())->status());
    }

    public function testBrokenSettingsMarkErrorAndSkip(): void
    {
        $drive = $this->records->save(new DriveRecord(null, 'Broken', 's3', DriveStatus::CONNECTED, ['bucket' => '!'], $this->box->seal(['accessKey' => 'A', 'secretKey' => 'S']), ['roles' => ['editor' => ['download']]], 1));

        $this->assertSame([], $this->roots()->forUser(5, ['editor']));
        $this->assertSame(DriveStatus::ERROR, $this->records->find($drive->id())->status());
    }

    public function testDisabledCommandsFollowTheRule(): void
    {
        $this->addDrive('D', DriveStatus::CONNECTED, ['roles' => ['editor' => ['download', 'archive']]]);

        $root = $this->roots()->forUser(5, ['editor'])[0];

        $this->assertSame(['download', 'archive'], $root->getOption('_bitfmCommands'));
        $this->assertEqualsCanonicalizing(array_merge(['upload', 'rm'], RemoteVolumeDriver::ALWAYS_DISABLED), $root->getOption('_disabled'));
    }

    public function testRemoteRootOptionsCarryTheDriveAndStayReadable(): void
    {
        $this->addDrive('D', DriveStatus::CONNECTED, ['roles' => ['editor' => ['download']]]);

        $root    = $this->roots()->forUser(5, ['editor'])[0];
        $options = $root->getOptions();

        $this->assertTrue($root->isReadable());
        $this->assertSame('/', $options['path']);
        $this->assertSame('', $options['URL']);
        $this->assertSame(['download'], $options['bitfmCommands']);
        $this->assertArrayHasKey('bitfmStorage', $options);
        $this->assertArrayNotHasKey('bitfmDriveId', (new FileRoot('/srv', ''))->getOptions());
    }

    private function addDrive(string $name, string $status, array $access, ?SecretBox $box = null): DriveRecord
    {
        $sealed = ($box ?? $this->box)->seal(['accessKey' => 'A', 'secretKey' => 'S']);

        return $this->records->save(new DriveRecord(null, $name, 's3', $status, self::SETTINGS, $sealed, $access, 1));
    }

    private function roots(): DriveRoots
    {
        $factory = new StorageFactory($this->box, static fn (bool $insecure) => new FakeHttpTransport());

        return new DriveRoots($this->records, $factory, new DriveAccess(self::ALL, false));
    }
}
