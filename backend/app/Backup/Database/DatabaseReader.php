<?php

namespace BitApps\FM\Backup\Database;

\defined('ABSPATH') || exit();

/**
 * Reads what a database backup needs: the site's tables and views, their definitions, columns, keys and rows.
 *
 * A method returns null when its table or view no longer exists; any other database error throws RuntimeException.
 */
interface DatabaseReader
{
    /**
     * The session time zone rows are read in and the SQL file sets, so TIMESTAMP values do not depend on the server's zone.
     */
    public const TIME_ZONE = '+00:00';

    /**
     * Runs $work with the session time zone set to TIME_ZONE, puts the old zone back after, and returns what $work returns.
     */
    public function inExportZone(callable $work);

    /**
     * Returns the site's tables and views.
     *
     * @return array<int, array{name: string, type: string}> type is 'table' or 'view'
     */
    public function objects(): array;

    /**
     * Returns the CREATE statement of a table or view, or null when it is gone.
     */
    public function createStatement(string $name, string $type): ?string;

    /**
     * Returns the columns of a table.
     *
     * @return array<int, array{name: string, binary: bool, generated: bool}>
     */
    public function columns(string $table): array;

    /**
     * Returns the primary key column when the key is one integer column, else null.
     */
    public function integerKey(string $table): ?string;

    /**
     * Returns the primary key columns in key order; [] when the table has no primary key.
     *
     * @return string[]
     */
    public function orderColumns(string $table): array;

    /**
     * Returns up to $limit rows with a key above $after (null = from the start), in key order (call it inside inExportZone()); null when the table is gone.
     *
     * @param string[] $columns
     */
    public function rowsAfterKey(string $table, array $columns, string $key, ?string $after, int $limit): ?array;

    /**
     * Returns up to $limit rows from an offset, in $order (unordered when empty; call it inside inExportZone()); null when the table is gone.
     *
     * @param string[] $columns
     * @param string[] $order
     */
    public function rowsAtOffset(string $table, array $columns, array $order, int $offset, int $limit): ?array;

    /**
     * Returns the byte size of each of the up to $limit rows rowsAfterKey() would return; null when the table is gone.
     *
     * @param string[] $columns
     *
     * @return int[]|null
     */
    public function rowSizesAfterKey(string $table, array $columns, string $key, ?string $after, int $limit): ?array;

    /**
     * Returns the byte size of each of the up to $limit rows rowsAtOffset() would return; null when the table is gone.
     *
     * @param string[] $columns
     * @param string[] $order
     *
     * @return int[]|null
     */
    public function rowSizesAtOffset(string $table, array $columns, array $order, int $offset, int $limit): ?array;

    /**
     * Returns a value as an SQL string literal.
     */
    public function quote(string $value): string;

    /**
     * Returns the connection character set.
     */
    public function charset(): string;

    /**
     * Returns the triggers, procedures, functions and events a backup does not take, as [type, name] pairs.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function unsupportedObjects(): array;

    /**
     * Returns the approximate size of the site's tables in bytes.
     */
    public function estimatedBytes(): int;
}
