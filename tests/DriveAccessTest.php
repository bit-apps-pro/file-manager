<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Drive\DriveRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Who may run which command on a drive: user rule, role rules, guests, managers and the backup folder.
 *
 * @internal
 *
 * @coversNothing
 */
class DriveAccessTest extends TestCase
{
    private const ALL = ['download', 'upload', 'rm', 'edit'];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testPermitsBrowseOnlyWhenSomethingIsGranted(): void
    {
        $this->assertTrue(DriveAccess::permits(['download'], 'ls'));
        $this->assertTrue(DriveAccess::permits(['download'], 'download'));
        $this->assertFalse(DriveAccess::permits(['download'], 'rm'));
        $this->assertFalse(DriveAccess::permits([], 'ls'));
    }

    public function testUserRuleBeatsRoleRules(): void
    {
        $drive = self::drive(['roles' => ['editor' => ['download', 'upload']], 'users' => ['5' => ['download']]]);

        $this->assertSame(['download'], self::access()->commandsFor($drive, 5, ['editor']));
    }

    public function testRolesAreUnited(): void
    {
        $drive = self::drive(['roles' => ['editor' => ['download'], 'author' => ['upload', 'download']]]);

        $this->assertSame(['download', 'upload'], self::access()->commandsFor($drive, 9, ['editor', 'author']));
    }

    public function testGuestOffByDefault(): void
    {
        $drive = self::drive(['guest' => ['enabled' => false, 'commands' => ['download']]]);

        $this->assertSame([], self::access()->commandsFor($drive, 0, []));
        $this->assertFalse(self::access()->canSee($drive, 0, []));
    }

    public function testGuestOnUsesGuestCommands(): void
    {
        $drive = self::drive(['guest' => ['enabled' => true, 'commands' => ['download']]]);

        $this->assertSame(['download'], self::access()->commandsFor($drive, 0, []));
    }

    public function testNotConnectedDriveGivesNothing(): void
    {
        $drive = self::drive(['users' => ['5' => ['download']]], 'disabled');

        $this->assertSame([], self::access()->commandsFor($drive, 5, []));
        $this->assertSame([], (new DriveAccess(self::ALL, true))->commandsFor($drive, 5, []));
    }

    public function testManagerGetsAllOnDashboardOnly(): void
    {
        $drive = self::drive([]);

        $this->assertSame(self::ALL, (new DriveAccess(self::ALL, true))->commandsFor($drive, 1, ['administrator']));
        $this->assertSame([], self::access()->commandsFor($drive, 1, ['administrator']));
    }

    public function testUnknownCommandsInStoredRulesAreIgnored(): void
    {
        $drive = self::drive(['users' => ['5' => ['download', 'netmount', 'chmod']]]);

        $this->assertSame(['download'], self::access()->commandsFor($drive, 5, []));
    }

    public function testNormalizeDropsUnknownCommandsRolesAndBadUsers(): void
    {
        $normalized = self::access()->normalize([
            'roles' => ['editor' => ['download', 'hack'], 'ghost' => ['download']],
            'users' => ['7' => ['upload'], 'x' => ['upload'], '0' => ['rm']],
            'guest' => ['enabled' => '1', 'commands' => ['download', 'netmount']],
        ], ['editor', 'author']);

        $this->assertSame([
            'roles' => ['editor' => ['download']],
            'users' => ['7' => ['upload']],
            'guest' => ['enabled' => true, 'commands' => ['download']],
        ], $normalized);
    }

    public function testNormalizeOfNothingIsTheClosedDefault(): void
    {
        $this->assertSame(['roles' => [], 'users' => [], 'guest' => ['enabled' => false, 'commands' => []]], self::access()->normalize([], []));
    }

    #[DataProvider('backupPaths')]
    public function testBackupPathDetection(string $path, bool $expected): void
    {
        $this->assertSame($expected, DriveAccess::isBackupPath($path));
    }

    public static function backupPaths(): array
    {
        return [
            'folder'          => ['bit-file-manager-backups', true],
            'inside'          => ['bit-file-manager-backups/x/y', true],
            'leading slash'   => ['/bit-file-manager-backups/x', true],
            'deeper'          => ['docs/bit-file-manager-backups', false],
            'similar name'    => ['bit-file-manager-backupsX', false],
        ];
    }

    public function testGatePathFormat(): void
    {
        $this->assertSame('bitfm-drive://7/docs/a.txt', DriveAccess::gatePath(7, '/docs/a.txt'));
    }

    private static function access(): DriveAccess
    {
        return new DriveAccess(self::ALL, false);
    }

    private static function drive(array $access, string $status = 'connected'): DriveRecord
    {
        return new DriveRecord(1, 'D', 's3', $status, [], 'ENC', $access, 1);
    }
}
