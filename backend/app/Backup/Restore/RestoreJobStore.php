<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\BackupId;
use BitApps\FM\Backup\Job\BackupJobStore;
use BitApps\FM\Providers\FileManager\Zip\SignedJsonFile;
use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;

\defined('ABSPATH') || exit();

/**
 * Keeps the site's one restore job record in a signed file in the jobs folder, as the database swap replaces wp_options.
 */
final class RestoreJobStore
{
    public const FILE = 'restore.json';

    private const KEY_CONTEXT = 'bit-file-manager/restore-job/v1';

    private const WORK_DIR = 'restores';

    private ZipJobFolder $folder;

    private string $key;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * Keeps the jobs folder, derives the signing key from the site secret, and keeps the clock.
     */
    public function __construct(ZipJobFolder $folder, string $secret, callable $clock)
    {
        $this->folder = $folder;
        $this->key    = hash_hmac('sha256', self::KEY_CONTEXT, $secret, true);
        $this->clock  = $clock;
    }

    /**
     * Returns the store of this site, in the backup jobs folder.
     */
    public static function forSite(): self
    {
        return new self(BackupJobStore::forSite()->folder(), wp_salt('auth'), 'time');
    }

    /**
     * Returns the job, or null when there is none or its file fails the signature check; a running job that has not changed for STALL_SECONDS comes back as stalled.
     */
    public function current(): ?RestoreJobRecord
    {
        $file = $this->file();
        if (!$file->exists()) {
            return null;
        }

        try {
            $record = RestoreJobRecord::fromArray($file->read());
        } catch (ZipWriterException $e) {
            return null;
        }

        if ($record !== null && $record->isRunning() && ($this->clock)() - $record->updatedAt() > BackupJobStore::STALL_SECONDS) {
            return $record->withStatus(RestoreJobRecord::STALLED);
        }

        return $record;
    }

    /**
     * Saves the job record.
     */
    public function save(RestoreJobRecord $record): void
    {
        $this->folder->prepare();
        $this->file()->write($record->toArray());
    }

    /**
     * Deletes the job record.
     */
    public function clear(): void
    {
        $path = $this->path();
        if (is_file($path) && !unlink($path)) {
            throw new ZipWriterException('The restore job record could not be deleted.');
        }
    }

    /**
     * Returns the jobs folder, which holds the record and the job locks.
     */
    public function folder(): ZipJobFolder
    {
        return $this->folder;
    }

    /**
     * Returns the folder that holds one work folder per restore, named by the restore ID.
     */
    public function workFolder(): ZipJobFolder
    {
        return new ZipJobFolder($this->folder->baseDir() . DIRECTORY_SEPARATOR . self::WORK_DIR, null, [BackupId::class, 'isValid']);
    }

    /**
     * Returns the signed record file.
     */
    private function file(): SignedJsonFile
    {
        return new SignedJsonFile($this->path(), $this->key);
    }

    /**
     * Returns the record file path.
     */
    private function path(): string
    {
        return $this->folder->baseDir() . DIRECTORY_SEPARATOR . self::FILE;
    }
}
