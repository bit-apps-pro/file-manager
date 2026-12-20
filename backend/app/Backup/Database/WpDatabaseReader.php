<?php

namespace BitApps\FM\Backup\Database;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * Reads the site's tables and views through $wpdb, for the database export.
 *
 * Names are backtick-quoted (backticks doubled); values only pass through $wpdb->prepare() or quote().
 */
final class WpDatabaseReader implements DatabaseReader
{
    private const GONE = "doesn't exist";

    private const DEFINER = '/\s+DEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|\S+)@(`[^`]*`|\'[^\']*\'|\S+)/i';

    private const BINARY_TYPE = '/^(tiny|medium|long)?blob|^(var)?binary|^bit/i';

    private const INTEGER_TYPE = '/^(tiny|small|medium|big)?int/i';

    private const GENERATED = '/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i';

    private const SYSTEM_ZONE = 'SYSTEM';

    private const TABLE_TYPES = ['BASE TABLE' => 'table', 'VIEW' => 'view'];

    private object $wpdb;

    private string $prefix;

    /**
     * Keeps $wpdb and the site's table prefix.
     */
    public function __construct(object $wpdb, string $prefix)
    {
        $this->wpdb   = $wpdb;
        $this->prefix = $prefix;
    }

    /**
     * Returns the reader of the running site.
     */
    public static function forSite(): self
    {
        global $wpdb;

        return new self($wpdb, $wpdb->prefix);
    }

    /**
     * Returns the prefixed tables (sorted) and then the prefixed views (sorted).
     */
    public function objects(): array
    {
        $rows    = $this->read(fn () => $this->wpdb->get_results($this->wpdb->prepare('SHOW FULL TABLES LIKE %s', $this->like()), ARRAY_N)) ?? [];
        $objects = [];
        foreach ($rows as [$name, $type]) {
            if (isset(self::TABLE_TYPES[$type])) {
                $objects[] = ['name' => (string) $name, 'type' => self::TABLE_TYPES[$type]];
            }
        }

        usort($objects, static fn (array $a, array $b): int => [$a['type'] !== 'table', $a['name']] <=> [$b['type'] !== 'table', $b['name']]);

        return $objects;
    }

    /**
     * Returns SHOW CREATE TABLE or VIEW; a view loses its DEFINER, so another database user can restore it.
     */
    public function createStatement(string $name, string $type): ?string
    {
        $sql = ($type === 'view' ? 'SHOW CREATE VIEW ' : 'SHOW CREATE TABLE ') . self::name($name);
        $row = $this->read(fn () => $this->wpdb->get_row($sql, ARRAY_N));
        if ($row === null || !isset($row[1])) {
            return null;
        }

        return $type === 'view' ? (string) preg_replace(self::DEFINER, '', (string) $row[1]) : (string) $row[1];
    }

    /**
     * Returns the columns with binary and generated flags.
     */
    public function columns(string $table): array
    {
        return array_map(static fn (array $column): array => [
            'name'      => (string) $column['Field'],
            'binary'    => preg_match(self::BINARY_TYPE, (string) $column['Type']) === 1,
            'generated' => preg_match(self::GENERATED, (string) $column['Extra'])  === 1,
        ], $this->columnRows($table));
    }

    /**
     * Returns the primary key column when the key is exactly one integer column.
     */
    public function integerKey(string $table): ?string
    {
        $key = $this->orderColumns($table);
        if (\count($key) !== 1) {
            return null;
        }

        foreach ($this->columnRows($table) as $column) {
            if ($column['Field'] === $key[0] && preg_match(self::INTEGER_TYPE, (string) $column['Type']) === 1) {
                return $key[0];
            }
        }

        return null;
    }

