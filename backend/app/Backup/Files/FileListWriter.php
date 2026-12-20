<?php

namespace BitApps\FM\Backup\Files;

use BitApps\FM\Backup\Manifest;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\ZipSourceEntry;

\defined('ABSPATH') || exit();

/**
 * Writes the list of every file and folder a backup takes, over many short steps, so its total size is known before packing.
 *
 * One JSON line per item: the source ID plus ZipSourceEntry::toArray() (names and paths in base64, any byte allowed).
 * Sources are walked in order, each depth first with names sorted; links are never followed. The list stays
 * in the private job folder. A step that dies loses only its own lines: the next step cuts the list back.
 */
final class FileListWriter
{
    private const FOLDER_SUFFIX = '/';

    private string $listFile;

    /**
     * @var SourceRoot[]
     */
    private array $sources;

    private SkipRules $rules;

    private array $state;

    /**
     * @var array<string, string[]> sorted names of the folders on the walk stack, read once per step
     */
    private array $listings = [];

    /**
     * Keeps the list file, sources, rules and state.
     *
     * @param SourceRoot[] $sources
     */
    private function __construct(string $listFile, array $sources, SkipRules $rules, array $state)
    {
        $this->listFile = $listFile;
        $this->sources  = array_values($sources);
        $this->rules    = $rules;
        $this->state    = $state;
    }

    /**
     * Starts an empty list for the sources.
     *
     * @param SourceRoot[] $sources
     */
    public static function start(string $listFile, array $sources, SkipRules $rules): self
    {
        FileOps::close(FileOps::createPrivateFile($listFile, 'wb'));

        return new self($listFile, $sources, $rules, [
            'sourceIndex'  => 0,
            'opened'       => false,
            'stack'        => [],
            'listSize'     => 0,
            'files'        => 0,
            'bytes'        => 0,
            'warnings'     => [],
            'warningCount' => 0,
            'done'         => false,
        ]);
    }

    /**
     * Continues a list from state(), with the same sources and rules.
     *
     * @param SourceRoot[] $sources
     */
    public static function fromState(string $listFile, array $sources, SkipRules $rules, array $state): self
    {
        return new self($listFile, $sources, $rules, $state);
    }

    /**
     * Lists items until the deadline (at least one piece of work); returns true when every source is listed.
     */
    public function step(int $deadlineNs): bool
    {
        if ($this->state['done']) {
            return true;
        }

        $handle = FileOps::open($this->listFile, 'r+b');

        try {
            FileOps::truncate($handle, $this->state['listSize']);
            FileOps::seekEnd($handle);
            do {
                $this->state['done'] = !$this->advance($handle);
            } while (!$this->state['done'] && hrtime(true) < $deadlineNs);
            FileOps::flush($handle);
            $this->state['listSize'] = FileOps::tell($handle);
        } finally {
            FileOps::close($handle);
        }

        return $this->state['done'];
    }

    /**
     * Returns the state to keep between requests.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Returns the number of files, their bytes and the number of warnings.
     *
     * @return array{files: int, bytes: int, warningCount: int}
     */
    public function totals(): array
    {
        return ['files' => $this->state['files'], 'bytes' => $this->state['bytes'], 'warningCount' => $this->state['warningCount']];
    }

    /**
     * Returns the first warnings (at most Manifest::MAX_WARNINGS), with site-relative paths.
     *
     * @return string[]
     */
    public function warnings(): array
    {
        return $this->state['warnings'];
    }

    /**
     * Does one piece of work: open a source, close a folder, or visit one item; returns false when all sources are done.
     *
     * @param resource $handle
     */
    private function advance($handle): bool
    {
        if ($this->state['stack'] === []) {
            return $this->nextSource();
        }

        $top             = \count($this->state['stack']) - 1;
        $source          = $this->sources[$this->state['sourceIndex']];
        [$folder, $next] = $this->state['stack'][$top];
        $names           = $this->listingOf($source, $folder);
        if ($next >= \count($names)) {
            array_pop($this->state['stack']);
            unset($this->listings[$this->state['sourceIndex'] . '|' . $folder]);

            return true;
        }

        ++$this->state['stack'][$top][1];
        $this->visit($source, $folder === '' ? $names[$next] : $folder . '/' . $names[$next], $handle);

        return true;
    }

