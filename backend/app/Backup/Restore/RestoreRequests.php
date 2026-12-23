<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\Job\BackupRefused;

\defined('ABSPATH') || exit();

/**
 * Restore requests from MCP: one pending request that only an admin can turn into a restore, on the Backups screen.
 *
 * A request never restores by itself. It expires after a day, and approving it runs every restore check again with the default choices.
 */
final class RestoreRequests
{
    public const OPTION = 'bitapps_fm_restore_request';

    public const EXPIRES_SECONDS = 86400;

    public const NONE_PENDING = 'There is no restore request to approve. It may have expired.';

    private const CHANGED = 'The restore request changed. Review it again.';

    private const FIELDS = ['driveId', 'backupId', 'createdAt', 'size', 'siteUrl', 'requestedBy', 'requestedAt'];

    private RestoreJobs $jobs;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param callable(): int $clock returns the current Unix time
     */
    public function __construct(RestoreJobs $jobs, callable $clock)
    {
        $this->jobs  = $jobs;
        $this->clock = $clock;
    }

    /**
     * Builds the requests of this site.
     */
    public static function forSite(): self
    {
        return new self(RestoreJobs::forSite(), 'time');
    }

    /**
     * Saves a request to restore this backup, in place of any older one; throws like a restore start when the backup cannot be restored here.
     */
    public function create(int $driveId, string $backupId, int $userId): array
    {
        $manifest = $this->jobs->assertRestorable($driveId, $backupId);
        $this->jobs->assertSavedPassphraseFits($manifest);
        $request  = array_combine(self::FIELDS, [
            $driveId,
            $manifest->id(),
            $manifest->createdAt(),
            $manifest->totalSize(),
            $manifest->siteUrl(),
            $userId,
            ($this->clock)(),
        ]);
        update_option(self::OPTION, $request, false);

        return $request;
    }

    /**
     * Returns the pending request, or null when there is none, it has expired, or it is damaged.
     */
    public function pending(): ?array
    {
        $request = get_option(self::OPTION, null);
        if (!self::isWellFormed($request)) {
            return null;
        }

        return ($this->clock)() - $request['requestedAt'] > self::EXPIRES_SECONDS ? null : $request;
    }

    /**
     * Starts the restore of the pending request the admin reviewed (same drive and backup) with the default choices and the saved passphrase, then removes the request; a refused start keeps it.
     */
    public function approve(int $driveId, string $backupId): RestoreJobRecord
    {
        $request = $this->pending();
        if ($request === null) {
            throw new BackupRefused(self::NONE_PENDING);
        }

        if ($request['driveId'] !== $driveId || $request['backupId'] !== $backupId) {
            throw new BackupRefused(self::CHANGED);
        }

        $this->jobs->assertSavedPassphraseFits($this->jobs->assertRestorable($driveId, $backupId));
        $record = $this->jobs->start($request['driveId'], $request['backupId'], [], '');
        delete_option(self::OPTION);

        return $record;
    }

    /**
     * Removes the pending request.
     */
    public function reject(): void
    {
        delete_option(self::OPTION);
    }

    /**
     * Tells whether a stored value has every request field, a valid backup ID and whole-number IDs and times.
     *
     * @param mixed $request
     */
    private static function isWellFormed($request): bool
    {
        return \is_array($request)
            && array_keys($request) === self::FIELDS
            && \is_int($request['driveId'])
            && \is_int($request['requestedAt'])
            && \is_string($request['backupId'])
            && BackupId::isValid($request['backupId']);
    }
}
