<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Providers\FileManager\Zip\ZipJobFolder;
use Generator;
use RuntimeException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

/**
 * Moves the staged files over the live ones, keeping each replaced file in old/, with a journal line written first.
 *
 * Moved files leave staging, so a resume walks only what is left. Undo reads the journal backwards. Folders the
 * restore creates are journaled too, so undo leaves the live tree as it was.
 */
final class FileApplier
{
    private const WARN_PROTECTED = 'Not restored (protected): ';

    private const WARN_LINK = 'Skipped (folder links outside the site): ';

    private const WARN_CLASH = 'Not restored (a folder and a file have the same name): ';

    private const WARN_MISSING = 'Not found during undo: ';

    private const WARN_NOT_EMPTY = 'Not removed during undo (the folder is not empty): ';

    /**
     * @var array<string, string> source ID => real root path
     */
    private array $roots;

    private string $stagingDir;

    private string $oldDir;

    private RestoreJournal $journal;

    private ProtectedPaths $protected;

    /**
     * @var string[]
     */
    private array $warnings = [];

    /**
     * Keeps the live roots (as real paths), the staging and old folders, the journal and the protected paths.
     *
     * @param array<string, string> $roots source ID => root path
     */
    public function __construct(array $roots, string $stagingDir, string $oldDir, RestoreJournal $journal, ProtectedPaths $protected)
    {
        foreach ($roots as $sourceId => $root) {
            $real = realpath($root);
            if ($real === false || !is_dir($real)) {
                throw new RuntimeException('A folder to restore into is missing.');
            }

            $this->roots[$sourceId] = $real;
        }

        $this->stagingDir = $stagingDir;
        $this->oldDir     = $oldDir;
        $this->journal    = $journal;
        $this->protected  = $protected;
    }

    /**
     * Moves staged files until the deadline (at least one; folders never end a step, as they leave staging only after their files); returns the cursor, with done = true when staging is empty.
     *
     * @param array{done?: bool, files?: int, bytes?: int} $cursor
     */
    public function apply(array $cursor, int $deadlineNs): array
    {
        $cursor += ['done' => false, 'files' => 0, 'bytes' => 0];
        foreach (array_keys($this->roots) as $sourceId) {
            foreach (self::walk($this->stagingDir . '/' . $sourceId, '') as [$relative, $isFolder]) {
                if ($isFolder) {
                    $this->applyFolder($sourceId, $relative);

                    continue;
                }

                $cursor = $this->applyFile($sourceId, $relative, $cursor);
                if (hrtime(true) >= $deadlineNs) {
                    return $cursor;
                }
            }
        }

        $cursor['done'] = true;

        return $cursor;
    }

    /**
     * Undoes journal entries from the end until the deadline (at least one); returns the cursor, with done = true at the start.
     *
     * @param array{done?: bool, offset?: int} $cursor
     */
    public function rollBack(array $cursor, int $deadlineNs): array
    {
        $cursor += ['done' => false, 'offset' => $this->journal->size()];
        while (($found = $this->journal->before($cursor['offset'])) !== null) {
            [$entry, $cursor['offset']] = $found;
            $this->undo($entry);
            if (hrtime(true) >= $deadlineNs) {
                return $cursor;
            }
        }

        $cursor['done'] = true;

        return $cursor;
    }

    /**
     * Deletes the replaced files after the admin keeps the restore.
     */
    public function discardOld(): void
    {
        if (is_dir($this->oldDir)) {
            ZipJobFolder::removeTree($this->oldDir);
        }
    }

    /**
     * Returns the warnings of this run, with site paths.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Makes sure the live folder exists for a staged folder, or drops the staged folder with a warning.
     */
    private function applyFolder(string $sourceId, string $relative): void
    {
        $live = $this->roots[$sourceId] . '/' . $relative;
        $skip = $this->folderProblem($sourceId, $relative, $live);
        if ($skip !== null) {
            $this->warn($skip, $sourceId, $relative);
            ZipJobFolder::removeTree($this->stagingDir . '/' . $sourceId . '/' . $relative);

            return;
        }

        if (!is_dir($live)) {
            $this->journalOnce(['s' => $sourceId, 'p' => base64_encode($relative), 'old' => false, 'dir' => true]);
            self::mustMakeFolder($live);
        }
    }

    /**
     * Returns the warning that stops a staged folder, or null when its live folder exists or can be made.
     */
    private function folderProblem(string $sourceId, string $relative, string $live): ?string
    {
        if ($this->protected->isProtected($sourceId, $relative)) {
            return self::WARN_PROTECTED;
        }

        if (is_dir($live)) {
            return $this->isInside($sourceId, (string) realpath($live)) ? null : self::WARN_LINK;
        }

        if (file_exists($live) || is_link($live)) {
            return self::WARN_CLASH;
        }

        return $this->isInside($sourceId, (string) realpath(\dirname($live))) ? null : self::WARN_LINK;
    }