    /**
     * Opens the current source's root, or moves past a source whose walk has ended; returns false after the last one.
     */
    private function nextSource(): bool
    {
        if ($this->state['opened']) {
            ++$this->state['sourceIndex'];
            $this->state['opened'] = false;
        }

        if ($this->state['sourceIndex'] >= \count($this->sources)) {
            return false;
        }

        $this->state['opened'] = true;
        $this->state['stack']  = is_dir($this->sources[$this->state['sourceIndex']]->root()) ? [['', 0]] : [];

        return true;
    }

    /**
     * Lists one item: skipped, a warning, a file line, or a folder line plus a new folder to walk.
     *
     * @param resource $handle
     */
    private function visit(SourceRoot $source, string $relative, $handle): void
    {
        $path = $source->root() . '/' . $relative;
        $site = $source->sitePath($relative);
        if (!$source->owns($path) || $this->rules->skips($site)) {
            return;
        }

        clearstatcache(true, $path);
        if (is_link($path)) {
            $this->warn('Skipped link: ' . $site);
        } elseif (is_dir($path)) {
            $this->visitFolder($source, $relative, $path, $site, $handle);
        } elseif (!is_file($path)) {
            $this->warn('Skipped (not a regular file): ' . $site);
        } elseif (!is_readable($path)) {
            $this->warn('Skipped (cannot read): ' . $site);
        } else {
            $this->write($handle, $source, new ZipSourceEntry($relative, $path, (int) filesize($path), (int) filemtime($path), false), $site);
            ++$this->state['files'];
            $this->state['bytes'] += (int) filesize($path);
        }
    }

    /**
     * Lists a readable folder and queues it for walking; a source limited to one file never enters folders.
     *
     * @param resource $handle
     */
    private function visitFolder(SourceRoot $source, string $relative, string $path, string $site, $handle): void
    {
        if ($source->onlyName() !== null) {
            return;
        }

        if (!is_readable($path) || !is_executable($path)) {
            $this->warn('Skipped (cannot read): ' . $site);

            return;
        }

        $this->write($handle, $source, new ZipSourceEntry($relative, $path, 0, (int) filemtime($path), true), $site);
        $this->state['stack'][] = [$relative, 0];
    }

    /**
     * Appends one list line, with a warning when the zip name had to change to be safe.
     *
     * @param resource $handle
     */
    private function write($handle, SourceRoot $source, ZipSourceEntry $entry, string $site): void
    {
        $relative = substr($entry->path(), \strlen($source->root()) + 1) . ($entry->isFolder() ? self::FOLDER_SUFFIX : '');
        if ($entry->name() !== $relative) {
            $this->warn('Renamed in the backup (unsafe characters): ' . $site);
        }

        FileOps::write($handle, json_encode(['s' => $source->id()] + $entry->toArray(), JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * Returns the sorted names in a folder of the source (cached while the folder is on the walk stack); a source limited to one file sees only it.
     *
     * @return string[]
     */
    private function listingOf(SourceRoot $source, string $folder): array
    {
        $key = $this->state['sourceIndex'] . '|' . $folder;
        if (!isset($this->listings[$key])) {
            $names = array_values(array_diff(scandir($source->root() . ($folder === '' ? '' : '/' . $folder)) ?: [], ['.', '..']));
            if ($source->onlyName() !== null) {
                $names = array_values(array_intersect($names, [$source->onlyName()]));
            }

            sort($names, SORT_STRING);
            $this->listings[$key] = $names;
        }

        return $this->listings[$key];
    }

    /**
     * Records a warning; only the first Manifest::MAX_WARNINGS are kept, all are counted.
     */
    private function warn(string $message): void
    {
        ++$this->state['warningCount'];
        if (\count($this->state['warnings']) < Manifest::MAX_WARNINGS) {
            $this->state['warnings'][] = $message;
        }
    }
}
