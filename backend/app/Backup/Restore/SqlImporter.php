<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\Database\DatabaseWriter;
use BitApps\FM\Backup\Database\DuplicateRow;
use BitApps\FM\Backup\Job\BackupRefused;
use BitApps\FM\Backup\Manifest;
use BitApps\FM\Config;
use BitApps\FM\Drive\WpDriveRecords;

\defined('ABSPATH') || exit();

/**
 * Imports the backup's SQL files into temporary tables, in resumable steps; nothing live changes.
 *
 * Each step runs the table statements up to one batch of inserts, in one transaction. The drives table is never
 * imported. After the last file, the new options table gets the live plugin options, keeps this plugin active and
 * loses its cron row.
 */
final class SqlImporter
{
    private const DATABASE_DIR = 'database';

    private const FILE_NAME = '/^\d{6}\.sql\z/';

    private const OPTIONS_TABLE = 'options';

    private const ACTIVE_PLUGINS = 'active_plugins';

    private const CRON = 'cron';

    private const TOO_LARGE = 'A database row is larger than this server allows (max_allowed_packet).';

    private array $state;

    private bool $resumed;

    private int $maxPacket = 0;

    /**
     * Keeps the state; a resumed import may find its first batch already in, after a crash.
     */
    private function __construct(array $state, bool $resumed)
    {
        $this->state   = $state;
        $this->resumed = $resumed;
    }

    /**
     * Starts an import of the files in <sqlDir>/database/, which must all be named like 000001.sql.
     */
    public static function start(Manifest $manifest, string $sqlDir, string $restoreId, string $livePrefix, string $pluginBasename): self
    {
        $dir = $sqlDir . DIRECTORY_SEPARATOR . self::DATABASE_DIR;

        return new self([
            'dir'        => $dir,
            'files'      => self::sqlFiles($dir),
            'file'       => 0,
            'offset'     => 0,
            'prefix'     => $manifest->tablePrefix(),
            'livePrefix' => $livePrefix,
            'newPrefix'  => TempTables::newPrefix($restoreId),
            'plugin'     => $pluginBasename,
            'map'        => [],
            'custom'     => [],
            'session'    => [],
            'done'       => false,
        ], false);
    }

    /**
     * Continues an import from its saved state.
     */
    public static function fromState(array $state): self
    {
        return new self($state, true);
    }

    /**
     * Runs one step; returns true when every file is in and the options fix-ups are done.
     */
    public function step(DatabaseWriter $db, int $deadlineNs): bool
    {
        if ($this->state['done']) {
            return true;
        }

        $this->maxPacket = $db->maxPacketBytes();
        foreach ($this->state['session'] as $setting) {
            $db->execute($setting);
        }

        while ($this->state['file'] < \count($this->state['files'])) {
            if ($this->importUpToABatch($db, $deadlineNs)) {
                return false;
            }

            $this->nextFile();
        }

        $this->fixUpOptions($db);
        $this->state['done'] = true;

        return true;
    }

    /**
     * Returns the state to save after each step.
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Returns the backup table names mapped to their temporary names.
     *
     * @return array<string, string>
     */
    public function tableMap(): array
    {
        return $this->state['map'];
    }

    /**
     * Returns, per backup table, the temporary constraint names mapped to the custom names to give back after the swap.
     *
     * @return array<string, array<string, string>>
     */
    public function constraintNames(): array
    {
        return array_filter($this->state['custom']);
    }

    /**
     * Runs the current file's statements up to and including one batch of inserts; returns false at the file's end.
     */
    private function importUpToABatch(DatabaseWriter $db, int $deadlineNs): bool
    {
        $reader = new SqlStatementReader($this->state['dir'] . DIRECTORY_SEPARATOR . $this->state['files'][$this->state['file']], $this->state['offset']);
        while (($statement = $reader->next()) !== null) {
            if ($statement->kind() === SqlStatement::INSERT) {
                $this->runInserts($db, $reader, $statement, $deadlineNs);

                return true;
            }

            $this->runStatement($db, $statement);
            $this->state['offset'] = $reader->offset();
        }

        return false;
    }

    /**
     * Runs inserts in one transaction until the deadline or another kind of statement, then keeps the offset after the last one.
     */
    private function runInserts(DatabaseWriter $db, SqlStatementReader $reader, SqlStatement $first, int $deadlineNs): void
    {
        $offset = $this->state['offset'];
        $db->transaction(function () use ($db, $reader, $first, $deadlineNs, &$offset): void {
            $statement = $first;
            do {
                $this->runInsert($db, $statement);
                $offset = $reader->offset();
            } while (hrtime(true) < $deadlineNs && ($statement = $reader->next()) !== null && $statement->kind() === SqlStatement::INSERT);
        });

        $this->state['offset'] = $offset;
        $this->resumed         = false;
    }

