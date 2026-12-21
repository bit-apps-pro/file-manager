<?php

namespace BitApps\FM\Backup;

use BitApps\FM\Drive\Elfinder\DriveTempFolder;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Storage\Storage;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() lets other code change the path and hides a failure before WordPress 6.7.

/**
 * The backups of one site on one drive: list, delete, and download links or relays of their files.
 *
 * Every drive path is built by BackupPaths from a checked ID and an allowed file name; a file is downloadable only
 * when it is the manifest or a part the backup's own manifest (or, without one, its folder) names.
 */
final class BackupCatalog
{
    public const RELAY_CHUNK = 8 * 1024 * 1024;

    private const LINK_SECONDS = 300;

    private const MAX_MANIFEST_BYTES = 4 * 1048576;

    private Storage $storage;

    private string $siteFolder;

    private DriveTempFolder $temp;

    private int $relayChunk;

    /**
     * Keeps the drive, the site's folder name on it, the temp folder and the relay chunk size.
     */
    public function __construct(Storage $storage, string $siteFolder, DriveTempFolder $temp, int $relayChunk = self::RELAY_CHUNK)
    {
        $this->storage    = $storage;
        $this->siteFolder = $siteFolder;
        $this->temp       = $temp;
        $this->relayChunk = $relayChunk;
    }

    /**
     * Returns the site's backups, newest first; none while the drive has no backup folder yet, and folders whose name is not a backup ID are ignored.
     *
     * @return BackupSummary[]
     */
    public function list(): array
    {
        $siteRoot = BackupPaths::siteRoot($this->siteFolder);
        if ($this->storage->stat($siteRoot) === null) {
            return [];
        }

        $summaries = [];
        foreach ($this->storage->list($siteRoot) as $item) {
            if ($item->isFolder() && BackupId::isValid($item->name())) {
                $summaries[] = $this->summary($item->name());
            }
        }

        usort($summaries, static fn (BackupSummary $a, BackupSummary $b): int => strcmp($b->id(), $a->id()));

        return $summaries;
    }

    /**
     * Returns a backup's manifest, or null when the backup is incomplete or its manifest cannot be read; the ID is checked first.
     */
    public function manifest(string $backupId): ?Manifest
    {
        BackupId::assertValid($backupId);
        $size = null;
        foreach ($this->storage->list(BackupPaths::remotePath($this->siteFolder, $backupId)) as $item) {
            if (!$item->isFolder() && $item->name() === BackupPaths::MANIFEST) {
                $size = $item->size();
            }
        }

        return $this->readManifest($backupId, $size);
    }

    /**
     * Deletes one backup folder; the ID is checked before the drive is touched.
     */
    public function delete(string $backupId): void
    {
        $this->storage->deleteFolder(BackupPaths::remotePath($this->siteFolder, $backupId));
    }

    /**
     * Returns a short-lived direct download link for an allowed file, or null when the drive gives none.
     */
    public function link(string $backupId, string $file): ?string
    {
        return $this->storage->temporaryLink($this->filePath($backupId, $file), self::LINK_SECONDS);
    }

    /**
     * Streams an allowed file through the site in chunks; disk need is one chunk, and the temp file is always deleted.
     *
     * @param callable(string): void   $output gets each chunk in order
     * @param null|callable(int): void $onSize gets the file size before the first chunk (for headers)
     */
    public function relay(string $backupId, string $file, callable $output, ?callable $onSize = null): void
    {
        $path = $this->filePath($backupId, $file);
        $item = $this->storage->stat($path);
        if ($item === null || $item->isFolder()) {
            throw new StorageException('The backup file is no longer on the drive.', 404);
        }

        if ($onSize !== null) {
            $onSize($item->size());
        }

        for ($offset = 0; $offset < $item->size(); $offset += $this->relayChunk) {
            $output($this->readChunk($path, $offset, min($this->relayChunk, $item->size() - $offset)));
        }
    }

    /**
     * Downloads one chunk through a fresh owner-only temp file and returns its bytes.
     */
    private function readChunk(string $path, int $offset, int $length): string
    {
        $temp = $this->temp->newFile();

        try {
            $this->storage->downloadRange($path, $offset, $length, $temp);
            $bytes = (string) file_get_contents($temp);
        } finally {
            unlink($temp);
        }

        if (\strlen($bytes) !== $length) {
            throw new StorageException('The backup file changed on the drive during the download.');
        }

        return $bytes;
    }

    /**
     * Returns the drive path of a file the backup allows to download, or throws InvalidArgumentException before any drive call for a bad ID.
     */
    private function filePath(string $backupId, string $file): string
    {
        BackupId::assertValid($backupId);
        if ($file !== BackupPaths::MANIFEST && !$this->summary($backupId)->hasFile($file)) {
            throw new InvalidArgumentException('This file is not part of the backup.');
        }

        return BackupPaths::remotePath($this->siteFolder, $backupId, $file);
    }

    /**
     * Builds the summary of one backup from its folder and its manifest.
     */
    private function summary(string $backupId): BackupSummary
    {
        $listed = [];
        foreach ($this->storage->list(BackupPaths::remotePath($this->siteFolder, $backupId)) as $item) {
            if (!$item->isFolder()) {
                $listed[$item->name()] = $item->size();
            }
        }

        $manifest = $this->readManifest($backupId, $listed[BackupPaths::MANIFEST] ?? null);

        return $manifest === null ? BackupSummary::incomplete($backupId, $listed) : BackupSummary::complete($manifest, $listed[BackupPaths::MANIFEST]);
    }

    /**
     * Reads a backup's manifest; returns null when it is missing, too big, damaged, or belongs to another backup.
     */
    private function readManifest(string $backupId, ?int $size): ?Manifest
    {
        if ($size === null || $size > self::MAX_MANIFEST_BYTES) {
            return null;
        }

        $temp = $this->temp->newFile();

        try {
            $this->storage->download(BackupPaths::remotePath($this->siteFolder, $backupId, BackupPaths::MANIFEST), $temp);
            $manifest = Manifest::fromJson((string) file_get_contents($temp));
        } catch (InvalidArgumentException $e) {
            return null;
        } finally {
            unlink($temp);
        }

        return $manifest->id() === $backupId ? $manifest : null;
    }
}
