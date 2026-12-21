<?php

namespace BitApps\FM\Backup\Database;

use BitApps\FM\Backup\Manifest;
use BitApps\FM\Providers\FileManager\Zip\FileOps;
use RuntimeException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() lets other code change the path and hides a failure before WordPress 6.7.

/**
 * Exports the site's tables and views to numbered SQL files, over many short steps, in batches the size of one backup part.
 *
 * Files are <dir>/database/NNNNNN.sql, numbered over the whole export so a restore reads them in name order; every
 * file starts with the session settings, so it imports alone. Every statement ends with ";\n". Tables come
 * first, then views. Rows are read in pages: by an integer primary key when there is one, else by offset.
 * A killed step loses only its own statements: the next step cuts the current file back to the saved size.
 */
final class SqlExporter
{
    public const FILE_LIMIT = 64 * 1024 * 1024;

    public const ROWS_PER_QUERY = 500;

    /**
     * Raw row bytes one page may read; the page is held several times over (result, hex, statements).
     */
    public const READ_MAX_BYTES = 4 * 1024 * 1024;

    public const INSERT_MAX_BYTES = 1048576;

    public const PAUSED = 'paused';

    public const BATCH_READY = 'batch';

    public const FINISHED = 'done';

    public const FOLDER = 'database';

    public const UNCHECKED_OBJECTS = 'Triggers, procedures and events could not be checked; they are never backed up.';

    private const TABLE = 'table';

    private const VIEW = 'view';

    private const CREATE = 'create';

    private const ROWS = 'rows';

    private DatabaseReader $db;

    private array $state;

    /**
     * Keeps the reader and the state.
     */
    private function __construct(DatabaseReader $db, array $state)
    {
        $this->db    = $db;
        $this->state = $state;
    }

    /**
     * Starts an export of every table and view; triggers, procedures, functions and events become warnings.
     */
    public static function start(DatabaseReader $db, int $fileLimit = self::FILE_LIMIT): self
    {
        $exporter = new self($db, [
            'objects'      => self::tablesFirst($db->objects()),
            'index'        => 0,
            'phase'        => self::CREATE,
            'columns'      => [],
            'key'          => null,
            'order'        => [],
            'after'        => null,
            'offset'       => 0,
            'rows'         => 0,
            'tables'       => [],
            'fileLimit'    => $fileLimit,
            'fileNo'       => 0,
            'fileBytes'    => 0,
            'fileOpen'     => false,
            'batchBytes'   => 0,
            'batchClosed'  => true,
            'warnings'     => [],
            'warningCount' => 0,
        ]);
        $exporter->warnAboutUnsupportedObjects();

        return $exporter;
    }

    /**
     * Continues an export from state().
     */
    public static function fromState(DatabaseReader $db, array $state): self
    {
        return new self($db, $state);
    }

    /**
     * Writes statements into <dir>/database until the deadline (PAUSED), until the batch reaches $maxBytes (BATCH_READY), or to the end (FINISHED).
     *
     * After BATCH_READY or FINISHED the caller packs and removes the batch files; the next call starts a new batch.
     */
    public function exportBatch(string $dir, int $maxBytes, int $deadlineNs): string
    {
        if ($this->isFinished()) {
            return self::FINISHED;
        }

        if ($this->state['batchClosed']) {
            $this->state['batchClosed'] = false;
            $this->state['batchBytes']  = 0;
            $this->state['fileOpen']    = false;
        }

        FileOps::makePrivateDir($dir . '/' . self::FOLDER);
        $this->dropFilesOfLostSteps($dir);

        return $this->db->inExportZone(fn (): string => $this->exportUntil($dir, $maxBytes, $deadlineNs));
    }

    /**
     * Returns the state to keep between requests.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Returns the exported tables and views with their row counts.
     *
     * @return TableStats[]
     */
    public function tables(): array
    {
        return array_map([TableStats::class, 'fromArray'], $this->state['tables']);
    }

    /**
     * Returns the first warnings (at most 200).
     *
     * @return string[]
     */
    public function warnings(): array
    {
        return $this->state['warnings'];
    }

    /**
     * Returns the number of warnings.
     */
    public function warningCount(): int
    {
        return $this->state['warningCount'];
    }

    /**
     * Deletes the batch files numbered above the saved file: a step that died after opening them wrote rows the saved state does not count.
     */
    private function dropFilesOfLostSteps(string $dir): void
    {
        foreach (glob($dir . '/' . self::FOLDER . '/*.sql') ?: [] as $file) {
            if ((int) basename($file, '.sql') > $this->state['fileNo']) {
                unlink($file);
            }
        }
    }