    /**
     * Runs one insert; after a resume, rows already there count as in until the first insert succeeds.
     */
    private function runInsert(DatabaseWriter $db, SqlStatement $statement): void
    {
        $sql = $this->renamed($statement);
        if ($sql === null) {
            return;
        }

        try {
            $db->execute($sql);
            $this->resumed = false;
        } catch (DuplicateRow $e) {
            if (!$this->resumed) {
                throw $e;
            }
        }
    }

    /**
     * Runs a SET (only the session settings a backup needs, kept to run again in the next step), DROP or CREATE.
     */
    private function runStatement(DatabaseWriter $db, SqlStatement $statement): void
    {
        if ($statement->kind() !== SqlStatement::SET) {
            $sql = $this->renamed($statement);
            $sql === null || $db->execute($sql);

            return;
        }

        if ($statement->runnable()) {
            $db->execute($statement->sql());
            \in_array($statement->sql(), $this->state['session'], true) || $this->state['session'][] = $statement->sql();
        }
    }

    /**
     * Returns the statement with its temporary table name (and free constraint names), or null for the drives table, which is never imported.
     */
    private function renamed(SqlStatement $statement): ?string
    {
        $table = (string) $statement->table();
        if (strncmp($table, $this->state['prefix'], \strlen($this->state['prefix'])) !== 0) {
            throw DamagedSql::because('a table name does not use the site prefix');
        }

        if ($this->isDrivesTable($table)) {
            return null;
        }

        if (!isset($this->state['map'][$table]) && $statement->kind() === SqlStatement::INSERT) {
            throw DamagedSql::because('rows come before their table');
        }

        $stagedName = $this->stagedName($table);
        $sql        = $statement->withTable($stagedName);
        if ($statement->kind() === SqlStatement::CREATE_TABLE) {
            [$sql, $this->state['custom'][$table]] = ConstraintNames::stage($sql, $table, $stagedName, fn (string $referenced): ?string => $this->referencedTable($referenced));
        }

        if (\strlen($sql) >= $this->maxPacket) {
            throw new BackupRefused(self::TOO_LARGE);
        }

        return $sql;
    }

    /**
     * Returns the temporary name of a referenced table in this restore, or null for one outside it, which keeps its name.
     */
    private function referencedTable(string $table): ?string
    {
        $inRestore = strncmp($table, $this->state['prefix'], \strlen($this->state['prefix'])) === 0 && !$this->isDrivesTable($table);

        return $inRestore ? $this->stagedName($table) : null;
    }

    /**
     * Returns the table's temporary name, numbering it when first seen.
     */
    private function stagedName(string $table): string
    {
        return $this->state['map'][$table] ??= TempTables::name($this->state['newPrefix'], \count($this->state['map']) + 1);
    }

    /**
     * Tells whether the table is this plugin's drives table.
     */
    private function isDrivesTable(string $table): bool
    {
        return $table === $this->state['livePrefix'] . Config::VAR_PREFIX . WpDriveRecords::TABLE;
    }

    /**
     * Moves to the start of the next file, whose own header sets the session again.
     */
    private function nextFile(): void
    {
        ++$this->state['file'];
        $this->state['offset']  = 0;
        $this->state['session'] = [];
    }

    /**
     * Copies the live plugin options in, keeps this plugin active and drops the cron row, when the backup has an options table.
     */
    private function fixUpOptions(DatabaseWriter $db): void
    {
        $live = $this->state['livePrefix'] . self::OPTIONS_TABLE;
        $new  = $this->state['map'][$live] ?? null;
        if ($new === null) {
            return;
        }

        $db->copyOptionRows($live, $new, Config::VAR_PREFIX);
        $plugins = self::withPlugin($db->optionValue($new, self::ACTIVE_PLUGINS), $this->state['plugin']);
        $db->saveOptionValue($new, self::ACTIVE_PLUGINS, serialize($plugins));
        $db->deleteOption($new, self::CRON);
    }

    /**
     * Returns the active plugin list with the plugin in it, sorted as WordPress keeps it; no objects are ever unserialized.
     *
     * @return string[]
     */
    private static function withPlugin(?string $value, string $plugin): array
    {
        $plugins = $value === null ? [] : unserialize($value, ['allowed_classes' => false]);
        $plugins = \is_array($plugins) ? array_values(array_filter($plugins, 'is_string')) : [];
        if (!\in_array($plugin, $plugins, true)) {
            $plugins[] = $plugin;
            sort($plugins);
        }

        return $plugins;
    }

    /**
     * Returns the SQL file names in name order (scandir sorts), or throws DamagedSql when one is missing or unknown.
     *
     * @return string[]
     */
    private static function sqlFiles(string $dir): array
    {
        $names = is_dir($dir) ? array_values(array_diff((array) scandir($dir), ['.', '..'])) : [];
        if ($names === []) {
            throw DamagedSql::because('the backup has no database files');
        }

        foreach ($names as $name) {
            if (preg_match(self::FILE_NAME, $name) !== 1 || !is_file($dir . DIRECTORY_SEPARATOR . $name)) {
                throw DamagedSql::because('the database folder holds an unknown file');
            }
        }

        return $names;
    }
}
