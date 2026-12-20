<?php

namespace BitApps\FM\Backup\Job;

\defined('ABSPATH') || exit();

/**
 * A job record that the background runner can move forward: a backup or a restore.
 */
interface BackgroundJob
{
    public const BACKUP = 'backup';

    public const RESTORE = 'restore';

    public const KINDS = [self::BACKUP, self::RESTORE];

    /**
     * Returns the kind of job, one of KINDS.
     */
    public function kind(): string;

    /**
     * Returns the job ID.
     */
    public function id(): string;

    /**
     * Returns the run counter that makes each loopback token single-use.
     */
    public function tick(): int;

    /**
     * Tells whether the job still has work to do without the admin.
     */
    public function isRunning(): bool;
}
