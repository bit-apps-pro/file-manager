<?php

namespace BitApps\FM\Backup\Database;

\defined('ABSPATH') || exit();

/**
 * Writes to the site's database for a restore; every method throws DatabaseError (or RuntimeException for a read) on a database error.
 */
interface DatabaseWriter
{
    /**
     * Runs one statement; a duplicate key throws DuplicateRow.
     */
    public function execute(string $sql): void;

    /**
     * Runs the work between START TRANSACTION and COMMIT, or rolls back and rethrows.
     */
    public function transaction(callable $work): void;

    /**
     * Renames tables (old name => new name) in one RENAME TABLE statement, so all change at once.
     *
     * @param array<string, string> $fromTo
     */
    public function renameTables(array $fromTo): void;

    /**
     * Drops the tables and views that exist among the names.
     *
     * @param string[] $names
     */
    public function dropTables(array $names): void;

    /**
     * Returns the table's CREATE TABLE text, or null when it does not exist.
     */
    public function tableDefinition(string $table): ?string;

    /**
     * Runs one ALTER TABLE with the clauses while foreign key checks are off, so a re-added foreign key does not re-check every row.
     *
     * @param string[] $clauses
     */
    public function alterTableUnchecked(string $table, array $clauses): void;

    /**
     * Returns the table and view names that start with the prefix.
     *
     * @return string[]
     */
    public function tableNames(string $likePrefix): array;

    /**
     * Replaces the option rows whose names start with the prefix in one options table with those of another.
     */
    public function copyOptionRows(string $fromTable, string $toTable, string $namePrefix): void;

    /**
     * Returns the largest statement the server takes, in bytes.
     */
    public function maxPacketBytes(): int;

    /**
     * Returns an option value from an options table, or null when the row is missing.
     */
    public function optionValue(string $table, string $name): ?string;

    /**
     * Adds or changes an option row in an options table.
     */
    public function saveOptionValue(string $table, string $name, string $value): void;

    /**
     * Deletes an option row from an options table.
     */
    public function deleteOption(string $table, string $name): void;
}
