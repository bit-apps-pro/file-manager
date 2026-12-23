<?php

namespace BitApps\FM\Drive;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\OAuth\OAuthTokens;
use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Http\Services\ActivityLog;

/**
 * Reads and changes a drive's saved sign-in tokens; every change re-reads the drive under its lock.
 */
final class DriveTokenStore
{
    private DriveRecords $records;

    private SecretBox $secrets;

    private DriveLock $lock;

    private ?ActivityLog $log;

    /**
     * Uses the drive records, the secret box, the per-drive lock and the activity log (null logs nothing).
     */
    public function __construct(DriveRecords $records, SecretBox $secrets, DriveLock $lock, ?ActivityLog $log = null)
    {
        $this->records = $records;
        $this->secrets = $secrets;
        $this->lock    = $lock;
        $this->log     = $log;
    }

    /**
     * Returns the store of this site's drives.
     */
    public static function forSite(): self
    {
        return new self(new WpDriveRecords(), SecretBox::forSite(), new DriveLock(), ActivityLog::forSite());
    }

    /**
     * Returns the saved tokens of a drive, or null when it was never signed in.
     */
    public function tokens(int $id): ?OAuthTokens
    {
        return OAuthTokens::fromSecrets($this->open($this->find($id)));
    }

    /**
     * Returns the drive with this id, or throws DriveNotFound.
     */
    public function find(int $id): DriveRecord
    {
        $drive = $this->records->find($id);
        if ($drive === null) {
            throw new DriveNotFound();
        }

        return $drive;
    }

    /**
     * Returns the drive's plain secrets.
     */
    public function open(DriveRecord $drive): array
    {
        return $this->secrets->open($drive->secrets());
    }

    /**
     * Runs $work while holding the drive's lock and returns its result.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withLock(int $id, callable $work)
    {
        return $this->lock->run($id, $work);
    }

    /**
     * Saves new tokens into the drive's secrets and keeps its other secrets.
     */
    public function saveTokens(int $id, OAuthTokens $tokens): void
    {
        $this->update($id, static function (DriveRecord $drive, array $secrets) use ($tokens): array {
            return [$drive, array_replace($secrets, $tokens->toSecrets())];
        });
    }

    /**
     * Drops the drive's tokens and marks it as needing a new sign-in, with the reason the screen shows.
     */
    public function markNeedsReconnect(int $id, string $reason): void
    {
        $marked = $this->update($id, static function (DriveRecord $drive, array $secrets) use ($reason): array {
            $drive = $drive->withStatus(DriveStatus::NEEDS_RECONNECT)->withSettings(['statusReason' => $reason] + $drive->settings());

            return [$drive, self::withoutTokens($secrets)];
        });
        $this->log?->record('drive.disconnect', $marked->service(), $marked->name(), [$reason]);
    }

    /**
     * Under the drive's lock, re-reads the drive, lets $change return the new record and plain secrets, and saves them.
     *
     * @param callable(DriveRecord, array): array{0: DriveRecord, 1: array} $change
     */
    public function update(int $id, callable $change): DriveRecord
    {
        return $this->withLock($id, function () use ($id, $change): DriveRecord {
            $drive             = $this->find($id);
            [$drive, $secrets] = $change($drive, $this->open($drive));

            return $this->records->save($drive->withSecrets($this->secrets->seal($secrets)));
        });
    }

    /**
     * Returns the secrets without the sign-in tokens.
     */
    private static function withoutTokens(array $secrets): array
    {
        return array_diff_key($secrets, array_flip(OAuthTokens::SECRET_KEYS));
    }
}