    /**
     * Returns the primary key columns in key order.
     */
    public function orderColumns(string $table): array
    {
        $rows = $this->read(fn () => $this->wpdb->get_results('SHOW KEYS FROM ' . self::name($table) . " WHERE Key_name = 'PRIMARY'", ARRAY_A)) ?? [];
        usort($rows, static fn (array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);

        return array_map(static fn (array $row): string => (string) $row['Column_name'], $rows);
    }

    /**
     * Returns a page of rows above a key value, in key order.
     */
    public function inExportZone(callable $work)
    {
        $zone = (string) ($this->wpdb->get_var('SELECT @@session.time_zone') ?: self::SYSTEM_ZONE);
        $this->wpdb->query($this->wpdb->prepare('SET time_zone = %s', self::TIME_ZONE));

        try {
            return $work();
        } finally {
            $this->wpdb->query($this->wpdb->prepare('SET time_zone = %s', $zone));
        }
    }

    public function rowsAfterKey(string $table, array $columns, string $key, ?string $after, int $limit): ?array
    {
        $sql = self::afterKeySql(self::names($columns), $table, $key, $after, $limit);

        return $this->read(fn () => $this->wpdb->get_results($sql, ARRAY_A));
    }

    /**
     * Returns a page of rows from an offset, ordered by the given columns when there are any.
     */
    public function rowsAtOffset(string $table, array $columns, array $order, int $offset, int $limit): ?array
    {
        $sql = self::atOffsetSql(self::names($columns), $table, $order, $offset, $limit);

        return $this->read(fn () => $this->wpdb->get_results($sql, ARRAY_A));
    }

    public function rowSizesAfterKey(string $table, array $columns, string $key, ?string $after, int $limit): ?array
    {
        return $this->sizes(self::afterKeySql(self::sizeOf($columns), $table, $key, $after, $limit));
    }

    public function rowSizesAtOffset(string $table, array $columns, array $order, int $offset, int $limit): ?array
    {
        return $this->sizes(self::atOffsetSql(self::sizeOf($columns), $table, $order, $offset, $limit));
    }

    /**
     * Quotes a value; _real_escape() hides "%" behind a placeholder since WordPress 4.8.3, so it is put back.
     */
    public function quote(string $value): string
    {
        return "'" . $this->wpdb->remove_placeholder_escape($this->wpdb->_real_escape($value)) . "'";
    }

    /**
     * Returns the connection character set.
     */
    public function charset(): string
    {
        return (string) ($this->wpdb->charset ?: 'utf8mb4');
    }

    /**
     * Returns triggers on prefixed tables, and procedures, functions and events whose names use the prefix.
     */
    public function unsupportedObjects(): array
    {
        $found = [];
        foreach ($this->read(fn () => $this->wpdb->get_results($this->wpdb->prepare('SHOW TRIGGERS LIKE %s', $this->like()), ARRAY_A)) ?? [] as $trigger) {
            $found[] = ['trigger', (string) $trigger['Trigger']];
        }

        $routines = 'SELECT LOWER(ROUTINE_TYPE) AS type, ROUTINE_NAME AS name FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME LIKE %s';
        $events   = "SELECT 'event' AS type, EVENT_NAME AS name FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() AND EVENT_NAME LIKE %s";
        foreach ([$routines, $events] as $sql) {
            foreach ($this->read(fn () => $this->wpdb->get_results($this->wpdb->prepare($sql, $this->like()), ARRAY_A)) ?? [] as $row) {
                $found[] = [(string) $row['type'], (string) $row['name']];
            }
        }

        return $found;
    }

    /**
     * Returns the sum of Data_length of the prefixed tables.
     */
    public function estimatedBytes(): int
    {
        $rows = $this->read(fn () => $this->wpdb->get_results($this->wpdb->prepare('SHOW TABLE STATUS LIKE %s', $this->like()), ARRAY_A)) ?? [];

        return (int) array_sum(array_map(static fn (array $row): int => (int) ($row['Data_length'] ?? 0), $rows));
    }

    /**
     * Returns the SHOW COLUMNS rows of a table.
     */
    private function columnRows(string $table): array
    {
        return $this->read(fn () => $this->wpdb->get_results('SHOW COLUMNS FROM ' . self::name($table), ARRAY_A)) ?? [];
    }

    /**
     * Returns a keyset page query: the select list, rows with a key above $after, in key order.
     */
    private static function afterKeySql(string $select, string $table, string $key, ?string $after, int $limit): string
    {
        $where = $after === null ? '' : ' WHERE ' . self::name($key) . ' > ' . self::integerLiteral($after);

        return 'SELECT ' . $select . ' FROM ' . self::name($table) . $where . ' ORDER BY ' . self::name($key) . ' LIMIT ' . (int) $limit;
    }

    /**
     * Returns an integer key value as a plain SQL number, so MySQL compares it exactly (a quoted value is compared as a double above 2^53).
     */
    private static function integerLiteral(string $value): string
    {
        if (preg_match('/\A-?[0-9]{1,20}\z/', $value) !== 1) {
            throw new RuntimeException('The database could not be read for the backup.');
        }

        return $value;
    }

    /**
     * Returns an offset page query: the select list from an offset, in $order (unordered when empty).
     *
     * @param string[] $order
     */
    private static function atOffsetSql(string $select, string $table, array $order, int $offset, int $limit): string
    {
        $orderBy = $order === [] ? '' : ' ORDER BY ' . self::names($order);

        return 'SELECT ' . $select . ' FROM ' . self::name($table) . $orderBy . ' LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset;
    }

    /**
     * Returns the size column of a page query as integers, or null when the table is gone.
     */
    private function sizes(string $sql): ?array
    {
        $sizes = $this->read(fn () => $this->wpdb->get_col($sql));

        return $sizes === null ? null : array_map('intval', $sizes);
    }

    /**
     * Returns the SQL expression for a row's byte size: the summed length of the columns, NULL counting as 0.
     *
     * @param string[] $columns
     */
    private static function sizeOf(array $columns): string
    {
        return implode(' + ', array_map(static fn (string $column): string => 'COALESCE(LENGTH(' . self::name($column) . '), 0)', $columns));
    }

    /**
     * Runs a query without printing errors; returns null when the table is gone and throws on any other database error.
     */
    private function read(callable $query)
    {
        $shown = $this->wpdb->suppress_errors(true);

        try {
            $result = $query();
        } finally {
            $this->wpdb->suppress_errors($shown);
        }

        $error = (string) $this->wpdb->last_error;
        if ($error === '') {
            return $result;
        }

        if (strpos($error, self::GONE) !== false) {
            return;
        }

        throw new RuntimeException('The database could not be read for the backup.');
    }

    /**
     * Returns the LIKE pattern for names that start with the table prefix.
     */
    private function like(): string
    {
        return $this->wpdb->esc_like($this->prefix) . '%';
    }

    /**
     * Quotes a name with backticks, doubling any backtick inside.
     */
    private static function name(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Quotes and joins column names.
     *
     * @param string[] $names
     */
    private static function names(array $names): string
    {
        return implode(', ', array_map([self::class, 'name'], $names));
    }
}