    /**
     * Warns about the triggers, procedures and events a backup does not take; one warning when the database does not let us list them.
     */
    private function warnAboutUnsupportedObjects(): void
    {
        try {
            $objects = $this->db->unsupportedObjects();
        } catch (RuntimeException $e) {
            $this->warn(self::UNCHECKED_OBJECTS);

            return;
        }

        foreach ($objects as [$type, $name]) {
            $this->warn('Not backed up (' . $type . '): ' . $name);
        }
    }

    /**
     * Exports objects until the batch is full, the export is finished, or the deadline passes.
     */
    private function exportUntil(string $dir, int $maxBytes, int $deadlineNs): string
    {
        do {
            $this->exportNext($dir);
            if ($this->isFinished() || $this->state['batchBytes'] >= $maxBytes) {
                $this->state['batchClosed'] = true;

                return $this->isFinished() ? self::FINISHED : self::BATCH_READY;
            }
        } while (hrtime(true) < $deadlineNs);

        return self::PAUSED;
    }

    /**
     * Writes the next piece: one object's CREATE statements, or one page of rows.
     */
    private function exportNext(string $dir): void
    {
        $object = $this->state['objects'][$this->state['index']];
        if ($this->state['phase'] === self::CREATE) {
            $this->exportCreate($dir, $object['name'], $object['type']);

            return;
        }

        $this->exportRows($dir, $object['name']);
    }

    /**
     * Writes DROP and CREATE for a table or view; a table then moves on to its rows.
     */
    private function exportCreate(string $dir, string $name, string $type): void
    {
        $create = $this->db->createStatement($name, $type);
        if ($create === null) {
            $this->objectGone($name);

            return;
        }

        $drop = $type === self::VIEW ? 'DROP VIEW IF EXISTS ' : 'DROP TABLE IF EXISTS ';
        $this->writeStatements($dir, [$drop . self::name($name), $create]);
        if ($type === self::VIEW) {
            $this->finishObject($name, self::VIEW);

            return;
        }

        $columns                = array_values(array_filter($this->db->columns($name), static fn (array $column): bool => !$column['generated']));
        $this->state['phase']   = self::ROWS;
        $this->state['columns'] = $columns;
        $this->state['key']     = $this->db->integerKey($name);
        $this->state['order']   = $this->state['key'] === null ? $this->db->orderColumns($name) : [];
        $this->state['after']   = null;
        $this->state['offset']  = 0;
        $this->state['rows']    = 0;
    }

    /**
     * Writes one page of rows (at most READ_MAX_BYTES, or one bigger row) as INSERT statements; a short page ends the table.
     */
    private function exportRows(string $dir, string $table): void
    {
        $names = array_column($this->state['columns'], 'name');
        $key   = $this->state['key'];
        $sizes = $this->pageSizes($table, $names);
        $limit = $sizes === null ? 0 : self::pageLimit($sizes);
        $rows  = $sizes === null ? null : $this->readPage($table, $names, $limit);
        if ($rows === null) {
            $this->objectGone($table);

            return;
        }

        if ($rows !== []) {
            $this->writeStatements($dir, $this->inserts($table, $rows));
            $this->state['rows']   += \count($rows);
            $this->state['offset'] += \count($rows);
            $this->state['after'] = $key === null ? null : (string) end($rows)[$key];
        }

        if (\count($rows) < $limit) {
            $this->finishObject($table, self::TABLE);
        }
    }

    /**
     * Returns the byte size of each row of the next full page, or null when the table is gone.
     *
     * @param string[] $names
     */
    private function pageSizes(string $table, array $names): ?array
    {
        $key = $this->state['key'];

        return $key === null
            ? $this->db->rowSizesAtOffset($table, $names, $this->state['order'], $this->state['offset'], self::ROWS_PER_QUERY)
            : $this->db->rowSizesAfterKey($table, $names, $key, $this->state['after'], self::ROWS_PER_QUERY);
    }

    /**
     * Returns the next $limit rows from the saved position, or null when the table is gone.
     *
     * @param string[] $names
     */
    private function readPage(string $table, array $names, int $limit): ?array
    {
        $key = $this->state['key'];

        return $key === null
            ? $this->db->rowsAtOffset($table, $names, $this->state['order'], $this->state['offset'], $limit)
            : $this->db->rowsAfterKey($table, $names, $key, $this->state['after'], $limit);
    }

    /**
     * Returns how many of the next rows to read: those that fit in READ_MAX_BYTES (at least one), or a full page when all fit.
     *
     * @param int[] $sizes
     */
    private static function pageLimit(array $sizes): int
    {
        $total = 0;
        foreach ($sizes as $count => $size) {
            $total += $size;
            if ($total > self::READ_MAX_BYTES) {
                return max(1, $count);
            }
        }

        return self::ROWS_PER_QUERY;
    }

