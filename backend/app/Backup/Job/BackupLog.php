<?php

namespace BitApps\FM\Backup\Job;

use BitApps\FM\Drive\DriveRecords;
use BitApps\FM\Drive\WpDriveRecords;
use BitApps\FM\Http\Services\ActivityLog;
use Throwable;

\defined('ABSPATH') || exit();

/**
 * Writes what happens to backups to the Logs screen; it never throws, so a log never changes how a backup ends.
 */
final class BackupLog
{
    private const START = 'backup.start';

    private const COMPLETE = 'backup.complete';

    private const DELETE = 'backup.delete';

    private const ENDS = [
        BackupJobRecord::FAILED    => 'backup.failed',
        BackupJobRecord::CANCELLED => 'backup.cancelled',
    ];

    private const SHOWN_WARNINGS = 10;

    private const ID_NOTE = 'Backup ID: %s';

    private const MORE_NOTE = 'and %d more';

    private const COUNT_NOTE = 'Warnings: %d';

    private ActivityLog $log;

    private DriveRecords $drives;

    /**
     * Keeps the activity log and the drives that name the rows.
     */
    public function __construct(ActivityLog $log, DriveRecords $drives)
    {
        $this->log    = $log;
        $this->drives = $drives;
    }

    /**
     * Returns the backup log of this site.
     */
    public static function forSite(): self
    {
        return new self(ActivityLog::forSite(), new WpDriveRecords());
    }

    /**
     * Logs a new backup for the user who started it.
     */
    public function started(BackupJobRecord $job): void
    {
        $this->record(self::START, $job->driveId(), $job->id(), [], $job->startedBy());
    }

    /**
     * Logs a complete backup with its pause note and its first warnings.
     *
     * @param string[]    $warnings     the warnings kept, at most all of them
     * @param int         $warningCount how many warnings the backup had
     * @param null|string $pauseNote    what happened to the site pause; null when none was asked for
     */
    public function completed(BackupJobRecord $job, array $warnings, int $warningCount, ?string $pauseNote): void
    {
        $others = array_values(array_diff($warnings, [$pauseNote]));
        $total  = $warningCount - (\count($warnings) - \count($others));
        $shown  = \array_slice($others, 0, self::SHOWN_WARNINGS);
        $notes  = array_merge($pauseNote === null ? [] : [$pauseNote], $shown);
        if ($total > \count($shown)) {
            $notes[] = \sprintf($shown === [] ? self::COUNT_NOTE : self::MORE_NOTE, $total - \count($shown));
        }

        $this->record(self::COMPLETE, $job->driveId(), $job->id(), $notes, $job->startedBy());
    }

    /**
     * Logs a failed backup for the user who started it, or a cancelled one for the current user.
     */
    public function stopped(BackupJobRecord $job): void
    {
        $this->record(
            self::ENDS[$job->status()],
            $job->driveId(),
            $job->id(),
            $job->message() === '' ? [] : [$job->message()],
            $job->status()  === BackupJobRecord::CANCELLED ? null : $job->startedBy()
        );
    }

    /**
     * Logs a deleted backup for the current user.
     */
    public function deleted(int $driveId, string $backupId): void
    {
        $this->record(self::DELETE, $driveId, $backupId);
    }

    /**
     * Saves one row about a backup on a drive; the backup ID is always the first note.
     *
     * @param string[] $notes
     */
    private function record(string $command, int $driveId, string $backupId, array $notes = [], ?int $userId = null): void
    {
        [$service, $name] = $this->driveLabel($driveId);
        $this->log->record($command, $service, $name, array_merge([\sprintf(self::ID_NOTE, $backupId)], $notes), $userId);
    }

    /**
     * Returns the drive's service and name, or no service and "#<id>" for a drive that cannot be read.
     *
     * @return string[]
     */
    private function driveLabel(int $driveId): array
    {
        try {
            $drive = $this->drives->find($driveId);
        } catch (Throwable $e) {
            $drive = null;
        }

        return $drive === null ? ['', '#' . $driveId] : [$drive->service(), $drive->name()];
    }
}
