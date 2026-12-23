<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive;

use BitApps\FM\Http\Services\ActivityLog;

/**
 * An activity log that keeps its rows in the test.
 *
 * @internal
 */
trait CollectsActivity
{
    /**
     * @var array<int, array{0: string, 1: array}>
     */
    protected array $activity = [];

    /**
     * Returns a log that adds every row to $this->activity.
     */
    protected function activityLog(): ActivityLog
    {
        return new ActivityLog(function (string $command, array $details): void {
            $this->activity[] = [$command, $details];
        });
    }

    /**
     * Returns the logged row a drive event is expected to be.
     *
     * @return array{0: string, 1: array}
     */
    protected static function driveRow(string $command, string $service, string $drive, array $notes = []): array
    {
        return [$command, ['service' => $service, 'drive' => $drive, 'notes' => $notes]];
    }
}
