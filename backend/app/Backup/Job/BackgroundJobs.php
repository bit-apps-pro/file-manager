<?php

namespace BitApps\FM\Backup\Job;

\defined('ABSPATH') || exit();

/**
 * The jobs service of one kind, as the background runner uses it.
 */
interface BackgroundJobs
{
    /**
     * Returns the current job, or null when there is none.
     */
    public function status(): ?BackgroundJob;

    /**
     * Runs the current job for about this many seconds and returns it, or null when there is none.
     */
    public function runFor(float $seconds): ?BackgroundJob;
}
