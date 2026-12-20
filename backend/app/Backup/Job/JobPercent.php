<?php

namespace BitApps\FM\Backup\Job;

\defined('ABSPATH') || exit();

/**
 * Turns job progress into a percent for the screen.
 */
final class JobPercent
{
    private const MAX_UNFINISHED = 99;

    /**
     * Returns the percent done: 100 only when finished, at most 99 before, 0 while the total is unknown.
     */
    public static function of(bool $finished, int $bytesDone, int $bytesTotal): int
    {
        if ($finished) {
            return 100;
        }

        if ($bytesTotal <= 0) {
            return 0;
        }

        return (int) min(self::MAX_UNFINISHED, floor(100 * $bytesDone / $bytesTotal));
    }
}
