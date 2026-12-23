<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Backup\Database\DatabaseWriter;
use BitApps\FM\Config;

\defined('ABSPATH') || exit();

/**
 * Swaps the imported tables in with one RENAME TABLE and keeps the old ones until the admin keeps or undoes the restore.
 *
 * Each step reads the table names from the database, so a call repeated after a crash does only what is left.
 */
final class DatabaseSwap
{
    private const OPTIONS_TABLE = 'options';

    private DatabaseWriter $db;

    /**
     * @var array<string, string> live name => new temporary name
     */
    private array $tableMap;

    private string $newPrefix;

    private string $oldPrefix;

    private string $livePrefix;

    private string $optionsTable;

    /**
     * @var callable(): void
     */
    private $flushCache;

    /**
     * @var array<string, array<string, string>> live table => temporary constraint name => custom name
     */
    private array $constraintNames;

    /**
     * Keeps the database, the table map and custom constraint names from the import, the temporary name prefixes, the live options table and the cache flush.
     *
     * @param array<string, string>                $tableMap
     * @param array<string, array<string, string>> $constraintNames
     */
    public function __construct(DatabaseWriter $db, array $tableMap, string $restoreId, string $livePrefix, ?callable $flushCache = null, array $constraintNames = [])
    {
        $this->db              = $db;
        $this->tableMap        = $tableMap;
        $this->newPrefix       = TempTables::newPrefix($restoreId);
        $this->oldPrefix       = TempTables::oldPrefix($restoreId);
        $this->livePrefix      = $livePrefix;
        $this->optionsTable    = $livePrefix . self::OPTIONS_TABLE;
        $this->flushCache      = $flushCache ?? [self::class, 'flushWordPressCache'];
        $this->constraintNames = $constraintNames;
    }

    /**
     * Copies the live plugin rows into the new options table, then renames live tables to old names and new tables to live names in one statement.
     */
    public function swap(): void
    {
        if ($this->isSwapped()) {
            return;
        }

        $this->copyPluginRows($this->tableMap[$this->optionsTable] ?? null);
        $live    = array_flip($this->db->tableNames($this->livePrefix));
        $renames = [];
        foreach (array_keys($this->tableMap) as $name) {
            if (isset($live[$name])) {
                $renames[$name] = $this->oldName($name);
            }
        }

        foreach ($this->tableMap as $name => $new) {
            $renames[$new] = $name;
        }

        $this->db->renameTables($renames);
        ($this->flushCache)();
    }

    /**
     * Copies the live plugin rows into the old options table, puts the old tables back in one rename, and drops the restored ones.
     */
    public function undo(): void
    {
        if ($this->isSwapped()) {
            $this->copyPluginRows(isset($this->tableMap[$this->optionsTable]) ? $this->oldName($this->optionsTable) : null);
            $old     = array_flip($this->db->tableNames($this->oldPrefix));
            $renames = $this->tableMap;
            foreach (array_keys($this->tableMap) as $name) {
                if (isset($old[$this->oldName($name)])) {
                    $renames[$this->oldName($name)] = $name;
                }
            }

            $this->db->renameTables($renames);
            ($this->flushCache)();
        }

        $this->dropNew();
    }

    /**
     * Drops the old tables after the admin keeps the restore, then gives the restored tables their custom constraint names back.
     */
    public function keep(): void
    {
        $this->dropAll($this->oldPrefix);
        foreach ($this->constraintNames as $table => $custom) {
            $clauses = ConstraintNames::restoreClauses((string) $this->db->tableDefinition($table), $custom);
            if ($clauses !== []) {
                $this->db->alterTableUnchecked($table, $clauses);
            }
        }
    }

    /**
     * Drops the imported tables (after a failed or cancelled prepare, or at the end of an undo).
     */
    public function dropNew(): void
    {
        $this->dropAll($this->newPrefix);
    }

    /**
     * Tells whether the swap is done: old tables exist and no new table is left.
     */
    public function isSwapped(): bool
    {
        return $this->db->tableNames($this->newPrefix) === [] && $this->db->tableNames($this->oldPrefix) !== [];
    }

    /**
     * Flushes the object cache and the cached autoloaded options, which the swap made stale.
     */
    public static function flushWordPressCache(): void
    {
        wp_cache_flush();
        wp_cache_delete('alloptions', 'options');
    }

    /**
     * Replaces this plugin's rows in an options table with the live ones, when that table exists in the swap.
     */
    private function copyPluginRows(?string $toTable): void
    {
        if ($toTable !== null) {
            $this->db->copyOptionRows($this->optionsTable, $toTable, Config::VAR_PREFIX);
        }
    }

    /**
     * Drops every table whose name starts with a temporary prefix.
     */
    private function dropAll(string $prefix): void
    {
        $names = $this->db->tableNames($prefix);
        if ($names !== []) {
            $this->db->dropTables($names);
        }
    }

    /**
     * Returns the old-data name for a live table: the same index as its new-data name.
     */
    private function oldName(string $liveName): string
    {
        return $this->oldPrefix . substr($this->tableMap[$liveName], \strlen($this->newPrefix));
    }
}
