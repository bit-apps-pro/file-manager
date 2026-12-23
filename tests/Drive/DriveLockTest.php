<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Drive\DriveLock;
use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Tests\Backup\BackupTempDir;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Backup/BackupTempDir.php';
require_once __DIR__ . '/../../backend/functions/global.php';

/**
 * One request at a time may change a drive's tokens.
 *
 * @internal
 *
 * @coversNothing
 */
final class DriveLockTest extends TestCase
{
    use BackupTempDir;

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->makeTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();
    }

    public function testRunsTheWorkAndReturnsItsResult(): void
    {
        $this->assertSame(42, (new DriveLock(new DriveTempFolder($this->dir)))->run(7, static fn (): int => 42));
    }

    public function testLockTimesOutWithBusyMessage(): void
    {
        $lock  = new DriveLock(new DriveTempFolder($this->dir), 0);
        $other = fopen($this->dir . '/drive-7.lock', 'c');
        flock($other, LOCK_EX);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The drive is busy. Try again in a moment.');

        try {
            $lock->run(7, static fn (): int => 1);
        } finally {
            fclose($other);
        }
    }

    public function testTheSameRequestCanTakeTheLockAgain(): void
    {
        $lock = new DriveLock(new DriveTempFolder($this->dir), 0);
        $next = new DriveLock(new DriveTempFolder($this->dir), 0);

        $this->assertSame(3, $lock->run(7, static fn () => $next->run(7, static fn (): int => 3)));
    }

    public function testTheLockIsFreeAfterTheWork(): void
    {
        (new DriveLock(new DriveTempFolder($this->dir), 0))->run(7, static fn (): int => 1);
        $other = fopen($this->dir . '/drive-7.lock', 'c');

        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));
        fclose($other);
    }

    public function testOtherDrivesAreNotBlocked(): void
    {
        $lock = new DriveLock(new DriveTempFolder($this->dir), 0);

        $this->assertSame(2, $lock->run(7, static fn () => $lock->run(8, static fn (): int => 2)));
    }
}
