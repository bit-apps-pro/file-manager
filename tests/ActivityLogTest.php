<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Http\Services\ActivityLog;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Drive and backup events on their way to the Logs screen.
 *
 * @internal
 *
 * @coversNothing
 */
final class ActivityLogTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testRecordSavesTheEventWithItsDriveAndUser(): void
    {
        $rows = [];
        $log  = new ActivityLog(static function (...$row) use (&$rows): void {
            $rows[] = $row;
        });

        $log->record('backup.complete', 's3', 'Backups', ['Backup 1'], 7);

        $this->assertSame([['backup.complete', ['service' => 's3', 'drive' => 'Backups', 'notes' => ['Backup 1']], 7]], $rows);
    }

    public function testALogThatCannotBeWrittenStopsNothing(): void
    {
        $log = new ActivityLog(static fn () => throw new RuntimeException('no table'));

        $log->record('drive.add', 's3', 'Backups');

        $this->addToAssertionCount(1);
    }
}