    /**
     * Builds INSERT statements for the rows, each at most INSERT_MAX_BYTES (one row may pass it alone).
     *
     * @return string[]
     */
    private function inserts(string $table, array $rows): array
    {
        $head       = 'INSERT INTO ' . self::name($table) . ' (' . implode(', ', array_map([self::class, 'name'], array_column($this->state['columns'], 'name'))) . ') VALUES ';
        $statements = [];
        $values     = [];
        $size       = \strlen($head);
        foreach ($rows as $row) {
            $tuple = $this->tuple($row);
            if ($values !== [] && $size + \strlen($tuple) + 1 > self::INSERT_MAX_BYTES) {
                $statements[] = $head . implode(',', $values);
                $values       = [];
                $size         = \strlen($head);
            }

            $values[] = $tuple;
            $size += \strlen($tuple) + 1;
        }

        $statements[] = $head . implode(',', $values);

        return $statements;
    }

    /**
     * Returns one row as "(v1, v2, …)": NULL, hex for binary columns, quoted text for the rest.
     */
    private function tuple(array $row): string
    {
        $values = [];
        foreach ($this->state['columns'] as $column) {
            $value = $row[$column['name']] ?? null;
            if ($value === null) {
                $values[] = 'NULL';
            } elseif ($column['binary']) {
                $values[] = $value === '' ? "''" : '0x' . bin2hex((string) $value);
            } else {
                $values[] = $this->db->quote((string) $value);
            }
        }

        return '(' . implode(', ', $values) . ')';
    }

    /**
     * Appends statements to the current file, opening a new file first when none is open or the current one is full.
     *
     * @param string[] $statements
     */
    private function writeStatements(string $dir, array $statements): void
    {
        if (!$this->state['fileOpen'] || $this->state['fileBytes'] >= $this->state['fileLimit']) {
            ++$this->state['fileNo'];
            $this->state['fileBytes'] = 0;
            $this->state['fileOpen']  = true;
            $this->append($dir, $this->header(), true);
        }

        $this->append($dir, implode('', array_map(static fn (string $statement): string => $statement . ";\n", $statements)), false);
    }

    /**
     * Appends text to the current file after cutting it back to the saved size, and counts the bytes.
     */
    private function append(string $dir, string $text, bool $newFile): void
    {
        $path   = \sprintf('%s/%s/%06d.sql', $dir, self::FOLDER, $this->state['fileNo']);
        $handle = $newFile ? FileOps::createPrivateFile($path, 'wb') : FileOps::open($path, 'r+b');

        try {
            FileOps::truncate($handle, $this->state['fileBytes']);
            FileOps::seekEnd($handle);
            FileOps::write($handle, $text);
        } finally {
            FileOps::close($handle);
        }

        $this->state['fileBytes']  += \strlen($text);
        $this->state['batchBytes'] += \strlen($text);
    }

    /**
     * Returns the session settings every file starts with.
     */
    private function header(): string
    {
        return 'SET NAMES ' . preg_replace('/[^A-Za-z0-9_]/', '', $this->db->charset()) . ";\nSET foreign_key_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '" . DatabaseReader::TIME_ZONE . "';\n";
    }

    /**
     * Records the object's row count and moves to the next object.
     */
    private function finishObject(string $name, string $type): void
    {
        $this->state['tables'][] = (new TableStats($name, $type, $type === self::TABLE ? $this->state['rows'] : 0))->toArray();
        $this->nextObject();
    }

    /**
     * Warns that an object disappeared during the backup and moves on.
     */
    private function objectGone(string $name): void
    {
        $this->warn('Table removed during the backup: ' . $name);
        $this->nextObject();
    }

    /**
     * Moves to the next object's CREATE phase.
     */
    private function nextObject(): void
    {
        ++$this->state['index'];
        $this->state['phase'] = self::CREATE;
    }

    /**
     * Tells whether every object is exported.
     */
    private function isFinished(): bool
    {
        return $this->state['index'] >= \count($this->state['objects']);
    }

    /**
     * Records a warning; only the first 200 are kept, all are counted.
     */
    private function warn(string $message): void
    {
        ++$this->state['warningCount'];
        if (\count($this->state['warnings']) < Manifest::MAX_WARNINGS) {
            $this->state['warnings'][] = $message;
        }
    }

    /**
     * Quotes a table or column name with backticks, doubling any backtick inside.
     */
    private static function name(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Orders tables before views, keeping the reader's order inside each group.
     *
     * @param array<int, array{name: string, type: string}> $objects
     */
    private static function tablesFirst(array $objects): array
    {
        $tables = array_filter($objects, static fn (array $object): bool => $object['type'] === self::TABLE);
        $views  = array_filter($objects, static fn (array $object): bool => $object['type'] === self::VIEW);

        return array_values(array_merge($tables, $views));
    }
}