    /**
     * Moves one staged file into place, keeping the live one in old/; returns the cursor with the progress added.
     */
    private function applyFile(string $sourceId, string $relative, array $cursor): array
    {
        $staged = $this->stagingDir . '/' . $sourceId . '/' . $relative;
        $live   = $this->roots[$sourceId] . '/' . $relative;
        $skip   = $this->fileProblem($sourceId, $relative, $live);
        if ($skip !== null) {
            $this->warn($skip, $sourceId, $relative);
            self::mustDelete($staged);

            return $cursor;
        }

        $hasLive = is_file($live) || is_link($live);
        $this->journalOnce(['s' => $sourceId, 'p' => base64_encode($relative), 'old' => $hasLive]);
        if ($hasLive) {
            $old = $this->oldDir . '/' . $sourceId . '/' . $relative;
            self::mustMakeFolder(\dirname($old));
            self::mustMove($live, $old);
        }

        $bytes = (int) filesize($staged);
        self::mustMove($staged, $live);
        ++$cursor['files'];
        $cursor['bytes'] += $bytes;

        return $cursor;
    }

    /**
     * Returns the warning that stops a staged file, or null when it can replace the live path.
     */
    private function fileProblem(string $sourceId, string $relative, string $live): ?string
    {
        if ($this->protected->isProtected($sourceId, $relative)) {
            return self::WARN_PROTECTED;
        }

        if (!$this->isInside($sourceId, (string) realpath(\dirname($live)))) {
            return self::WARN_LINK;
        }

        return is_dir($live) && !is_link($live) ? self::WARN_CLASH : null;
    }

    /**
     * Appends a journal entry unless the last entry is for the same path: a run killed after the line and before the move.
     */
    private function journalOnce(array $entry): void
    {
        $last = $this->journal->last();
        if ($last === null || $last['s'] !== $entry['s'] || $last['p'] !== $entry['p']) {
            $this->journal->append($entry);
        }
    }

    /**
     * Undoes one journal entry: removes a created folder, puts an old file back, or deletes a restored file.
     */
    private function undo(array $entry): void
    {
        $sourceId = (string) ($entry['s'] ?? '');
        $relative = RestorePath::check($sourceId, (string) base64_decode((string) ($entry['p'] ?? ''), true));
        if (!isset($this->roots[$sourceId])) {
            throw new RuntimeException('The restore journal is damaged.');
        }

        $live = $this->roots[$sourceId] . '/' . $relative;
        if (!$this->isInside($sourceId, (string) realpath(\dirname($live)))) {
            $this->warn(self::WARN_LINK, $sourceId, $relative);
        } elseif (!empty($entry['dir'])) {
            $this->undoFolder($sourceId, $relative, $live);
        } elseif (!empty($entry['old'])) {
            $old = $this->oldDir . '/' . $sourceId . '/' . $relative;
            is_file($old) || is_link($old) ? self::mustMove($old, $live) : $this->warn(self::WARN_MISSING, $sourceId, $relative);
        } else {
            is_file($live) || is_link($live) ? self::mustDelete($live) : $this->warn(self::WARN_MISSING, $sourceId, $relative);
        }
    }

    /**
     * Removes a folder the restore made, when it is still empty.
     */
    private function undoFolder(string $sourceId, string $relative, string $live): void
    {
        if (!is_dir($live) || is_link($live)) {
            return;
        }

        if (self::listing($live) !== []) {
            $this->warn(self::WARN_NOT_EMPTY, $sourceId, $relative);

            return;
        }

        self::mustRemoveFolder($live);
    }

    /**
     * Tells whether a real path is the source root or below it.
     */
    private function isInside(string $sourceId, string $realPath): bool
    {
        $root = $this->roots[$sourceId];

        return $realPath === $root || strncmp($realPath, $root . '/', \strlen($root) + 1) === 0;
    }

    /**
     * Records a warning with the item's site path.
     */
    private function warn(string $message, string $sourceId, string $relative): void
    {
        $this->warnings[] = $message . $sourceId . '/' . $relative;
    }

    /**
     * Yields [relative path, is folder] for the staged items below a folder, depth first in name order; emptied folders are removed after their children.
     */
    private static function walk(string $dir, string $relative): Generator
    {
        foreach (self::listing($dir) as $name) {
            $child = $relative === '' ? $name : $relative . '/' . $name;
            $path  = $dir . '/' . $name;
            if (!is_dir($path) || is_link($path)) {
                yield [$child, false];

                continue;
            }

            yield [$child, true];
            yield from self::walk($path, $child);
            if (is_dir($path) && self::listing($path) === []) {
                self::mustRemoveFolder($path);
            }
        }
    }

    /**
     * Returns the sorted names in a folder, or none when it is gone.
     *
     * @return string[]
     */
    private static function listing(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $names = array_values(array_diff((array) scandir($dir), ['.', '..']));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Makes a folder with its parents, or throws.
     */
    private static function mustMakeFolder(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('A folder could not be made for the restore.');
        }
    }

    /**
     * Moves a file (rename copies across disks), or throws.
     */
    private static function mustMove(string $from, string $to): void
    {
        if (!rename($from, $to)) {
            throw new RuntimeException('A file could not be moved for the restore.');
        }
    }

    /**
     * Removes an empty folder, or throws.
     */
    private static function mustRemoveFolder(string $dir): void
    {
        if (!rmdir($dir)) {
            throw new RuntimeException('A folder could not be removed for the restore.');
        }
    }

    /**
     * Deletes a file, or throws.
     */
    private static function mustDelete(string $path): void
    {
        if (!unlink($path)) {
            throw new RuntimeException('A file could not be deleted for the restore.');
        }
    }
}
